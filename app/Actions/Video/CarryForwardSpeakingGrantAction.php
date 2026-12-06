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
use Closure;
use Illuminate\Support\Collection;

// SCRUM-497 (TT-3.3-follow-up-1b): keeps a receive-only group member's floor across an AUTOMATIC rejoin -- the user's
// decision (2026-12-05): a reload, a Leave or their own "Join video" starts without it, as before. Only
// JoinVideoSessionAction calls it, inside its join transaction, after ensureRejoinAllowed() and once the new join row
// exists, while holding the person's VideoJoinLock -- so no grant, revoke or idle expiry can land in between.
//
// Makes no provider call: the join mints the new token with the carried send rights (asking Daily to change a
// participant who hasn't connected yet would race the connect). Whatever it closes is closed locally only.
//
// For the person's open grants in this call:
//  - none: nothing to do;
//  - they may no longer have the floor (left the group, now a creator/counsellor, or an under-18 whose guardians'
//    consent no longer lets them speak): every open grant closes, and the caller tells the call after commit;
//  - eligible, with an open grant on their latest earlier row that the idle sweep hasn't already passed: that grant
//    closes as REJOINED and a copy opens on the new row (same granter, the idle clock carried unchanged), and any
//    other open grant they hold closes as REJOINED too -- the floor is the person's, and now sits on the new row;
//  - eligible, but the latest earlier row holds no grant (a second tab) or its grant is already idle: nothing is
//    carried and nothing closed, so SCRUM-496's backstop (the sweep, a guardian's "watch only") still mutes the live
//    join, which holds no grant, when it closes those.
class CarryForwardSpeakingGrantAction extends Action
{
    // $speakingNote: the join's cached EnsureMemberMayBeGrantedSpeakingAction::reason() for this person.
    // Returns the grant carried onto $newRow (or null), and the reason to broadcast a revoke with after commit (or null).
    //
    // @return array{0: ?VideoSessionSpeakingGrant, 1: ?SpeakingPermissionRevocationReasonEnum}
    public function execute(Session $session, VideoSession $videoSession, User $user, VideoSessionParticipant $newRow, Closure $speakingNote): array
    {
        $group = $session->for;

        // Only a group has receive-only members, so only a group has grants.
        if (! $group instanceof GroupTherapy) {
            return [null, null];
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
            return [null, null];
        }

        if (! $group->isParticipant($user)) {
            return [null, $this->close($openGrants, SpeakingPermissionRevocationReasonEnum::participant_removed)];
        }

        // A creator or counsellor speaks by their role, never by a grant: the floor isn't needed, and nothing they can
        // do changes, so the call isn't told.
        if (! $group->isReceiveOnlyVideoParticipant($user)) {
            $this->close($openGrants, SpeakingPermissionRevocationReasonEnum::rejoined);

            return [null, null];
        }

        // The minor rule (consent to speak withdrawn or down to "watch only", or anonymous). Broadcast as a plain
        // revoke by SpeakingPermissionChangedEvent, so the call never learns they're under 18.
        if ($speakingNote() !== null) {
            return [null, $this->close($openGrants, SpeakingPermissionRevocationReasonEnum::guardian_consent)];
        }

        $source = $rows->first(fn (VideoSessionParticipant $row) => ! $row->is($newRow));
        $sourceGrant = $source ? $openGrants->firstWhere('video_session_participant_id', $source->id) : null;

        if (! $sourceGrant || $this->isIdle($sourceGrant)) {
            return [null, null];
        }

        $this->close($openGrants, SpeakingPermissionRevocationReasonEnum::rejoined);

        $carried = $newRow->speakingGrants()->create([
            'carried_from_grant_id' => $sourceGrant->id,
            'granted_by_user_id' => $sourceGrant->granted_by_user_id,
            'granted_at' => now(),
            // Unchanged, so rejoining can never reset the idle clock. A grant from before the first activity ping is
            // measured from when it was given, as the sweep does.
            'last_activity_at' => $sourceGrant->last_activity_at ?? $sourceGrant->granted_at,
        ]);

        return [$carried, null];
    }

    // The idle sweep's own test (ExpireIdleSpeakingGrantsAction): past it, the grant is the sweep's to close -- with a
    // provider mute -- not something to carry.
    private function isIdle(VideoSessionSpeakingGrant $grant): bool
    {
        $cutoff = now()->subSeconds((int) config('video.speaking_grant_idle_timeout'));

        return ($grant->last_activity_at ?? $grant->granted_at)->lessThanOrEqualTo($cutoff);
    }

    private function close(Collection $grants, SpeakingPermissionRevocationReasonEnum $reason): SpeakingPermissionRevocationReasonEnum
    {
        VideoSessionSpeakingGrant::query()->whereKey($grants->modelKeys())->update([
            'revoked_at' => now(),
            'revocation_reason' => $reason->value,
        ]);

        return $reason;
    }
}
