<?php

namespace App\Actions\Session;

use App\Actions\Action;
use App\Actions\Organization\RecordOrganizationInvoiceLineForSessionAction;
use App\Actions\Star\RevokeCounsellorStarsAction;
use App\DTOs\CreateSessionDTO;
use App\Enums\SessionStatusEnum;
use App\Enums\StarSourceEnum;
use App\Models\GroupTherapy;
use App\Models\SessionEndReview;
use App\Models\User;
use App\Support\BestEffortAfterCommit;

class ChangeSessionStatusAction extends Action
{
    public function execute(CreateSessionDTO $createSessionDTO, string $status)
    {
        $updatedby = null;

        if (
            $status == SessionStatusEnum::in_session->value &&
            ! in_array($createSessionDTO->session->status, [
                SessionStatusEnum::in_session->value,
                SessionStatusEnum::in_session_confirmation->value,
            ])
        ) {
            $status = SessionStatusEnum::in_session_confirmation->value;
        }

        if (
            $status == SessionStatusEnum::held->value &&
            ! in_array($createSessionDTO->session->status, [
                SessionStatusEnum::held->value,
                SessionStatusEnum::held_confirmation->value,
            ])
        ) {
            $status = SessionStatusEnum::held_confirmation->value;
        }

        $updatedby = $this->getUpdatedByBasedOnStatus($createSessionDTO, $status);

        // SCRUM-197: set once, on the first time this session actually reaches a terminal
        // status, and never touched again afterwards -- even if status later gets replayed or
        // flipped back (e.g. a repeat call to /end, or /in_session reopening an already-ended
        // session). SessionNote's edit-grace-window relies on ended_at being a durable "this
        // session ended at exactly this moment" marker, unlike updated_at, which every one of
        // these status-change calls freely re-touches regardless of whether anything changed.
        $endedAt = $createSessionDTO->session->ended_at;
        if (
            ! $endedAt &&
            in_array($status, [
                SessionStatusEnum::held->value,
                SessionStatusEnum::failed->value,
                SessionStatusEnum::abandoned->value,
            ])
        ) {
            $endedAt = now();
        }

        // SCRUM-420 (security review): billing below runs only the first time the session ends, as held -- ending it
        // again, or reopening and ending it, must not bill it (again, or for the first time) with who is in it
        // today. ended_at is set once (above), so a session that has ended before never qualifies.
        $endsForTheFirstTime = ! $createSessionDTO->session->ended_at
            && $createSessionDTO->session->status !== SessionStatusEnum::held->value;

        // SCRUM-558: the end's confirmation window starts when the session first waits for it (HELD_CONFIRMATION), and
        // is cleared -- with its reminder -- if the session steps back out to a status that isn't final (only an
        // administrator can do that). A final status keeps it, as history.
        $previous = $createSessionDTO->session->status;
        $endRequest = [];
        if ($status === SessionStatusEnum::held_confirmation->value && $previous !== SessionStatusEnum::held_confirmation->value) {
            $endRequest = ['end_requested_at' => now(), 'end_reminded_at' => null];
        } elseif ($previous === SessionStatusEnum::held_confirmation->value && ! in_array($status, [...SessionStatusEnum::finished(), SessionStatusEnum::held_confirmation->value], true)) {
            $endRequest = ['end_requested_at' => null, 'end_reminded_at' => null];
        }

        $createSessionDTO->session->update([
            'status' => $status,
            'ended_at' => $endedAt,
            ...$endRequest,
        ]);

        // SCRUM-558 (M5 review): the backstop -- a session that stops waiting for its end, however it does, closes any
        // open review of it undecided (superseded), so the queue never shows one with nothing left to decide.
        // DecideSessionEndAction records its decision first, so its own review is already closed by then. Callers hold
        // the session's row lock.
        if ($previous === SessionStatusEnum::held_confirmation->value && $status !== SessionStatusEnum::held_confirmation->value) {
            SessionEndReview::closeOpenFor($createSessionDTO->session->id);
        }

        if ($createSessionDTO->session->updatedby) {
            $createSessionDTO->session->updatedby()->dissociate();
        }

        if ($updatedby) {
            $createSessionDTO->session->updatedby()->associate($updatedby);
        }

        // SCRUM-73: whether that person is masked right now (SessionResource) -- kept, so rejoining a
        // group as named doesn't unmask them on this. Not fillable.
        $createSessionDTO->session->updatedby_anonymous = $updatedby instanceof User
            && $createSessionDTO->session->for instanceof GroupTherapy
            && $createSessionDTO->session->hidesIdentityOf($updatedby);

        $createSessionDTO->session->save();

        $session = $createSessionDTO->session->refresh();

        // TT-7.3b-e/SCRUM-236: checked against the FINAL, rewritten $status (not the raw
        // parameter this method received) -- a caller requesting `held` may have been rewritten
        // above to `held_confirmation`, which is not yet the actual clinical event. Deliberately
        // called AFTER the session update has already been saved, not wrapped in any transaction
        // of its own either: billing accrual is a side effect that must degrade to a logged
        // warning on failure, never block or undo the session's own status transition, which is
        // the primary clinical fact being recorded here.
        if ($status === SessionStatusEnum::held->value && $endsForTheFirstTime) {
            RecordOrganizationInvoiceLineForSessionAction::new()->execute($session);

            // TT-7.11b/SCRUM-471: the session's star(s), on the same first-time-held gate as billing -- after the
            // caller's session lock is released, and never blocking the status change.
            BestEffortAfterCommit::run(fn () => AwardSessionHeldStarAction::new()->execute($session));
        }

        // TT-7.11b/SCRUM-471: a held session later ending failed or abandoned (only an administrator can do that to
        // one -- SessionService) loses its star. Nothing to delete for a session that was never held.
        if (in_array($status, [SessionStatusEnum::failed->value, SessionStatusEnum::abandoned->value], true)) {
            // A help chat's star too (help_chat_held, on the same session).
            BestEffortAfterCommit::run(function () use ($session) {
                RevokeCounsellorStarsAction::new()->forStarreable(StarSourceEnum::sessionHeld, $session);
                RevokeCounsellorStarsAction::new()->forStarreable(StarSourceEnum::helpChatHeld, $session);
            });
        }

        return $session;
    }

    private function getUpdatedByBasedOnStatus(CreateSessionDTO $createSessionDTO, string $status)
    {
        if (
            in_array($status, [
                SessionStatusEnum::in_session_confirmation->value,
                SessionStatusEnum::held_confirmation->value,
                SessionStatusEnum::pending->value,
                SessionStatusEnum::abandoned->value,
            ])
        ) {
            return $createSessionDTO->user->counsellor?->is($createSessionDTO->session->addedby)
                ? $createSessionDTO->user->counsellor
                : $createSessionDTO->user;
        }

        return null;
    }
}
