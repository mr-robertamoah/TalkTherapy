<?php

namespace App\Actions\Video;

use App\Actions\Action;
use App\Contracts\VideoProviderInterface;
use App\Enums\SpeakingPermissionRevocationReasonEnum;
use App\Events\SpeakingPermissionChangedEvent;
use App\Exceptions\VideoException;
use App\Models\Session;
use App\Models\User;
use App\Models\VideoSession;
use App\Models\VideoSessionParticipant;
use App\Models\VideoSessionSpeakingGrant;
use App\Support\VideoJoinLock;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

// TT-3.2f-f/SCRUM-323: the ONE revoke implementation (architect's explicit design requirement) --
// execute() is a counsellor's manual revoke; revokeGrant() is the shared core that TT-3.2f-h's
// idle sweep and TT-3.2f-i's removal cleanup call directly with their own revocation reason.
//
// SCRUM-496: execute() takes the target's VideoJoinLock; revokeAllFor()/revokeGrant() never do --
// the removals (RemovePersonFromLiveCallsAction, and RemoveParticipantFromVideoSessionAction through
// EjectVideoParticipantAction) call them while already holding it, and the lock isn't re-entrant.
// ExpireIdleSpeakingGrantsAction takes it itself around revokeGrant().
class RevokeSpeakingPermissionAction extends Action
{
    // Mirrors RemoveParticipantFromVideoSessionAction: a target that isn't in the call is a safe
    // no-op.
    //
    // Security-review finding: grants belong to one join row, but the provider capability belongs
    // to the PERSON -- after a reconnect (a new join row, the old one possibly still open, see
    // SCRUM-330) the live row can have no grant while a stale row still does, and on Chime a
    // re-created attendee may keep its old SendReceive capability. So a manual revoke closes every
    // open grant this user holds in the call, and always ends by asserting receive-only at the
    // provider for their live join -- "revoked" is never reported without that having happened.
    public function execute(Session $session, User $actingUser, int $targetUserId): void
    {
        EnsureCanModerateSpeakingPermissionAction::new()->execute($session, $actingUser, $targetUserId);

        // SCRUM-496: under the target's join lock, after authorization -- a rejoin landing between
        // reading their live row and revoking would otherwise leave the revoke closing the old row's
        // grant locally only, with no provider mute.
        VideoJoinLock::runOrConflict($session->id, $targetUserId, function () use ($session, $actingUser, $targetUserId) {
            $videoSession = $session->videoSessions()->whereNull('ended_at')->first();
            $liveParticipant = $videoSession?->activeParticipantFor($targetUserId);

            if (! $videoSession) {
                return;
            }

            // SCRUM-497 (review M2): not in the call right now (between a drop and their rejoin), but a grant of theirs may
            // still be open on a closed row -- closed here, so a later rejoin has nothing to carry. Locally only: no live
            // join to mute, and the rejoin's token is receive-only. Same answer either way, as for anyone not in the call.
            if (! $liveParticipant) {
                VideoSessionSpeakingGrant::query()
                    ->whereNull('revoked_at')
                    ->whereIn('video_session_participant_id', $videoSession->participantRowsFor($targetUserId)->select('id'))
                    ->update([
                        'revoked_at' => now(),
                        'revoked_by_user_id' => $actingUser->id,
                        'revocation_reason' => SpeakingPermissionRevocationReasonEnum::manual->value,
                    ]);

                return;
            }

            $revoked = $this->revokeAllFor($videoSession, $liveParticipant, SpeakingPermissionRevocationReasonEnum::manual, $actingUser);

            if (! $revoked->contains('video_session_participant_id', $liveParticipant->id)) {
                $this->muteAtProvider($videoSession, $liveParticipant->participant, SpeakingPermissionRevocationReasonEnum::manual);
            }
        });
    }

