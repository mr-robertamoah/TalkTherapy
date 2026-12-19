<?php

namespace App\Actions\Organization;

use App\Actions\Action;
use App\DTOs\OrganizationAdminDTO;
use App\Models\Organization;
use App\Models\OrganizationAdminEvent;

class UpdateOrganizationAdminRoleAction extends Action
{
    // SCRUM-553: a change of role is recorded (RecordOrganizationRosterChangeAction -- an owner's demotion also sends the
    // payout account back for review and tells everyone); setting the role they already have isn't. A missing previous
    // role (shouldn't happen: EnsureTargetIsOrganizationAdminAction ran first) is still recorded, from null. Called
    // inside OrganizationAdminService::updateAdminRole()'s transaction, under the organisation's lock.
    public function execute(OrganizationAdminDTO $dto): Organization
    {
        $from = $dto->organization->adminRoleOf($dto->admin);

        $dto->organization->admins()->updateExistingPivot($dto->admin->id, [
            'role' => $dto->role,
        ]);

        if ($from !== $dto->role) {
            RecordOrganizationRosterChangeAction::new()->execute($dto->organization, OrganizationAdminEvent::ROLE_CHANGED, $dto->admin, $dto->user, $from, $dto->role);
        }

        return $dto->organization->refresh();
    }
}
