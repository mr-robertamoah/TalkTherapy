<?php

namespace App\Enums;

use App\Traits\EnumTrait;

// SCRUM-542 (P8-2): what wrote an organisation earning's status-history row. Only `generation` is written today;
// `refundReconciliation` comes with P8-3, `payout` with P8-5 and `admin` with any manual correction.
enum OrganizationEarningStatusSourceEnum: string
{
    use EnumTrait;

    case generation = 'GENERATION';
    case payout = 'PAYOUT';
    case refundReconciliation = 'REFUND_RECONCILIATION';
    case admin = 'ADMIN';
}