    // Closes every open grant this participant's user holds in the call, across ALL their join rows
    // -- stale rows first (closed locally only, see revokeGrant() -- or, for the idle and guardian
    // reasons with no grant on the live row, muting the live join), the live row's own grant last,
    // since that's the one call that actually reaches the provider. Shared by the manual revoke above
    // and TT-3.2f-i/SCRUM-326's removal cleanup. Returns the open grants it found. Does no
    // authorization of its own -- callers must have authorized the acting user already.
    public function revokeAllFor(VideoSession $videoSession, VideoSessionParticipant $liveParticipant, SpeakingPermissionRevocationReasonEnum $reason, ?User $revokedBy = null): Collection
    {
        $openGrants = VideoSessionSpeakingGrant::query()
            ->whereNull('revoked_at')
            ->whereIn('video_session_participant_id', $videoSession->participantRowsFor($liveParticipant->participant_id)->select('id'))
            ->get()
            ->sortBy(fn (VideoSessionSpeakingGrant $grant) => $grant->video_session_participant_id === $liveParticipant->id);

        foreach ($openGrants as $grant) {
            $this->revokeGrant($grant, $reason, $revokedBy);
        }

        return $openGrants;
    }

    // Pushes receive-only to the provider without any grant row involved -- for when a grant sat on
    // a STALE join row (closed locally only) but a reconnected attendee may still carry its old
    // publish capability (Chime reuses attendees by ExternalUserId). Failure follows the same
    // per-reason rule as revokeGrant(). Broadcast like a live-join revoke (TT-3.2f-j/SCRUM-327): it
    // does change what the user's current join can do.
    // Whether the provider took their microphone and camera away.
    public function muteAtProvider(VideoSession $videoSession, User $targetUser, SpeakingPermissionRevocationReasonEnum $reason): bool
    {
        if ($this->revokedAtProvider($videoSession, $targetUser, $reason)) {
            SpeakingPermissionChangedEvent::dispatch($videoSession, $targetUser->id, false, false, $reason->value);

            return true;
        }

        return false;
    }

