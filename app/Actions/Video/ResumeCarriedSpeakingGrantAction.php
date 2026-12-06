<?php

namespace App\Actions\Video;

use App\Actions\Action;
use App\Contracts\VideoProviderInterface;
use App\Enums\SpeakingPermissionRevocationReasonEnum;
use App\Events\SpeakingPermissionChangedEvent;
use App\Exceptions\VideoException;
use App\Models\GroupTherapy;
use App\Models\Session;
use App\Models\User;
use App\Models\VideoSessionSpeakingGrant;
use App\Support\VideoJoinLock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Log;
use Throwable;

// SCRUM-497 (the user's decision D5): a floor an automatic rejoin carried (CarryForwardSpeakingGrantAction) is given back
// here, once the member's browser has connected with its receive-only token -- tokens are never send-capable, so a
// copied one can't be reused against the provider after a revoke. Always self-service ($request->user() only), and the
// answer never says why there was nothing to give back: anything but a usable carried floor is the same no-op.
class ResumeCarriedSpeakingGrantAction extends Action
{
    // The 502's message. The app's own browser doesn't show it (SCRUM-498): useVideoSession.js shows its translated
    // lang line `video.speaking.floor_not_resumed` instead -- keep the two saying the same thing.
    public const COULD_NOT_RESUME = 'We couldn\'t give you the floor back just now. Raise your hand to ask again.';

    // The answer whenever there's nothing to give back -- to anyone, in the call or not (VideoSessionController).
    public const NOTHING = ['canSendAudio' => false, 'canSendVideo' => false, 'speakingGrantIdleRemaining' => null];

    // What the caller may send now, and the seconds left on the floor's idle clock.
    public function execute(Session $session, User $user): array
    {
        if (! $session->for instanceof GroupTherapy) {
            return self::NOTHING;
        }

        // Under their join lock, like every other change to their speaking state (grant, revoke, the idle sweep, a
        // guardian's "watch only", their own rejoin).
        try {
            return VideoJoinLock::run($session->id, $user->id, fn () => $this->resume($session, $user));
        } catch (LockTimeoutException) {
            throw new VideoException('Still joining you to the video call. Please try again in a moment.', 409);
        }
    }

    private function resume(Session $session, User $user): array
    {
        $videoSession = $session->videoSessions()->whereNull('ended_at')->first();
        $live = $videoSession?->activeParticipantFor($user->id);
        $grant = $live?->currentSpeakingGrant();

        // Only a carried floor, on their live join, that the idle sweep may not take yet.
        if (! $grant?->carried_from_grant_id || $grant->isIdleAt(VideoSessionSpeakingGrant::idleCutoff())) {
            return self::NOTHING;
        }

        // Asked again: anything may have changed since the rejoin. A fresh read of the group, as the join makes.
        $session->setRelation('for', $session->for->fresh());
        $carryForward = CarryForwardSpeakingGrantAction::new();
        $reason = $carryForward->ineligibility($session, $user, $grant, fn () => EnsureMemberMayBeGrantedSpeakingAction::new()->reason($session, $user));

        if ($reason) {
            $carryForward->closeFloor($videoSession, $user, $live, $reason);

            return self::NOTHING;
        }

        // The camera rule a counsellor's grant uses (GroupTherapy::allowsCameraFor()): an anonymous member gets audio only.
        $canSendVideo = $session->for->allowsCameraFor($user);

        try {
            app(VideoProviderInterface::class)->updateParticipantCapabilities($videoSession, $user, true, $canSendVideo);
        } catch (Throwable $exception) {
            Log::warning('Provider-side resume of a carried speaking grant failed.', [
                'video_session_id' => $videoSession->id,
                'user_id' => $user->id,
                'exception' => $exception->getMessage(),
            ]);

            // Security re-review L2: closed only once the provider confirms they can't speak -- the failed call may still
            // have applied. Then not left open: nothing may say they can speak while the provider says they can't (the
            // counsellors' lists drop them), and they can raise a hand again. If even the mute fails, the grant stays
            // open for the idle sweep to retry, as for idle_auto_expiry -- never closed unmuted.
            try {
                app(VideoProviderInterface::class)->updateParticipantCapabilities($videoSession, $user, false, false);
            } catch (Throwable $muteException) {
                Log::warning('Provider-side mute after a failed resume also failed; carried grant left for the idle sweep.', [
                    'video_session_id' => $videoSession->id,
                    'user_id' => $user->id,
                    'exception' => $muteException->getMessage(),
                ]);

                throw new VideoException(self::COULD_NOT_RESUME, 502);
            }

            $grant->update(['revoked_at' => now(), 'revocation_reason' => SpeakingPermissionRevocationReasonEnum::manual->value]);
            SpeakingPermissionChangedEvent::dispatch($videoSession, $user->id, false, false, SpeakingPermissionRevocationReasonEnum::manual->value);

            throw new VideoException(self::COULD_NOT_RESUME, 502);
        }

        // As for a counsellor's grant, so counsellors already in the call list them again (with their Revoke control).
        SpeakingPermissionChangedEvent::dispatch($videoSession, $user->id, true, $canSendVideo);

        return ['canSendAudio' => true, 'canSendVideo' => $canSendVideo, 'speakingGrantIdleRemaining' => $grant->secondsUntilIdle()];
    }
}
