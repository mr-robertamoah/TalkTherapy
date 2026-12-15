<?php

namespace App\DTOs;

use App\Models\OrganizationCounsellor;
use App\Models\Request;
use App\Models\User;
use MrRobertAmoah\DTO\BaseDTO;

class OrganizationCounsellorCompensationDTO extends BaseDTO
{
    public ?User $user = null;

    public ?OrganizationCounsellor $organizationCounsellor = null;

    // SCRUM-148 (TT-6.4c): the pending Request being countered.
    public ?Request $request = null;

    public ?string $type = null;

    public ?int $amount = null;

    public ?string $currency = null;

    public ?int $percentage = null;

    public ?string $basis = null;

    // TT-7.3b-b0/SCRUM-232: required (and only meaningful) when basis is NEGOTIATED_RATE --
    // percentage compensation's "percentage of what" other than the counsellor's own listed rate.
    public ?int $negotiatedRateAmount = null;

    // SCRUM-541 (P8-1): optional -- the share of the counsellor's personal earnings the organisation takes, in basis
    // points (0..10000). Null = no share; 0 is normalised to null by OrganizationCounsellorCompensationService.
    public ?int $revenueShareBps = null;

    // SCRUM-146 (TT-6.4c): optional override of config('organization.compensation_negotiation_default_expiry_days').
    public ?int $expiryDays = null;
}
