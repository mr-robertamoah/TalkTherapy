<?php

namespace App\Actions\Therapy;

use App\Actions\Action;
use App\Enums\SessionStatusEnum;
use App\Exceptions\SessionException;
use App\Models\GroupTherapy;
use App\Models\Session;
use App\Models\SessionEndReview;
use App\Models\Therapy;
use App\Models\User;
use App\Support\AdminAuthority;

// SCRUM-556 (security M1): ending or deleting a therapy or group closes its unfinished sessions (TherapyTrait::endSessions)
// -- one under way, or waiting for its end to be confirmed, as ABANDONED, never billed. So a client could delete their 1:1
// therapy right after the counsellor asked to end a session that really happened, and it would never be held. Refused for
// everyone but an administrator while a session waits for its end to be confirmed (HELD_CONFIRMATION), or is running
// (IN_SESSION) past its end time -- the same sessions SessionService::ensureCanBeAbandoned keeps participants from
// abandoning. End or confirm the session first.
// SCRUM-587: "an administrator" here is one the therapy doesn't involve (AdminAuthority::over).
//
// Run inside the caller's transaction, after it has locked the therapy row: this locks the therapy's unfinished sessions
// (the lock every session status change takes, SessionService::underSessionLock) and checks them as they are now, so an
// end asked for at the same moment either lands first (and is refused here) or waits and finds the session closed.
// Locks for administrators too, so endSessions() then works on settled rows; they are not refused. A caller with no user is
// treated like anyone else (fails closed): a future system job that must close such sessions has to pass an
// administrator on purpose rather than slip past this check (security re-check N1).
class EnsureNoSessionAwaitsItsEndAction extends Action
{
    public function execute(?User $user, Therapy|GroupTherapy $therapy): void
    {
        $sessions = Session::query()
            ->whereMorphedTo('for', $therapy)
            ->whereNotIn('status', SessionStatusEnum::finished())
            ->lockForUpdate()
            ->get(['id', 'status', 'end_time', 'end_requested_at']);

        if ($user && AdminAuthority::over($user, $therapy)) {
            return;
        }

        $waiting = $sessions->filter(fn (Session $session) => $session->status === SessionStatusEnum::held_confirmation->value);
        $runningPast = $sessions->contains(fn (Session $session) => $session->status === SessionStatusEnum::in_session->value && now()->greaterThan($session->end_time));

        if ($waiting->isEmpty() && ! $runningPast) {
            return;
        }

        // SCRUM-558: what happens next, rather than "contact support": an administrator is deciding it, or it is confirmed
        // automatically at its deadline (the generic line for a session past its end, or one waiting with no recorded
        // request time -- the hourly job gives it one).
        $inReview = SessionEndReview::query()->open()->whereIn('session_id', $waiting->modelKeys())->exists();
        $deadline = $waiting->map(fn (Session $session) => $session->endDeadline())->filter()->min();

        $message = match (true) {
            $runningPast => __('sessions.errors.therapy_has_session_to_end'),
            $inReview => __('sessions.errors.therapy_session_end_in_review'),
            $deadline !== null => __('sessions.errors.therapy_session_waiting_to_end', ['deadline' => $deadline->toDayDateTimeString().' UTC']),
            default => __('sessions.errors.therapy_has_session_to_end'),
        };

        throw new SessionException($message, 422);
    }
}
