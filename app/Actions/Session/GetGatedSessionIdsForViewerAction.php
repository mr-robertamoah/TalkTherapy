<?php

namespace App\Actions\Session;

use App\Actions\Action;
use App\Actions\Message\EnsureUserCanAccessTherapyContentAction;
use App\Actions\Transaction\EnsureStrictPaymentGateSatisfiedAction;
use App\Models\GroupTherapy;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;

// SCRUM-601: of $sessions (all of $therapy's), the ids whose content the strict payment gate keeps from $viewer -- the
// gate applies to the session (EnsureStrictPaymentGateSatisfiedAction::appliesTo) and the viewer may not read it
// (EnsureUserCanAccessTherapyContentAction, as the session's own messages are judged: a guest, an outsider of a public
// therapy, an unpaid member). Lists show such a session only by its time, status and a "Paid session" label
// (SessionResource), and leave out topics tied only to such sessions. Nothing is asked of a therapy without the gate.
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

        $content = EnsureUserCanAccessTherapyContentAction::new();
        $gated = [];

        foreach ($sessions as $session) {
            if (! $gate->appliesTo($therapy, $session)) {
                continue;
            }

            if (! $viewer || ! $content->execute($therapy, $viewer, $session, $session->start_time)) {
                $gated[] = (int) $session->id;
            }
        }

        return $gated;
    }

    // Marks each of $sessions (all of $therapy's) contentGated for SessionResource; returns them.
    public function mark(Therapy|GroupTherapy $therapy, ?User $viewer, Collection $sessions): Collection
    {
        $gated = $this->execute($therapy, $viewer, $sessions);

        return $sessions->each(fn (Session $session) => $session->contentGated = in_array((int) $session->id, $gated, true));
    }

    // Narrows a query of $therapy's topics to those $viewer may see: none tied only to gated sessions. A topic with no
    // session, or with one they may read, stays -- listing only the sessions they may read (TherapyTopicResource names
    // a topic's sessions). Applied before paging.
    public function filterTopics(Builder|Relation $topics, Therapy|GroupTherapy $therapy, ?User $viewer): Builder|Relation
    {
        if (! EnsureStrictPaymentGateSatisfiedAction::new()->isStrictlyPaid($therapy)) {
            return $topics;
        }

        $gated = $this->execute($therapy, $viewer, $therapy->sessions()->get(['id', 'for_type', 'for_id', 'payment_type', 'start_time']));

        return $topics->when($gated, fn ($query) => $query
            ->where(fn ($query) => $query
                ->whereDoesntHave('sessions')
                ->orWhereHas('sessions', fn ($query) => $query->whereNotIn('sessions.id', $gated)))
            ->with(['sessions' => fn ($query) => $query->whereNotIn('sessions.id', $gated)]));
    }
}
