<?php

namespace App\Actions\Video;

use App\Actions\Action;
use App\Enums\SpeakingPermissionRevocationReasonEnum;
use App\Models\VideoSessionSpeakingGrant;
use App\Support\VideoJoinLock;
use Illuminate\Support\Facades\Log;
use Throwable;

// TT-3.2f-h/SCRUM-325: reverts any open speaking grant whose member's client hasn't reported
// activity within config('video.speaking_grant_idle_timeout') -- through the SAME shared
// RevokeSpeakingPermissionAction a counsellor's manual revoke uses (reason idle_auto_expiry).
// Only grants in a still-open video call: an ended call has no live attendee to mute. A provider
// failure leaves the grant open for the next run to retry (see revokeGrant()); any other failure
// on one grant is logged and the sweep moves on to the rest.
// SCRUM-376: moved out of AppService.
class ExpireIdleSpeakingGrantsAction extends Action
{
    public function execute(): void
    {
        $timeout = (int) config('video.speaking_grant_idle_timeout');
        // SCRUM-497 (review): the shared idle rule (VideoSessionSpeakingGrant::idleCutoff()/isIdleAt()); the query
        // below is its SQL form.
        $cutoff = VideoSessionSpeakingGrant::idleCutoff();
        // SCRUM-496 (security review L1): a grant this far past its idle deadline has been skipped
        // for a busy lock run after run, so the sweep waits for the lock (its usual short wait) rather
        // than skipping it again; if that wait times out too, the next run tries again (a join holds the
        // lock only briefly, and its TTL is 90s), so a busy lock can only delay the expiry, not prevent it.
        $overdueCutoff = $cutoff->copy()->subSeconds(2 * $timeout);
        $revoke = RevokeSpeakingPermissionAction::new();

        VideoSessionSpeakingGrant::query()
            ->whereNull('revoked_at')
            ->where(fn ($query) => $query
                ->where('last_activity_at', '<=', $cutoff)
                ->orWhere(fn ($query) => $query->whereNull('last_activity_at')->where('granted_at', '<=', $cutoff)))
            ->whereHas('videoSessionParticipant.videoSession', fn ($query) => $query->whereNull('ended_at'))
            ->with(['videoSessionParticipant.videoSession', 'videoSessionParticipant.participant'])
            ->orderBy('id')
            ->get()
            ->each(function (VideoSessionSpeakingGrant $grant) use ($revoke, $cutoff, $overdueCutoff) {
                try {
                    // SCRUM-496: under the member's join lock, so an expiry can't interleave with their
                    // join or automatic rejoin. Not waited for: a member whose join holds it is
                    // skipped, and the next run (every minute) retries them -- until overdue (above).
                    $sessionId = (int) $grant->videoSessionParticipant->videoSession->session_id;
                    $userId = (int) $grant->videoSessionParticipant->participant_id;
                    $expire = fn () => $revoke->revokeGrant($grant, SpeakingPermissionRevocationReasonEnum::idle_auto_expiry, idleCutoff: $cutoff);

                    if ($grant->isIdleAt($overdueCutoff)) {
                        VideoJoinLock::run($sessionId, $userId, $expire);
                    } elseif (! VideoJoinLock::attempt($sessionId, $userId, $expire)) {
                        Log::warning('Skipped expiring an idle speaking grant: the member is joining the video call. Retrying next run.', [
                            'grantId' => $grant->id,
                            'userId' => $userId,
                        ]);
                    }
                } catch (Throwable $exception) {
                    Log::error('Failed to expire an idle speaking grant.', [
                        'grantId' => $grant->id,
                        'exception' => $exception->getMessage(),
                    ]);
                }
            });
    }
}
