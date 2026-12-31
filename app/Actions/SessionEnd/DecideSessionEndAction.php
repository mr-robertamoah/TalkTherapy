<?php

namespace App\Actions\SessionEnd;

use App\Actions\Action;
use App\Actions\Admin\GetAdminToDoCountsAction;
use App\Actions\Recording\EndSessionRecordingsAction;
use App\Actions\Session\ChangeSessionStatusAction;
use App\DTOs\CreateSessionDTO;
use App\Enums\SessionEndReviewDecisionEnum;
use App\Enums\SessionEndReviewStatusEnum;
use App\Enums\SessionStatusEnum;
use App\Events\SessionUpdatedEvent;
use App\Exceptions\SessionException;
use App\Models\Session;
use App\Models\SessionEndReview;
use App\Models\User;
use App\Notifications\SessionEndOutcomeNotification;
use App\Services\SessionService;
use App\Support\AdminAuthority;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

// SCRUM-558 (M5): an administrator decides a session's end that waits for one (session_end_reviews) -- the only place
// an administrator can make a session held without the other side confirming it.
//  - Only an administrator the session doesn't involve (AdminAuthority::over); anyone else gets "not found", as on the page.
//  - Under the session's row lock, only while the review is open and the session still waits for its end.
//  - held: the same change as a person's confirmation (ChangeSessionStatusAction -- billed and starred only the first
//    time it is held). Allowed for a session whose therapy can't go on (a suspended counsellor, a paused minor): the
//    administrator decided it, and the page warned them.
//  - abandoned: the same change as an administrator closing a session (no billing; a star it earned is taken back).
//    Its client is pointed to their payments to ask for a refund -- nothing is refunded automatically.
// A reason is required; the review keeps it with who decided and when (the audit), and its open_session_id is cleared
// so a later review of the session can open. Everyone in the session is told the outcome -- never who decided or why.
class DecideSessionEndAction extends Action
{
    public const REASON_MIN = 10;

    public const REASON_MAX = 1000;

    public const NOT_FOUND = 'That review no longer exists.';

    public function execute(User $admin, ?SessionEndReview $review, SessionEndReviewDecisionEnum $decision, mixed $reason): SessionEndReview
    {
        $session = $review?->session;
        if (! $review || ! $session || ! AdminAuthority::over($admin, $session)) {
            throw new SessionException(self::NOT_FOUND, 404);
        }

        $reason = is_string($reason) ? trim($reason) : '';
        if (mb_strlen($reason) < self::REASON_MIN || mb_strlen($reason) > self::REASON_MAX) {
            throw new SessionException('Give a reason of '.self::REASON_MIN.' to '.self::REASON_MAX.' characters.', 422);
        }

        $decided = SessionService::new()->withSessionLock($session, function (Session $locked) use ($admin, $review, $decision, $reason) {
            $current = SessionEndReview::query()->whereKey($review->id)->lockForUpdate()->first();
            if (! $current || ! $current->isOpen()) {
                throw new SessionException('This review has already been decided.', 422);
            }

            if ($locked->status !== SessionStatusEnum::held_confirmation->value) {
                throw new SessionException('This session isn\'t waiting for its end to be confirmed any more.', 422);
            }

            $held = $decision === SessionEndReviewDecisionEnum::held;
            ChangeSessionStatusAction::new()->execute(
                CreateSessionDTO::new()->fromArray(['session' => $locked, 'user' => $held ? null : $admin]),
                $held ? SessionStatusEnum::held->value : SessionStatusEnum::abandoned->value,
            );

            $current->forceFill([
                'status' => SessionEndReviewStatusEnum::decided,
                'decision' => $decision,
                'decided_by_id' => $admin->id,
                'decision_reason' => $reason,
                'decided_at' => now(),
                'open_session_id' => null,
            ])->save();

            return $current;
        });

        $session->refresh();
        GetAdminToDoCountsAction::forgetAfterCommit(['session_end_review' => $decided->public_id]);

        // A record of every decision (never the reasons).
        Log::info('A session end review was decided.', ['review' => $decided->public_id, 'session_id' => $session->id, 'decision' => $decision->value, 'admin_user_id' => $admin->id]);

        EndSessionRecordingsAction::queue($session->id);
        broadcast(new SessionUpdatedEvent($session));

        Notification::send($session->peopleToldAboutItsEnd(), new SessionEndOutcomeNotification(
            $session,
            $decision === SessionEndReviewDecisionEnum::held ? SessionEndOutcomeNotification::DECIDED_HELD : SessionEndOutcomeNotification::DECIDED_ABANDONED,
        ));

        return $decided;
    }
}