    // Provider failure handling depends on WHY the grant is being revoked -- an explicit decision,
    // not the best-effort default (see VideoProviderInterface::updateParticipantCapabilities()):
    // - manual: fail loudly (502) and leave the grant open. A counsellor told "revoked" while the
    //   member can still speak is the worst outcome; they can retry or remove the member instead.
    // - idle_auto_expiry: log and leave the grant open, so the next sweep retries. Closing it
    //   locally would strand a member still publishing at the provider with no open grant left
    //   for anyone (sweep or counsellor) to find and revoke again.
    // - participant_removed: log and close locally anyway -- the member is being ejected from the
    //   room regardless, so their publish capability stops mattering.
    //
    // Callers must not wrap this in their own outer transaction: the broadcast below relies on
    // this method's own transaction having committed (after_commit=false, see
    // JoinVideoSessionAction::currentOrNewVideoSessionAndJoin()).
    //
    // $idleCutoff (TT-3.2f-h/SCRUM-325, idle sweep only): re-checked under the lock, so a ping that
    // landed after the sweep's own query never gets an active speaker muted.
    public function revokeGrant(VideoSessionSpeakingGrant $grant, SpeakingPermissionRevocationReasonEnum $reason, ?User $revokedBy = null, ?Carbon $idleCutoff = null): void
    {
        $videoSession = $grant->videoSessionParticipant->videoSession;
        // withTrashed (SCRUM-325 security review): a soft-deleted user's polymorphic participant
        // resolves to null, which would make every sweep throw on their grant forever -- they still
        // need muting at the provider and their grant closed.
        $targetUser = User::withTrashed()->find($grant->videoSessionParticipant->participant_id);

        // TT-3.2f-j/SCRUM-327: only a revoke on the user's live join changes what they can do right
        // now -- closing a stale row's grant must not tell their client (or the counsellors' speaker
        // list) that they were muted while their current join may still hold a valid grant. True
        // whenever this revoke muted their live join at the provider.
        $wasCurrentJoin = false;

        $wasRevoked = DB::transaction(function () use ($grant, $reason, $revokedBy, $videoSession, $targetUser, $idleCutoff, &$wasCurrentJoin) {
            // Same lock as grant/raise/lower take, so every speaking-state change for a participant
            // is serialized behind one row -- a revoke can't interleave with a grant, or with the
            // idle sweep racing a manual revoke.
            $participant = VideoSessionParticipant::query()->lockForUpdate()->find($grant->video_session_participant_id);
            $grant = VideoSessionSpeakingGrant::query()->find($grant->id);

            if (! $grant->isActive()) {
                return false;
            }

            if ($idleCutoff && ! $grant->isIdleAt($idleCutoff)) {
                return false;
            }

            // The provider identifies people by user id, not by join-cycle -- a grant left open on a
            // stale row (a leave or reconnect that never closed it, see SCRUM-330) must not mute the
            // same person's CURRENT join, which may hold a newer, valid grant. Only touch the
            // provider when this grant's own row is the user's live one; otherwise just close it.
            $liveRow = $videoSession->activeParticipantFor($targetUser->id);
            $isCurrentJoin = $participant->isActive() && $liveRow?->is($participant);

            // SCRUM-496 (security review M1): ...unless their live join holds no grant of its own. A
            // rejoin leaves the replaced row's grant open, and a reused Chime attendee may still
            // carry its send rights, so the idle sweep and a guardian's "watch only" mute the live
            // join before closing it -- execute() and EjectVideoParticipantAction already do this
            // for manual and removal revokes themselves. Same failure rule as a live grant: the
            // grant stays open for the next sweep, or for the guardian path to take them out.
            $mutesStaleGrantsJoin = ! $isCurrentJoin
                && $liveRow
                && in_array($reason, [SpeakingPermissionRevocationReasonEnum::idle_auto_expiry, SpeakingPermissionRevocationReasonEnum::guardian_consent], true)
                && ! $liveRow->currentSpeakingGrant();

            if (($isCurrentJoin || $mutesStaleGrantsJoin) && ! $this->revokedAtProvider($videoSession, $targetUser, $reason)) {
                return false;
            }

            $wasCurrentJoin = $isCurrentJoin || $mutesStaleGrantsJoin;

            $grant->update([
                'revoked_at' => now(),
                'revoked_by_user_id' => $revokedBy?->id,
                'revocation_reason' => $reason->value,
            ]);

            return true;
        });

        if ($wasRevoked && $wasCurrentJoin) {
            SpeakingPermissionChangedEvent::dispatch($videoSession, $targetUser->id, false, false, $reason->value);
        }
    }

    // Returns whether the grant should be closed locally -- see revokeGrant()'s own comment.
    private function revokedAtProvider(VideoSession $videoSession, User $targetUser, SpeakingPermissionRevocationReasonEnum $reason): bool
    {
        try {
            app(VideoProviderInterface::class)->updateParticipantCapabilities($videoSession, $targetUser, false, false);

            return true;
        } catch (Throwable $exception) {
            Log::warning('Provider-side speaking-permission revoke failed.', [
                'video_session_id' => $videoSession->id,
                'target_user_id' => $targetUser->id,
                'revocation_reason' => $reason->value,
                'exception' => $exception->getMessage(),
            ]);

            return match ($reason) {
                SpeakingPermissionRevocationReasonEnum::manual => throw new VideoException('Unable to revoke speaking permission right now. Please try again, or remove them from the call.', 502),
                SpeakingPermissionRevocationReasonEnum::idle_auto_expiry => false,
                SpeakingPermissionRevocationReasonEnum::participant_removed => true,
                // SCRUM-329: the caller takes them out of the call instead (RemovePersonFromLiveCallsAction).
                SpeakingPermissionRevocationReasonEnum::guardian_consent => false,
                // SCRUM-497: never sent here -- the carry closes grants locally, with no provider call. Kept open if it
                // ever is, the safe way round.
                SpeakingPermissionRevocationReasonEnum::rejoined => false,
                // SCRUM-497 (review M1): they left the call, so their microphone stops mattering, as for a removal.
                SpeakingPermissionRevocationReasonEnum::left => true,
            };
        }
    }
}
