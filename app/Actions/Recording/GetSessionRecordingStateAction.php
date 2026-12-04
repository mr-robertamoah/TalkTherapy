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
use Throwable;

// SCRUM-491 (TT-3.4d): the recording part of a video join's response (JoinVideoSessionAction), so the call panel
// starts in the right state -- the broadcasts that changed it may have been sent before the joiner subscribed.
// Display only: the ask and agree endpoints re-check everything. Minimal, and only about the joiner:
// - status: the session's public status (requested / recording / not_recording);
// - canAsk: the joiner is the session's counsellor, the eligibility gate passes (recording on) and nobody has
//   withdrawn;
// - pendingConsent: a request in this call still waiting for the joiner's own agreement -- its id and the consent
//   wording version -- or null. Never anything about the other person's answer.
class GetSessionRecordingStateAction extends Action
{
    public function execute(Session $session, User $user, VideoSession $videoSession): array
    {
        if (! $session->for instanceof Therapy) {
            return ['status' => SessionRecordingStatusEnum::PUBLIC_NOT_RECORDING, 'canAsk' => false, 'pendingConsent' => null];
        }

        $withdrawn = SessionRecordingConsent::sessionHasWithdrawal($session->id);

        return [
            'status' => SessionRecording::publicStatusForSession($session->id),
            'canAsk' => ! $withdrawn && (bool) $session->for->counsellor?->user?->is($user) && $this->gatePasses($session, $user),
            'pendingConsent' => $withdrawn ? null : $this->pendingConsent($user, $videoSession),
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

        return ['recordingId' => $recording->id, 'wordingVersion' => config('video.recording.consent_wording_version')];
    }
}
