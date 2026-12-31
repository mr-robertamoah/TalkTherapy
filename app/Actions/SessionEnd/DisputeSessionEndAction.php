<?php

namespace App\Actions\SessionEnd;

use App\Actions\Action;
use App\Enums\SessionEndReviewReasonEnum;
use App\Exceptions\SessionException;
use App\Models\Session;
use App\Models\SessionEndReview;
use App\Models\User;
use App\Services\SessionService;

// SCRUM-558 (M5, the user's decision: its own review record): "Something's wrong with this session". The person's words
// (10 to 1000 characters, plain text -- the review keeps them encrypted) go to an administrator's review
// (SendSessionEndToReviewAction: reason disputed, raised by them), which also stops the automatic confirmation (the sweep
// skips a session with an open review). Checked again under the session's row lock: a confirmation, or another concern,
// at the same moment wins.
class DisputeSessionEndAction extends Action
{
    public const NOTE_MIN = 10;

    public const NOTE_MAX = 1000;

    public function execute(User $user, Session $session, mixed $note): SessionEndReview
    {
        EnsureCanDisputeSessionEndAction::new()->execute($user, $session);

        $note = is_string($note) ? trim($note) : '';
        $length = mb_strlen($note);
        if ($length < self::NOTE_MIN || $length > self::NOTE_MAX) {
            throw new SessionException(__('sessions.dispute.errors.reason'), 422);
        }

        // Under the lock, as it is now (SendSessionEndToReviewAction re-checks the status and any open review there too).
        SessionService::new()->withSessionLock($session, fn (Session $locked) => EnsureCanDisputeSessionEndAction::new()->execute($user, $locked));

        $review = SendSessionEndToReviewAction::new()->execute($session, SessionEndReviewReasonEnum::disputed, $user, $note);

        if (! $review) {
            throw new SessionException(__('sessions.dispute.errors.already_in_review'), 422);
        }

        return $review;
    }
}
