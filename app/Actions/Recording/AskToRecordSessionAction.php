<?php

namespace App\Actions\Recording;

use App\Actions\Action;
use App\Actions\Video\EnsureVideoIsAvailableForSessionAction;
use App\Enums\SessionRecordingStatusEnum;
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
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

// SCRUM-491 (TT-3.4d): the counsellor asks to record the call they're in. Only the session's counsellor: anyone else
// -- the client, a guardian, an administrator, a stranger -- gets the video gate's generic denial, so nobody learns
// anything about a session by asking. Then the eligibility gate (which asks SessionRecordingFeature::isOn()), and,
// under the session's row lock (the one a withdrawal takes), no withdrawal in the session and an open call.
//
// Asking is NOT agreeing (the SCRUM-491 decision): the request starts consenting with nobody's agreement, and the
// counsellor presses agree like the client does. It is open for video.recording.consent_window_seconds; without both
// agreements by then it becomes not_recorded (ExpireSessionRecordingRequestsAction).
//
// Idempotent: while the call already has a recording in progress (asked for, starting, running...), that one is
// returned -- the database's one-active-recording-per-call index backs this, and a concurrent ask that loses the
// insert returns the winner's.
class AskToRecordSessionAction extends Action
{
    public function execute(Session $session, User $user): SessionRecording
    {
        if (! $session->for instanceof Therapy || ! $session->for->counsellor?->user?->is($user)) {
            throw new VideoException(EnsureVideoIsAvailableForSessionAction::NOT_ALLOWED_TO_JOIN, 422);
        }

        EnsureRecordingIsAllowedForSessionAction::new()->execute($session, $user);

        try {
            return DB::transaction(fn () => $this->ask($session, $user));
        } catch (UniqueConstraintViolationException $exception) {
            return $this->activeRecordingIn($this->openCall($session)) ?? throw $exception;
        }
    }

    private function ask(Session $session, User $user): SessionRecording
    {
        VideoJoinLock::lockSessionRows($session);

        if (SessionRecordingConsent::sessionHasWithdrawal($session->id)) {
            throw new RecordingNotAllowedException(RecordingNotAllowedException::WITHDRAWN);
        }

        $videoSession = $this->openCall($session) ?? throw new RecordingNotAllowedException(RecordingNotAllowedException::NO_CALL);
        $existing = $this->activeRecordingIn($videoSession);

        // A request whose window has closed but that hasn't been swept yet makes way for the new one.
        if ($existing && ! ExpireSessionRecordingRequestsAction::new()->expire($existing)) {
            return $existing;
        }

        $before = SessionRecording::publicStatusForSession($session->id);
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
