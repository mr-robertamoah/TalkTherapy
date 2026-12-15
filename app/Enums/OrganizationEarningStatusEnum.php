<?php

namespace App\Enums;

use App\Traits\EnumTrait;

// SCRUM-542 (P8-2): an organisation's revenue share of one counsellor earning (OrganizationEarning) -- the same
// lifecycle as CounsellorEarningStatusEnum, minus FAILED (a failed organisation payout will put its earnings straight
// back to PENDING; P8-5 records that in the history, not as a row status).
enum OrganizationEarningStatusEnum: string
{
    use EnumTrait;

    // Owed to the organisation, not yet claimed by a payout. Every share starts here.
    case pending = 'PENDING';
    // Claimed by an organisation payout in flight (P8-5).
    case processing = 'PROCESSING';
    case paidOut = 'PAID_OUT';
    // Terminal: the payment it came from was refunded before the share was paid out (P8-3). Nothing moves a share out
    // of this status.
    case reversed = 'REVERSED';
}
