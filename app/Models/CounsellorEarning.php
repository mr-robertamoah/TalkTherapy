<?php

namespace App\Models;

use App\Enums\CounsellorEarningStatusEnum;
use App\Enums\RefundStatusEnum;
use App\Traits\Simulatable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class CounsellorEarning extends Model
{
    use HasFactory, Simulatable;

    protected $fillable = [
        'transaction_id', 'counsellor_id', 'organization_invoice_line_id', 'counsellor_payout_id',
        'gross_amount', 'fee_amount', 'net_amount', 'currency', 'share_basis', 'share_percentage',
        'status', 'platform_fee_waiver_id', 'waived_fee_amount', 'organization_share_amount',
        'revenue_share_organization_id',
    ];

    protected $casts = [
        'gross_amount' => 'integer',
        'fee_amount' => 'integer',
        'net_amount' => 'integer',
        'waived_fee_amount' => 'integer',
        'organization_share_amount' => 'integer',
    ];

    public function transaction()
    {
        return $this->belongsTo(Transaction::class);
    }

    public function counsellor()
    {
        return $this->belongsTo(Counsellor::class);
    }

    // TT-7.3b-e/SCRUM-236: set only for an earning generated from a settled retainer invoice --
    // this row's own idempotency key for that branch (see GenerateCounsellorEarningsAction's
    // generateForSettledInvoice()), null for the other two generation branches.
    public function organizationInvoiceLine()
    {
        return $this->belongsTo(OrganizationInvoiceLine::class);
    }

    // TT-7.10a/SCRUM-467: the fee-free period this earning's fee was waived under (fee_amount 0, waived_fee_amount
    // what it would have been), or null when the fee was taken.
    public function platformFeeWaiver()
    {
        return $this->belongsTo(PlatformFeeWaiver::class);
    }

    public function statusHistories()
    {
        return $this->hasMany(CounsellorEarningStatusHistory::class);
    }

    // SCRUM-542 (P8-2): the provider organisation that took a revenue share of this earning (organization_share_amount),
    // or null when none did. Deliberately not `organization_id`: on the money path that means the organisation that PAID
    // (transactions.organization_id); this one was paid. withTrashed: the share was taken before any later deletion, and
    // the counsellor still sees who took it.
    public function revenueShareOrganization()
    {
        return $this->belongsTo(Organization::class, 'revenue_share_organization_id')->withTrashed();
    }

    // SCRUM-542 (P8-2): that organisation's own claim on the share, with its own status -- at most one per earning.
    public function organizationEarning()
    {
        return $this->hasOne(OrganizationEarning::class);
    }

    // TT-7.6c/SCRUM-227: which payout batch last claimed this row -- null until a payout is
    // triggered, reassigned (not cleared) if a failed payout returns this row to `pending` and a
    // later payout re-claims it.
    public function payout()
    {
        return $this->belongsTo(CounsellorPayout::class, 'counsellor_payout_id');
    }

    public function isPending(): bool
    {
        return $this->status === CounsellorEarningStatusEnum::pending->value;
    }

    public function scopeWherePending($query)
    {
        return $query->where('status', CounsellorEarningStatusEnum::pending->value);
    }

    // Bugfix (2026-12-14, security review): an earning whose payment is being, or has been,
    // refunded is not withdrawable -- a payout must not claim it (TriggerCounsellorPayoutAction) or
    // count it as available (GetCounsellorPayoutOverviewAction). A failed refund releases it; a
    // successful one reverses it (ReconcileRefundedTransactionEarningsAction).
    public function scopeWhereNotBeingRefunded($query)
    {
        return $query->whereDoesntHave('transaction.refunds', fn ($query) => $query->whereIn('status', RefundStatusEnum::activeValues()));
    }

    public function scopeWhereBeingRefunded($query)
    {
        return $query->whereHas('transaction.refunds', fn ($query) => $query->whereIn('status', RefundStatusEnum::activeValues()));
    }
}
