<?php

namespace App\DTOs;

use App\Models\OrganizationCounsellor;
use App\Models\OrganizationMember;
use App\Models\User;
use MrRobertAmoah\DTO\BaseDTO;

// SCRUM-519: an owner or admin ending a membership (organizationMember) or a counsellor's affiliation
// (organizationCounsellor) -- one of the two is set.
class EndOrganizationAffiliationDTO extends BaseDTO
{
    public ?User $user = null;

    public ?OrganizationMember $organizationMember = null;

    public ?OrganizationCounsellor $organizationCounsellor = null;

    public ?string $reason = null;
}
