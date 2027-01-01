<?php

namespace App\Actions\Session;

use App\Actions\Action;
use App\Actions\GroupTherapy\GetGroupTherapyMemberJoinDateAction;
use App\Actions\Transaction\EnsureStrictPaymentGateSatisfiedAction;
use App\Exceptions\OrganizationBillingSuspendedException;
use App\Exceptions\PaymentRequiredException;
use App\Models\GroupTherapy;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\User;
use App\Support\AdminAuthority;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;

// SCRUM-601: of $sessions (all of $therapy's), the ids whose content the strict payment gate keeps from $viewer -- the
// same answer EnsureUserCanAccessTherapyContentAction gives for each session's own messages (a guest, an outsider of a
// public therapy, an unpaid client or member), worked out for a whole list at once (review: performance):
//  - no strict gate, an overseeing administrator, or someone taking part as a counsellor: none;
//  - a guest or an outsider: every session the gate applies to (EnsureStrictPaymentGateSatisfiedAction::appliesTo);
//  - a client or member: their organisation's retainer opens all (or, suspended, closes all the gate applies to);
//    under PER_THERAPY one payment decision for every session; under PER_SESSION one batch of the sessions they paid
//    for or were granted (FREE sessions are never gated); and a group's late-joiner exemption
//    (allowFreeHistoricalAccess) opens sessions that started before they joined.
// Lists show such a session only by its time, status and a "Payment needed" label (SessionResource), and leave out
// topics tied only to such sessions.
class GetGatedSessionIdsForViewerAction extends Action
{
    /**
     * @param  iterable<Session>  $sessions
     * @return array<int, int>
     */
    public function execute(Therapy|GroupTherapy $therapy, ?User $viewer, iterable $sessions): array
    {
        $gate = EnsureStrictPaymentGateSatisfiedAction::new();

        if (! $gate->isStrictlyPaid($therapy)) {
            return [];
        }

        $applies = collect($sessions)->filter(fn (Session $session) => $gate->appliesTo($therapy, $session))->values();

        if ($applies->isEmpty() || ($viewer && AdminAuthority::over($viewer, $therapy))) {
            return [];
        }

        if (! $viewer || $therapy->isNotParticipant($viewer)) {
            return $this->ids($applies);
        }

        if ($viewer->counsellor && $therapy->isCounsellor($viewer->counsellor)) {
            return [];
        }

        $retainerBlocks = $gate->retainerBlocks($therapy, $viewer);
        if ($retainerBlocks === false) {
            return [];
        }

        $closed = match (true) {
            $retainerBlocks === true => $applies,
            data_get($therapy->payment_data, 'per') === 'PER_THERAPY' => $this->paidForTherapy($gate, $therapy, $viewer) ? collect() : $applies,
            // SCRUM-616: a declined therapy's sessions that started before the choice stay the organisation's.
            default => $this->unpaidSessions($gate, $viewer, $applies)
                ->whereNotIn('id', $gate->coveredBeforeDecline($therapy, $viewer, $applies)->pluck('id')->all())->values(),
        };

        return $this->ids($this->withoutHistorical($therapy, $viewer, $closed));
    }

    // Marks each of $sessions (all of $therapy's) contentGated for SessionResource; returns them.
    public function mark(Therapy|GroupTherapy $therapy, ?User $viewer, Collection $sessions): Collection
    {
        $gated = $this->execute($therapy, $viewer, $sessions);

        // SCRUM-613: a block, not an arrow function -- each() stops at the first callback returning false, so marking a
        // session open used to leave every gated session after it in the list unmarked (shown in full).
        return $sessions->each(function (Session $session) use ($gated) {
            $session->contentGated = in_array((int) $session->id, $gated, true);
        });
    }

    // SCRUM-601 (security re-check): one session about to be returned to $viewer (a status change, attendance, a
    // dispute) -- marked like a list's, so a response never carries more than the list shows them.
    public function markOne(Session $session, ?User $viewer): Session
    {
        if ($session->for) {
            $this->mark($session->for, $viewer, collect([$session]));
        }

        return $session;
    }

    // Narrows a query of $therapy's topics to those $viewer may see: none tied only to gated sessions. A topic with no
    // session, or with one they may read, stays -- listing only the sessions they may read (TherapyTopicResource names
    // a topic's sessions). Applied before paging.
    public function filterTopics(Builder|Relation $topics, Therapy|GroupTherapy $therapy, ?User $viewer): Builder|Relation
    {
        return $this->withoutSessions($topics, $this->allGatedIds($therapy, $viewer), relation: 'sessions');
    }

    // The ids of every one of $therapy's sessions gated for $viewer (none without the strict gate) -- for leaving them
    // out of a query before paging (a name search, a topic list).
    /** @return array<int, int> */
    public function allGatedIds(Therapy|GroupTherapy $therapy, ?User $viewer): array
    {
        if (! EnsureStrictPaymentGateSatisfiedAction::new()->isStrictlyPaid($therapy)) {
            return [];
        }

        return $this->execute($therapy, $viewer, $therapy->sessions()->get(['id', 'for_type', 'for_id', 'payment_type', 'start_time']));
    }

    private function withoutSessions(Builder|Relation $topics, array $gated, string $relation): Builder|Relation
    {
        return $topics->when($gated, fn ($query) => $query
            ->where(fn ($query) => $query
                ->whereDoesntHave($relation)
                ->orWhereHas($relation, fn ($query) => $query->whereNotIn('sessions.id', $gated)))
            ->with([$relation => fn ($query) => $query->whereNotIn('sessions.id', $gated)]));
    }

    private function unpaidSessions(EnsureStrictPaymentGateSatisfiedAction $gate, User $viewer, Collection $sessions): Collection
    {
        $paid = $gate->paidSessionIds($viewer, $this->ids($sessions));

        return $sessions->reject(fn (Session $session) => in_array((int) $session->id, $paid, true))->values();
    }

    private function paidForTherapy(EnsureStrictPaymentGateSatisfiedAction $gate, Therapy|GroupTherapy $therapy, User $viewer): bool
    {
        try {
            $gate->execute($therapy, $viewer);

            return true;
        } catch (PaymentRequiredException|OrganizationBillingSuspendedException) {
            return false;
        }
    }

    // TT-7.5b-b3/SCRUM-267: a group member reads, free, sessions that started before they joined, when the group allows
    // it (EnsureUserCanAccessTherapyContentAction's own exemption, with the session's start time).
    private function withoutHistorical(Therapy|GroupTherapy $therapy, User $viewer, Collection $sessions): Collection
    {
        if (! $therapy instanceof GroupTherapy || ! $therapy->allowFreeHistoricalAccess || $sessions->isEmpty()) {
            return $sessions;
        }

        $joined = GetGroupTherapyMemberJoinDateAction::new()->execute($therapy, $viewer);

        return $joined ? $sessions->reject(fn (Session $session) => $session->start_time && $session->start_time->lt($joined)) : $sessions;
    }

    private function ids(Collection $sessions): array
    {
        return $sessions->map(fn (Session $session) => (int) $session->id)->values()->all();
    }
}
