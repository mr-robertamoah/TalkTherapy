<?php

namespace App\Actions\Video;

use App\Actions\Action;
use App\Enums\SpeakingPermissionRevocationReasonEnum;
use App\Models\GroupTherapy;
use App\Models\Session;
use App\Models\User;
use App\Models\VideoSession;
use App\Models\VideoSessionParticipant;
use App\Models\VideoSessionSpeakingGrant;
use App\Support\SpeakingGrantCarry;
use Closure;
use Throwable;

// SCRUM-497 (TT-3.3-follow-up-1b): keeps a receive-only group member's floor across an AUTOMATIC rejoin -- the user's
// decision (2026-12-05): a reload, a Leave or their own "Join video" starts without it, as before. Only the join calls
// execute(), once the rejoin's token is minted, while holding the person's VideoJoinLock -- so no grant, revoke or idle
// expiry can land in between.
//
// It only moves the grant: the token stays receive-only (the user's decision D5 -- a send-capable token could be
// copied and reused against the provider after a revoke), and the member's browser asks for the floor back once it has
// connected (ResumeCarriedSpeakingGrantAction), which re-checks all of this and tells the provider.
//
// For the person's open grants in this call:
//  - none: nothing to do;
//  - they may no longer have the floor (ineligibility()): nothing is closed here -- the join closes the floor through
//    closeFloor() (muting at the provider, and telling the call);
//  - eligible, with an open grant on the latest of their rows that were still open when the rejoin arrived (the
//    connection that dropped), the grant not idle: that grant closes as
//    REJOINED and a copy opens on the new row (same granter, the idle clock carried unchanged), and any other open grant
//    they hold closes as REJOINED too -- the floor is the person's, and now sits on the new row;
//  - otherwise (a second tab joined after the one with the floor, a reload, an idle grant): nothing carried and nothing
//    closed, so SCRUM-496's backstop (the sweep, a guardian's "watch only") still mutes the live join, which holds no
//    grant, when it closes those.
class CarryForwardSpeakingGrantAction extends Action
{
    // $openRowIds: the person's rows in this call that were still open when the rejoin arrived.
    // $speakingNote: the join's cached EnsureMemberMayBeGrantedSpeakingAction::reason() for this person.
    public function execute(Session $session, VideoSession $videoSession, User $user, VideoSessionParticipant $newRow, array $openRowIds, Closure $speakingNote): SpeakingGrantCarry
    {
        // Only a group has receive-only members, so only a group has grants.
        if (! $session->for instanceof GroupTherapy) {
            return new SpeakingGrantCarry;
        }

        // Every row of theirs in this call, newest first -- locked before their grants are read (a grant, a revoke and
        // the idle sweep lock the row they act on).
        $rows = $videoSession->participantRowsFor($user->id)
            ->lockForUpdate()
            ->orderByDesc('joined_at')
            ->orderByDesc('id')
            ->get();

        $openGrants = VideoSessionSpeakingGrant::query()
            ->whereNull('revoked_at')
            ->whereIn('video_session_participant_id', $rows->pluck('id'))
            ->get();

        if ($openGrants->isEmpty()) {
            return new SpeakingGrantCarry;
        }

        // The connection that dropped: the latest of their rows still open when the rejoin arrived -- never a row they
        // left, or one a failed rejoin opened and closed again (a failed mint leaves the dropped row open, so the next
        // rejoin still finds it). A reload or a second tab is the latest open row, holding no grant: nothing is carried.
        $source = $rows->first(fn (VideoSessionParticipant $row) => in_array($row->id, $openRowIds, true));
        $sourceGrant = $source ? $openGrants->firstWhere('video_session_participant_id', $source->id) : null;

        if ($reason = $this->ineligibility($session, $user, $sourceGrant, $speakingNote)) {
            return new SpeakingGrantCarry(closeFloorFor: $reason);
        }

        // Past the idle cutoff, the grant is the sweep's to close -- with a provider mute -- not something to carry.
        if (! $sourceGrant || $sourceGrant->isIdleAt(VideoSessionSpeakingGrant::idleCutoff())) {
            return new SpeakingGrantCarry;
        }

        $this->closeLocally($openGrants->modelKeys(), SpeakingPermissionRevocationReasonEnum::rejoined);

        return new SpeakingGrantCarry($newRow->speakingGrants()->create([
            'carried_from_grant_id' => $sourceGrant->id,
            'granted_by_user_id' => $sourceGrant->granted_by_user_id,
            'granted_at' => now(),
            // Unchanged, so rejoining can never reset the idle clock (from the grant itself, before the first ping).
            'last_activity_at' => $sourceGrant->idleSince(),
        ]));
    }

