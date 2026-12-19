<?php

namespace App\Actions\Organization;

use App\Actions\Action;
use App\DTOs\OrganizationAdminDTO;
use App\Models\Organization;
use App\Models\OrganizationAdminEvent;

class RemoveOrganizationAdminAction extends Action
{
    // SCRUM-553: recorded with the role they held, which also sends the payout account back for review and tells
    // everyone (RecordOrganizationRosterChangeAction). Called inside OrganizationAdminService::removeAdmin()'s
    // transaction, under the organisation's lock.
    public function execute(OrganizationAdminDTO $dto): Organization
    {
        $role = $dto->organization->adminRoleOf($dto->admin);

        if ($dto->organization->admins()->detach($dto->admin->id) > 0) {
            RecordOrganizationRosterChangeAction::new()->execute($dto->organization, OrganizationAdminEvent::REMOVED, $dto->admin, $dto->user, $role, null);
        }

        return $dto->organization->refresh();
    }
}
