<?php

namespace App\Actions\Organization;

use App\Actions\Action;
use App\DTOs\OrganizationMemberBillingConfigDTO;
use App\Models\OrganizationMemberBillingConfig;
use App\Support\Money;

class CreateOrganizationMemberBillingConfigAction extends Action
{
    // Always inserts -- never updates an existing row, mirroring
    // CreateOrganizationCounsellorCompensationAction (TT-6.4b)'s effective-dated history shape.
    //
    // SCRUM-616 (the product owner's decision A): for either mode, group therapy and the group place cap mean "group places
    // paid per use, when the member chooses it" -- a retainer itself never covers a group place automatically.
    public function execute(OrganizationMemberBillingConfigDTO $dto): OrganizationMemberBillingConfig
    {
        $groups = (bool) $dto->includeGroupTherapies;

        return OrganizationMemberBillingConfig::create([
            'organization_member_id' => $dto->organizationMember->id,
            'mode' => $dto->mode,
            'per' => $dto->per,
            'include_group_therapies' => $groups,
            // SCRUM-595: only meaningful with group therapy included; stored in minor units.
            'group_place_cap_amount' => $groups && $dto->groupPlaceCap !== null ? Money::toMinor($dto->groupPlaceCap) : null,
            'group_place_cap_currency' => $groups && $dto->groupPlaceCap !== null ? strtoupper((string) $dto->groupPlaceCapCurrency) : null,
            'effective_from' => now(),
        ]);
    }
}
