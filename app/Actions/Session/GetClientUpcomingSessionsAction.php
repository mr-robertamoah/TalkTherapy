<?php

namespace App\Actions\Session;

use App\Actions\Action;
use App\Enums\SessionStatusEnum;
use App\Enums\TherapyStatusEnum;
use App\Models\GroupTherapy;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

// SCRUM-524: "My sessions" -- the sessions still to come (or running now) across every therapy $user is the CLIENT of
// (Therapy::whereUser, a quick help chat excluded) and every group they created or are a current member of
// (GroupTherapy::whereUser: a member who left is not on `users`). Never a counsellor's own therapies (that is the
// counsellor calendar), never a ward's (guardians see those on the hub, through the existing ward lists). Ended
// therapies and finished sessions are left out. Earliest first; the first SHOWN of them and how many there are in all.
class GetClientUpcomingSessionsAction extends Action
{
    public const SHOWN = 50;

    /** @return array{total: int, items: Collection<int, Session>} */
    public function execute(User $user): array
    {
        $query = $this->query($user);

        $items = $query
            ->with('for')
            ->orderBy('start_time')
            ->orderBy('id')
            ->limit(self::SHOWN)
            ->get();

        $this->markPaymentLocked($items, $user);

        return [
            'total' => (clone $query)->count(),
            'items' => $items,
        ];
    }

    // Security review: a session the strict payment gate keeps closed to $user keeps its name closed too (a name can
    // describe what is talked about). The row stays -- the time is theirs to know, and opening it leads to the page
    // that asks for payment -- but ClientSessionResource drops the name. SCRUM-601 (review): the same answer as the
    // therapy's own session lists (GetGatedSessionIdsForViewerAction) -- per session for a PER_SESSION therapy (a paid
    // session they haven't paid for), the whole therapy for PER_THERAPY; a FREE session of a PER_SESSION therapy never.
    private function markPaymentLocked(Collection $items, User $user): void
    {
        $gated = GetGatedSessionIdsForViewerAction::new();

        $items->filter(fn (Session $session) => $session->for !== null)
            ->groupBy(fn (Session $session) => $session->for_type.':'.$session->for_id)
            ->each(function (Collection $sessions) use ($gated, $user) {
                $locked = $gated->execute($sessions->first()->for, $user, $sessions);
                // SCRUM-613: blocks, not arrow functions -- each() stops at a callback returning false.
                $sessions->each(function (Session $session) use ($locked) {
                    $session->paymentLocked = in_array((int) $session->id, $locked, true);
                });
            });

        $items->each(function (Session $session) {
            $session->paymentLocked ??= false;
        });
    }

    private function query(User $user): Builder
    {
        $ended = TherapyStatusEnum::ended->value;

        return Session::query()
            ->withoutHelpChats()
            ->whereNotIn('status', SessionStatusEnum::finished())
            ->where('end_time', '>=', now())
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $query) => $query
                    ->where('for_type', Therapy::class)
                    ->whereIn('for_id', Therapy::query()->withoutHelpChats()->whereUser($user)->where('status', '!=', $ended)->select('id')))
                ->orWhere(fn (Builder $query) => $query
                    ->where('for_type', GroupTherapy::class)
                    ->whereIn('for_id', GroupTherapy::query()->whereUser($user)->where('status', '!=', $ended)->select('id'))));
    }
}
