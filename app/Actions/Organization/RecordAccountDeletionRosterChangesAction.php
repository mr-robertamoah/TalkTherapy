<?php

namespace App\Actions\Organization;

use App\Actions\Action;
use App\Models\Organization;
use App\Models\OrganizationAdminEvent;
use App\Models\User;

// SCRUM-553 (code review; security re-check N2 for a super administrator's deletion): a person whose account is deleted stops being an owner or admin of every organisation
// they helped run (a soft-deleted user drops out of Organization::admins()), so that is recorded as a removal, with the
// same effects as an owner removing them (RecordOrganizationRosterChangeAction: payout account back to review, 72-hour
// lock, everyone told). Call inside the deletion's transaction: $roles BEFORE the user is deleted (rolesOf()), execute()
// AFTER, so the person leaving isn't told. Locks each organisation's row first, in id order.
class RecordAccountDeletionRosterChangesAction extends Action
{
    /**
     * @return array<int, string> organisation id => the role held
     */
    public static function rolesOf(User $user): array
    {
        return $user->administeredOrganizations()->orderBy('organizations.id')->get()
            ->mapWithKeys(fn (Organization $organization) => [$organization->id => $organization->pivot->role])
            ->all();
    }

    /**
     * @param  array<int, string>  $roles  from rolesOf()
     */
    // $by: who deleted it -- the person themselves (ProfileController::destroy), or a super administrator (DeleteUserAction).
    public function execute(User $user, array $roles, ?User $by = null): void
    {
        $by ??= $user;

        foreach ($roles as $organizationId => $role) {
            $organization = Organization::withTrashed()->whereKey($organizationId)->lockForUpdate()->first();

            if ($organization) {
                RecordOrganizationRosterChangeAction::new()->execute($organization, OrganizationAdminEvent::REMOVED, $user, $by, $role, null);
            }
        }
    }
}
