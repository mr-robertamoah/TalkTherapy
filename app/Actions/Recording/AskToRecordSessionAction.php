<?php

namespace App\Actions\Recording;

use App\Actions\Action;
use App\Actions\Therapy\EnsureTherapyCanProceedAction;
use App\Actions\Video\EnsureVideoIsAvailableForSessionAction;
use App\Enums\SessionRecordingStatusEnum;
use App\Exceptions\RecordingInProgressException;
use App\Exceptions\RecordingNotAllowedException;
use App\Exceptions\VideoException;
use App\Jobs\ExpireSessionRecordingRequestJob;
use App\Models\Session;
use App\Models\SessionRecording;
use App\Models\SessionRecordingConsent;
use App\Models\Therapy;
use App\Models\User;
use App\Models\VideoSession;
use App\Support\VideoJoinLock;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

// SCRUM-491 (TT-3.4d): the counsellor asks to record the call they're in. Only the session's counsellor: anyone else
// -- the client, a guardian, an administrator, a stranger -- gets the video gate's generic denial, so nobody learns
// anything about a session by asking. Then, as a video join does, EnsureTherapyCanProceedAction (review L4), the
// eligibility gate (which asks SessionRecordingFeature::isOn()), and, under the session's row lock (the one a
// withdrawal and each agreement take): no withdrawal in the session, an open call the counsellor is in (not left or
// taken out of it), and the per-session limit (review L1: video.recording.max_asks_per_session requests in all, and
// none for one consent window after a request ran out).
//
// Asking is NOT agreeing (the SCRUM-491 decision): the request starts consenting with nobody's agreement, and the
// counsellor presses agree like the client does. It is open for video.recording.consent_window_seconds; without both
// agreements by then it becomes not_recorded (ExpireSessionRecordingRequestsAction).
//
// While the call's request is still waiting for answers, asking again returns it (the database's
// one-active-recording-per-call index backs this, and a concurrent ask that loses the insert returns the winner's).
// A recording past that stage (starting, running, stopping, processing) is refused with RecordingInProgressException
// (409, review). A request whose window closed but that wasn't swept yet is ended quietly and replaced.
class AskToRecordSessionAction extends Action
{
    public function execute(Session $session, User $user): SessionRecording
    {
        if (! $session->for instanceof Therapy || ! $session->for->counsellor?->user?->is($user)) {
            throw new VideoException(EnsureVideoIsAvailableForSessionAction::NOT_ALLOWED_TO_JOIN, 422);
        }

        EnsureTherapyCanProceedAction::new()->execute($user, $session->for);
        EnsureRecordingIsAllowedForSessionAction::new()->execute($session, $user);

        try {
            return DB::transaction(fn () => $this->ask($session, $user));
        } catch (UniqueConstraintViolationException $exception) {
            $winner = $this->activeRecordingIn($this->openCall($session)) ?? throw $exception;

            return $winner->isAwaitingConsent() ? $winner : throw new RecordingInProgressException;
        }
    }

    // Under the limit: fewer than max_asks_per_session requests in the session so far, and the last one didn't run
    // out unanswered less than one consent window ago. GetSessionRecordingStateAction asks it for canAsk.
    public function mayAskAgain(int $sessionId): bool
    {
        return $this->limitReached($sessionId) === false && $this->pauseEndsAt($sessionId) === null;
    }

    // SCRUM-492 (review 10): when the pause after an unanswered request ends, if that pause is the only thing stopping
    // another ask (null otherwise -- asking allowed, or the per-session limit reached). The call panel refreshes once
    // then instead of polling. Says nothing about who answered: the request simply ran out, as the status already told.
    public function askPauseEndsAt(int $sessionId): ?CarbonInterface
    {
        return $this->limitReached($sessionId) ? null : $this->pauseEndsAt($sessionId);
    }

    private function limitReached(int $sessionId): bool
    {
        return SessionRecording::query()->where('session_id', $sessionId)->count() >= (int) config('video.recording.max_asks_per_session');
    }

    private function pauseEndsAt(int $sessionId): ?CarbonInterface
    {
        $last = SessionRecording::query()->where('session_id', $sessionId)->latest('id')->first();

        // Ran out unanswered: not_recorded by its expiry, or past its expiry and not swept yet.
        $ranOut = $last
            && in_array($last->status, [SessionRecordingStatusEnum::not_recorded, SessionRecordingStatusEnum::consenting], true)
            && ! $last->consented_at && ! $last->stop_requested_at
            && $last->consent_expires_at?->isPast();

        $endsAt = $ranOut ? $last->consent_expires_at->copy()->addSeconds((int) config('video.recording.consent_window_seconds')) : null;

        return $endsAt?->isFuture() ? $endsAt : null;
    }

    private function ask(Session $session, User $user): SessionRecording
    {
        VideoJoinLock::lockSessionRows($session);

        if (SessionRecordingConsent::sessionHasWithdrawal($session->id)) {
            throw new RecordingNotAllowedException(RecordingNotAllowedException::WITHDRAWN);
        }

        $videoSession = $this->openCall($session);

        if (! $videoSession?->hasActiveParticipant($user)) {
            throw new RecordingNotAllowedException(RecordingNotAllowedException::NO_CALL);
        }

        $before = SessionRecording::publicStatusForSession($session->id);
        $existing = $this->activeRecordingIn($videoSession);

        if ($existing?->isAwaitingConsent()) {
            return $existing;
        }

        // Ended without its own announcement: the new request follows at once, so the status stays "requested".
        if ($existing && ! ExpireSessionRecordingRequestsAction::new()->expire($existing, announce: false)) {
            throw new RecordingInProgressException;
        }

        if (! $this->mayAskAgain($session->id)) {
            throw new RecordingNotAllowedException(RecordingNotAllowedException::ASK_LIMIT);
        }

        $window = (int) config('video.recording.consent_window_seconds');

        $recording = SessionRecording::query()->create([
            'video_session_id' => $videoSession->id,
            'session_id' => $session->id,
            'requested_by_user_id' => $user->id,
            'status' => SessionRecordingStatusEnum::consenting,
            'consent_expires_at' => now()->addSeconds($window),
            'provider' => $videoSession->provider,
        ]);

        SessionRecording::announceIfChanged($session->id, $before);
        ExpireSessionRecordingRequestJob::dispatch($recording->id)->delay(now()->addSeconds($window + 1))->afterCommit();

        return $recording;
    }

    private function openCall(Session $session): ?VideoSession
    {
        return $session->videoSessions()->whereNull('ended_at')->first();
    }

    private function activeRecordingIn(?VideoSession $videoSession): ?SessionRecording
    {
        return $videoSession?->recordings()->whereNonTerminal()->first();
    }
}
