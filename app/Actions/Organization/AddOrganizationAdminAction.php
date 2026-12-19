<?php

namespace App\Actions\Organization;

use App\Actions\Action;
use App\DTOs\OrganizationAdminDTO;
use App\Enums\OrganizationAdminRoleEnum;
use App\Models\Organization;
use App\Models\OrganizationAdminEvent;
use Illuminate\Support\Facades\DB;

class AddOrganizationAdminAction extends Action
{
    // SCRUM-553: every roster change is recorded (RecordOrganizationRosterChangeAction), in the same transaction.
    public function execute(OrganizationAdminDTO $dto): Organization
    {
        $role = $dto->role ?? OrganizationAdminRoleEnum::admin->value;

        DB::transaction(function () use ($dto, $role) {
            $dto->organization->admins()->attach($dto->admin->id, ['role' => $role]);
            RecordOrganizationRosterChangeAction::new()->execute($dto->organization, OrganizationAdminEvent::ADDED, $dto->admin, $dto->user, null, $role);
        });

        return $dto->organization->refresh();
    }
}
