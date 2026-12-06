<?php

namespace App\Actions\Video;

use App\Actions\Action;
use App\Enums\SpeakingPermissionRevocationReasonEnum;
use App\Exceptions\VideoException;
use App\Models\Session;
use App\Models\User;
use App\Models\VideoSession;
use App\Support\VideoJoinLock;
use Illuminate\Contracts\Cache\LockTimeoutException;

// TT-3.1a/SCRUM-274: a self-leave -- records this user's own departure without ending the room
// for the other participant, and deliberately never touches Session.status (see TT-3.1d, which
// builds the actual disconnect/reconnect UX on top of this). Ending the whole room for everyone
// is EndVideoSessionAction's own, separate job.
class LeaveVideoSessionAction extends Action
{
    public const NOT_ALLOWED = 'You are not allowed to leave this session\'s video call.';

    // TT-3.1b/SCRUM-275: security-review finding on TT-3.1a -- this action performed no
    // authorization check of its own, safe only because nothing called it yet. Now that
    // VideoSessionController derives $user from auth()->user() and calls this directly, a
    // non-participant must be rejected explicitly rather than relying on the update query below
    // simply matching no row for them (which would silently no-op instead of surfacing an error).
    public function execute(Session $session, User $user): void
    {
        if ($session->isNotParticipant($user)) {
            throw new VideoException(self::NOT_ALLOWED, 422);
        }

        $videoSession = $session->videoSessions()->whereNull('ended_at')->first();

        if (! $videoSession) {
            return;
        }

        // SCRUM-497 (review M1): under their join lock, like every other change to their speaking state.
        try {
            VideoJoinLock::run($session->id, $user->id, fn () => $this->leave($videoSession, $user));
        } catch (LockTimeoutException) {
            throw new VideoException('Still joining you to the video call. Please try again in a moment.', 409);
        }
    }

    private function leave(VideoSession $videoSession, User $user): void
    {
        $live = $videoSession->activeParticipantFor($user->id);

        if (! $live) {
            return;
        }

        // SCRUM-497 (review M1): leaving gives up the floor (reason LEFT) -- a later automatic "rejoin" (or a forged one)
        // has nothing to carry. Muted at the provider while the row is still live, best effort (they're going anyway),
        // and the counsellors' lists drop them. A grant only on a stale row is muted the same way, as a manual revoke does.
        $revoke = RevokeSpeakingPermissionAction::new();
        $revoked = $revoke->revokeAllFor($videoSession, $live, SpeakingPermissionRevocationReasonEnum::left);

        if ($revoked->isNotEmpty() && ! $revoked->contains('video_session_participant_id', $live->id)) {
            $revoke->muteAtProvider($videoSession, $user, SpeakingPermissionRevocationReasonEnum::left);
        }

        $live->update(['left_at' => now()]);
    }
}
