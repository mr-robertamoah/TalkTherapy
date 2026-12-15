<?php

namespace App\Enums;

use App\Traits\EnumTrait;

enum CounsellorEarningStatusEnum: string
{
    use EnumTrait;

    // Available for payout.
    case pending = 'PENDING';
    // Claimed by an in-flight CounsellorPayout (TT-7.6c) -- this, not a boolean, is what a
    // concurrent payout trigger's lockForUpdate()->where('status', pending) claim relies on.
    case processing = 'PROCESSING';
    case paidOut = 'PAID_OUT';
    // Recorded in the audit trail (CounsellorEarningStatusHistory) when a Paystack transfer
    // fails/reverses, but the row's own `status` immediately moves back to `pending` afterward
    // (TT-7.6c) -- money never silently disappears from a counsellor's available balance.
    case failed = 'FAILED';
    // TT-7.3b-g/SCRUM-239: terminal -- a successful refund's reconciliation
    // (ReconcileRefundedTransactionEarningsAction; every refund since the 2026-12-14 bugfix, not
    // just org-financed ones) moves a still-`pending` earning here, excluding it from future payout
    // eligibility. Never applied to a `processing` or already-`paidOut` earning by the refund itself
    // -- those are flagged for manual reconciliation instead. A `processing` one whose payout later
    // FAILS is reversed then by RecordCounsellorPayoutStatusAction, rather than returned to `pending`.
    // Nothing ever moves an earning out of this status.
    case reversed = 'REVERSED';
}