    // Why this person may no longer hold the floor they had, or null. The same checks a counsellor's grant makes
    // (GrantSpeakingPermissionAction::grant(): a participant of the group, receive-only, the minor rule), plus that
    // whoever gave the floor is still one of the group's counsellors (review L2) -- a carried floor is still theirs.
    // Asked by the rejoin and again by the resume. Callers hold the person's join lock and a fresh `$session->for`.
    public function ineligibility(Session $session, User $user, ?VideoSessionSpeakingGrant $grant, Closure $speakingNote): ?SpeakingPermissionRevocationReasonEnum
    {
        $group = $session->for;

        if (! $group->isParticipant($user)) {
            return SpeakingPermissionRevocationReasonEnum::participant_removed;
        }

        // A creator or counsellor speaks by their role, never by a grant.
        if (! $group->isReceiveOnlyVideoParticipant($user)) {
            return SpeakingPermissionRevocationReasonEnum::rejoined;
        }

        // The minor rule (consent to speak withdrawn or down to "watch only", or anonymous).
        if ($speakingNote() !== null) {
            return SpeakingPermissionRevocationReasonEnum::guardian_consent;
        }

        $granter = $grant ? User::query()->find($grant->granted_by_user_id) : null;

        if ($grant && ! ($granter && $group->isCounsellorUser($granter))) {
            return SpeakingPermissionRevocationReasonEnum::manual;
        }

        return null;
    }

    // Closes every open grant this person holds in the call, for an ineligibility() reason, with $live their live join.
    // The caller holds their join lock and no DB transaction (the revokes broadcast after their own commit).
    //  - guardian_consent: as a guardian's "watch only" does (RemovePersonFromLiveCallsAction::stopSpeaking()) -- muted at
    //    the provider and told to the call as a plain revoke, or taken out of the call if the provider can't mute them;
    //  - participant_removed: closed and muted at the provider, as a removal does (EjectVideoParticipantAction);
    //    the live-call removal for someone who left the group takes them out;
    //  - manual (whoever gave the floor is no longer a counsellor here): closed, then muted at the provider best effort
    //    (security re-review L1) -- an earlier resume may already have let them speak, and a reused Chime attendee may
    //    still carry send rights; a successful mute tells the call, as a plain revoke;
    //  - rejoined (now a creator or counsellor): closed locally, nothing muted or told -- they speak by their role.
    public function closeFloor(VideoSession $videoSession, User $user, VideoSessionParticipant $live, SpeakingPermissionRevocationReasonEnum $reason): void
    {
        if ($reason === SpeakingPermissionRevocationReasonEnum::guardian_consent) {
            RemovePersonFromLiveCallsAction::new()->stopSpeaking($user, $live);

            return;
        }

        if ($reason === SpeakingPermissionRevocationReasonEnum::participant_removed) {
            $revoke = RevokeSpeakingPermissionAction::new();
            $revoked = $revoke->revokeAllFor($videoSession, $live, $reason);

            if ($revoked->isNotEmpty() && ! $revoked->contains('video_session_participant_id', $live->id)) {
                $revoke->muteAtProvider($videoSession, $user, $reason);
            }

            return;
        }

        $grantIds = VideoSessionSpeakingGrant::query()
            ->whereNull('revoked_at')
            ->whereIn('video_session_participant_id', $videoSession->participantRowsFor($user->id)->select('id'))
            ->pluck('id')
            ->all();

        $this->closeLocally($grantIds, $reason);

        if ($grantIds && $reason !== SpeakingPermissionRevocationReasonEnum::rejoined) {
            // Best effort: a failure is logged by the revoke (and a manual reason's 502 isn't the caller's to surface).
            // The grant is already closed either way -- nothing on our side may let them speak.
            try {
                RevokeSpeakingPermissionAction::new()->muteAtProvider($videoSession, $user, $reason);
            } catch (Throwable) {
                //
            }
        }
    }

    private function closeLocally(array $grantIds, SpeakingPermissionRevocationReasonEnum $reason): void
    {
        VideoSessionSpeakingGrant::query()->whereKey($grantIds)->whereNull('revoked_at')->update([
            'revoked_at' => now(),
            'revocation_reason' => $reason->value,
        ]);
    }
}
