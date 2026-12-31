<?php

namespace App\Actions\SessionEnd;

use App\Actions\Action;
use App\Enums\SessionEndReviewReasonEnum;
use App\Enums\SessionStatusEnum;
use App\Exceptions\SessionException;
use App\Models\Session;
use App\Models\SessionEndReview;
use App\Models\User;

// SCRUM-558 (M5, the user's decision: its own review record): "Something's wrong with this session". The person's words
// (10 to 1000 characters, plain text -- the review keeps them encrypted) go to an administrator's review
// (SendSessionEndToReviewAction: reason disputed, raised by them), which also stops the automatic confirmation (the sweep
// skips a session with an open review). Checked again under the session's row lock (SendSessionEndToReviewAction): a
// confirmation, or another concern, at the same moment wins, and the refusal says which.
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

        // SendSessionEndToReviewAction re-checks the status and any open review under the session's lock; when it opens
        // nothing, say which of the two it was, as it is now.
        $review = SendSessionEndToReviewAction::new()->execute($session, SessionEndReviewReasonEnum::disputed, $user, $note);

        if (! $review) {
            $now = $session->fresh();

            throw new SessionException($now?->status === SessionStatusEnum::held_confirmation->value
                ? __('sessions.dispute.errors.already_in_review')
                : __('sessions.dispute.errors.not_waiting'), 422);
        }

        return $review;
    }
}
