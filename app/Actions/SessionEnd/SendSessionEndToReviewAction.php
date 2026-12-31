<?php

namespace App\Actions\SessionEnd;

use App\Actions\Action;
use App\Actions\Admin\GetAdminToDoCountsAction;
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
// every administrator the session doesn't involve is alerted (AdminAuthority::over), with the support address as the
// fallback when none can be (NotifyUninvolvedAdminsAction logs that as critical); then the people in the session (and
// a minor's guardians) are told an administrator will decide (never why, never who) -- each step best effort. Null when it no longer waits, or already has a review.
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

        // The admin to-do counts and badge include open reviews.
        GetAdminToDoCountsAction::forgetAfterCommit(['session_end_review' => $review->public_id]);

        // The administrators first: a failure telling the participants must never leave a review nobody knows about.
        BestEffortAfterCommit::run(fn () => NotifyUninvolvedAdminsAction::new()->execute(
            fn (User $admin) => ! AdminAuthority::over($admin, $session),
            new SessionEndReviewAdminNotification($review->public_id, $reason->value),
            about: 'a session end waiting for review',
            fallbackMailbox: SupportEmail::address() ?: null,
        ));

        // Then its people (guardians of a minor too), best effort. A concern raised by one of them (SCRUM-558 M5) is told to
        // everyone else as just that -- never who raised it or what they wrote.
        $disputed = $reason === SessionEndReviewReasonEnum::disputed;
        BestEffortAfterCommit::run(fn () => Notification::send(
            $session->peopleToldAboutItsEnd($disputed && $raisedBy instanceof User ? $raisedBy : null),
            new SessionEndOutcomeNotification($session, $disputed ? SessionEndOutcomeNotification::DISPUTED : SessionEndOutcomeNotification::SENT_FOR_REVIEW),
        ));

        return $review;
    }
}
