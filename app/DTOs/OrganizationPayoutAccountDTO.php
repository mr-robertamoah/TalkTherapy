<?php

namespace App\DTOs;

use App\Enums\PayoutDestinationTypeEnum;
use App\Models\Organization;
use App\Models\User;
use MrRobertAmoah\DTO\BaseDTO;

// SCRUM-544 (P8-4): an owner setting their organisation's payout account (SetOrganizationPayoutAccountAction), and
// reading the dashboard section (organization + user only).
class OrganizationPayoutAccountDTO extends BaseDTO
{
    public ?User $user = null;

    public ?Organization $organization = null;

    public ?PayoutDestinationTypeEnum $type = null;

    // Sent to Paystack only, never stored or logged.
    public ?string $accountNumber = null;

    // Paystack's bank/mobile-money provider code.
    public ?string $bankCode = null;

    public ?string $currency = null;

    // Optional; stored encrypted.
    public ?string $taxIdentificationNumber = null;
}
