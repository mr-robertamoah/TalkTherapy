<?php

namespace App\Enums;

use App\Traits\EnumTrait;

// SCRUM-544 (P8-4): an organisation payout account's review state. Every new account and every change starts at
// PENDING_REVIEW; a platform administrator moves it to APPROVED or REJECTED (ReviewOrganizationPayoutAccountAction).
enum OrganizationPayoutAccountStatusEnum: string
{
    use EnumTrait;

    case pendingReview = 'PENDING_REVIEW';
    case approved = 'APPROVED';
    case rejected = 'REJECTED';
}
