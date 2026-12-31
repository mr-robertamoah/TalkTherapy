<?php

namespace App\Actions\SessionEnd;

use App\Actions\Action;
use App\Actions\Admin\NotifyUninvolvedAdminsAction;
use App\Enums\SessionEndReviewReasonEnum;
use App\Enums\SessionStatusEnum;
use App\Models\Session;
use App\Models\SessionEndReview;
use App\Models\User;
use App\Notifications\SessionEndOutcomeNotification;
use App\Notifications\SessionEndReviewAdminNotification;
use App\Services\SessionService;
use App\Support\AdminAuthority;
use App\Support\BestEffortAfterCommit;
use App\Support\SupportEmail;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Notification;

// SCRUM-558: the one place a session's end goes to an administrator's review (session_end_reviews) -- a dispute (M5), or
// an end the platform won't confirm by itself (AutoConfirmSessionEndsAction: the therapy can't go on, whoever asked is
// gone, or it waited since before this shipped). Under the session's row lock, only while it still waits for its end
// (HELD_CONFIRMATION) and has no open review (the database's open_session_id unique backs this up). Then, after commit:
// the people in the session are told an administrator will decide (never why, never who), and every administrator the
// session doesn't involve is alerted (AdminAuthority::over), with the support address as the fallback when none can be
// (NotifyUninvolvedAdminsAction logs that as critical). Null when it no longer waits, or already has a review.
class SendSessionEndToReviewAction extends Action
{
    public function execute(Session $session, SessionEndReviewReasonEnum $reason, ?Model $raisedBy = null, ?string $note = null): ?SessionEndReview
    {
        $review = SessionService::new()->withSessionLock($session, function (Session $locked) use ($reason, $raisedBy, $note) {
            if ($locked->status !== SessionStatusEnum::held_confirmation->value || $locked->endReviews()->open()->exists()) {
                return null;
            }

            $review = new SessionEndReview(['session_id' => $locked->id, 'reason' => $reason->value, 'note' => $note]);
            if ($raisedBy) {
                $review->raisedBy()->associate($raisedBy);
            }
            $review->save();

            return $review;
        });

        if (! $review) {
            return null;
        }

        $participants = collect($session->for ? $session->users : [])->filter(fn ($user) => $user instanceof User)->unique('id')->values();
        Notification::send($participants, new SessionEndOutcomeNotification($session, SessionEndOutcomeNotification::SENT_FOR_REVIEW));

        BestEffortAfterCommit::run(fn () => NotifyUninvolvedAdminsAction::new()->execute(
            fn (User $admin) => ! AdminAuthority::over($admin, $session),
            new SessionEndReviewAdminNotification($review->public_id, $reason->value),
            about: 'a session end waiting for review',
            fallbackMailbox: SupportEmail::address() ?: null,
        ));

        return $review;
    }
}
