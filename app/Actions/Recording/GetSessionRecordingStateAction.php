<?php

namespace App\Actions\Recording;

use App\Actions\Action;
use App\Enums\SessionRecordingStatusEnum;
use App\Exceptions\VideoException;
use App\Models\Session;
use App\Models\SessionRecording;
use App\Models\SessionRecordingConsent;
use App\Models\Therapy;
use App\Models\User;
use App\Models\VideoSession;
use App\Support\SessionRecordingFeature;
use Throwable;

// SCRUM-491 (TT-3.4d): the recording part of a video join's response (JoinVideoSessionAction), so the call panel
// starts in the right state -- the broadcasts that changed it may have been sent before the joiner subscribed.
// Display only: the ask and agree endpoints re-check everything. Minimal, and only about the joiner:
// - status and version: the session's public status (requested / recording / not_recording) and its version
//   (sessions.recording_status_version) -- a browser drops any later broadcast whose version isn't higher;
// - canAsk: the joiner is the session's counsellor, the eligibility gate passes (recording on), nobody has
//   withdrawn and the per-session limit on asking allows another (AskToRecordSessionAction::mayAskAgain());
// - canWithdraw (SCRUM-492): nobody has withdrawn and the session has a request or a recording to withdraw from (asked
//   for through to available -- not one that never recorded or is already deleted), so the call panel shows the
//   withdraw control. Not looked up while recording is off with nothing in progress (an earlier session recording
//   is withdrawn from SCRUM-493's recordings list then);
// - pendingConsent: a request in this call still waiting for the joiner's own agreement -- its id, the consent
//   wording version and the retention days the wording quotes -- or null. Never anything about the other person's
//   answer.
// SCRUM-492: also what GET sessions.video.recording.state answers, so the panel can refresh after a broadcast.
// With recording off and nothing in progress (every session until it's switched on), nothing else is looked up.
class GetSessionRecordingStateAction extends Action
{
    public function execute(Session $session, User $user, VideoSession $videoSession): array
    {
        [$status, $version] = SessionRecording::publicStateForSession($session->id);
        $idle = ['status' => $status, 'version' => $version, 'canAsk' => false, 'canWithdraw' => false, 'pendingConsent' => null];

        if (! $session->for instanceof Therapy) {
            return $idle;
        }

        if (! SessionRecordingFeature::isOn() && ! SessionRecording::query()->where('session_id', $session->id)->whereNonTerminal()->exists()) {
            return $idle;
        }

        if (SessionRecordingConsent::sessionHasWithdrawal($session->id)) {
            return $idle;
        }

        return [
            ...$idle,
            'canAsk' => (bool) $session->for->counsellor?->user?->is($user)
                && AskToRecordSessionAction::new()->mayAskAgain($session->id)
                && $this->gatePasses($session, $user),
            'canWithdraw' => SessionRecording::query()->where('session_id', $session->id)
                ->whereNotIn('status', SessionRecordingStatusEnum::valuesOf([SessionRecordingStatusEnum::deleted, SessionRecordingStatusEnum::not_recorded, SessionRecordingStatusEnum::failed]))
                ->exists(),
            'pendingConsent' => $this->pendingConsent($user, $videoSession),
        ];
    }

    private function gatePasses(Session $session, User $user): bool
    {
        try {
            EnsureRecordingIsAllowedForSessionAction::new()->execute($session, $user);

            return true;
        } catch (VideoException) {
            return false;
        } catch (Throwable $exception) {
            // Never breaks the join; fails closed.
            report($exception);

            return false;
        }
    }

    private function pendingConsent(User $user, VideoSession $videoSession): ?array
    {
        $recording = $videoSession->recordings()->where('status', SessionRecordingStatusEnum::consenting->value)->first();

        if (! $recording?->isAwaitingConsent()) {
            return null;
        }

        if (SessionRecordingConsent::hasAgreedTo($recording, $user->id)) {
            return null;
        }

        return [
            'recordingId' => $recording->id,
            'wordingVersion' => config('video.recording.consent_wording_version'),
            'retentionDays' => (int) config('video.recording.retention_days'),
        ];
    }
}
