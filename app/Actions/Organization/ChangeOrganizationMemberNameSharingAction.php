<?php

namespace App\Actions\Organization;

use App\Actions\Action;
use App\Exceptions\OrganizationException;
use App\Models\OrganizationMember;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

// SCRUM-535 (P7): a member turning on or off "Let <organisation> see my name on what it pays for"
// (organization_members.name_shared_with_org_at). Only the member themselves -- anyone else's membership, or one that
// doesn't exist, is the same "not found". Turning it off is always allowed (an ended member's past rows are still on
// the organisation's reconciliation). Turning it on needs:
// - an active membership of an organisation that still exists (canTurnOnNameSharing());
// - an adult (security S-L3, pending the user's confirmation): a minor is never named, so they can't consent to it.
// It takes effect at once: the reconciliation reads consent fresh on every request (OrganizationReconciliationMemberLabel).
// An actual change is logged (who, which membership, on or off) as the reconciliation exports are -- there is no
// consent-events table for memberships.
class ChangeOrganizationMemberNameSharingAction extends Action
{
    public function execute(User $user, ?OrganizationMember $membership, bool $share): OrganizationMember
    {
        if (! $membership || $membership->user_id !== $user->id) {
            throw new OrganizationException(__('organizations.mine.name_sharing.not_found'), 404);
        }

        if ($share && ! $user->isAdult()) {
            throw new OrganizationException(__('organizations.mine.name_sharing.minor'), 422);
        }

        [$membership, $changed] = DB::transaction(function () use ($membership, $share) {
            $membership = OrganizationMember::query()->lockForUpdate()->findOrFail($membership->id);

            if ($share && ! $membership->canTurnOnNameSharing()) {
                throw new OrganizationException(__('organizations.mine.name_sharing.ended'), 422);
            }

            // Turning on again keeps the first consent's time; turning off clears it.
            if ($share === $membership->sharesNameWithOrganization()) {
                return [$membership, false];
            }

            $membership->forceFill(['name_shared_with_org_at' => $share ? now() : null])->save();

            return [$membership, true];
        });

        if ($changed) {
            Log::notice('Organization member name sharing changed', [
                'organization_id' => $membership->organization_id,
                'organization_member_id' => $membership->id,
                'user_id' => $user->id,
                'shared' => $share,
            ]);
        }

        return $membership->load(['organization', 'latestBillingConfig']);
    }
}
