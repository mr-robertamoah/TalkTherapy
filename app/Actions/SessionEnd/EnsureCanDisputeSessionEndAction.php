<?php

namespace App\Actions\SessionEnd;

use App\Actions\Action;
use App\Enums\SessionStatusEnum;
use App\Exceptions\SessionException;
use App\Models\Session;
use App\Models\User;

// SCRUM-558 (M5): who may say "Something's wrong with this session" -- anyone the end's notices go to
// (Session::peopleToldAboutItsEnd: its client and counsellor, a group's counsellors and members, a minor's guardians;
// whoever asked to end it too), while it waits for its end to be confirmed (HELD_CONFIRMATION) and isn't already being
// reviewed. Someone not in it gets the same refusal as every other session action, never more.
class EnsureCanDisputeSessionEndAction extends Action
{
    public function execute(User $user, Session $session): void
    {
        if (! self::takesPart($session, $user)) {
            throw new SessionException(__('sessions.dispute.errors.not_allowed'), 422);
        }

        if ($session->status !== SessionStatusEnum::held_confirmation->value) {
            throw new SessionException(__('sessions.dispute.errors.not_waiting'), 422);
        }

        if ($session->endReviews()->open()->exists()) {
            throw new SessionException(__('sessions.dispute.errors.already_in_review'), 422);
        }
    }

    // The rule above as a yes/no, for the page (SessionResource viewerMayDispute).
    public static function allows(Session $session, ?User $user): bool
    {
        // Cheapest first: who takes part (peopleToldAboutItsEnd) is worked out last, only when a concern could be raised.
        return $user !== null
            && $session->status === SessionStatusEnum::held_confirmation->value
            && ! $session->hasOpenEndReview()
            && self::takesPart($session, $user);
    }

    private static function takesPart(Session $session, User $user): bool
    {
        return $session->peopleToldAboutItsEnd()->contains(fn (User $person) => $person->is($user));
    }
}
