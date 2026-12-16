<?php

namespace App\DTOs;

use App\Models\OrganizationPayoutAccount;
use App\Models\User;
use MrRobertAmoah\DTO\BaseDTO;

// SCRUM-544 (P8-4): a platform administrator approving or rejecting an organisation payout account
// (ReviewOrganizationPayoutAccountAction). `revision` is the one the administrator was shown.
class ReviewOrganizationPayoutAccountDTO extends BaseDTO
{
    public ?User $user = null;

    public ?OrganizationPayoutAccount $account = null;

    public bool $approve = false;

    public ?string $reason = null;

    public ?int $revision = null;
}
