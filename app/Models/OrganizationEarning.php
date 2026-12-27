<?php

namespace App\Models;

use App\Enums\CounsellorEarningStatusEnum;
use App\Enums\OrganizationEarningStatusEnum;
use App\Enums\RefundStatusEnum;
use App\Traits\Simulatable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

// SCRUM-542 (P8-2): a provider organisation's revenue share of one counsellor earning from a personal payment. Written
// once, with that earning (GenerateCounsellorEarningsAction), and never recomputed: base_amount and share_bps are
// copied so the amount can always be explained (amount = intdiv(base_amount * share_bps, 10000), clamped).
class OrganizationEarning extends Model
{
    use HasFactory, Simulatable;

    protected $fillable = [
        'organization_id', 'counsellor_earning_id', 'transaction_id', 'counsellor_id',
        'organization_counsellor_compensation_id', 'base_amount', 'share_bps', 'amount', 'currency', 'status',
        'organization_payout_id',
    ];

    protected $casts = [
        'base_amount' => 'integer',
        'share_bps' => 'integer',
        'amount' => 'integer',
    ];

    // withTrashed: a share taken before the organisation was deleted is still its own.
    public function organization()
    {
        return $this->belongsTo(Organization::class)->withTrashed();
    }

    public function counsellorEarning()
    {
        return $this->belongsTo(CounsellorEarning::class);
    }

    public function transaction()
    {
        return $this->belongsTo(Transaction::class);
    }

    public function counsellor()
    {
        return $this->belongsTo(Counsellor::class);
    }

    // The exact terms row the share was taken under.
    public function compensation()
    {
        return $this->belongsTo(OrganizationCounsellorCompensation::class, 'organization_counsellor_compensation_id');
    }

    public function statusHistories()
    {
        return $this->hasMany(OrganizationEarningStatusHistory::class);
    }

    // SCRUM-545 (P8-5): the payout that claimed it (or last claimed it, if that payout failed).
    public function organizationPayout()
    {
        return $this->belongsTo(OrganizationPayout::class);
    }

    public function isPending(): bool
    {
        return $this->status === OrganizationEarningStatusEnum::pending->value;
    }

    // SCRUM-543 (P8-3), mirroring CounsellorEarning's: a share whose payment is being, or has been, refunded (a refund
    // PENDING/PROCESSING/SUCCESS) is not payable. Organisation payouts (SCRUM-545, TriggerOrganizationPayoutAction)
    // claim through whereNotBeingRefunded() and whereCounsellorEarningNotReversed(), and re-check both under locks.
    // A failed refund releases the share; a successful one reverses it (ReconcileRefundedTransactionEarningsAction).
    public function scopeWhereNotBeingRefunded($query)
    {
        return $query->whereDoesntHave('transaction.refunds', fn ($query) => $query->whereIn('status', RefundStatusEnum::activeValues()));
    }

    // SCRUM-545 (P8-5): a share whose counsellor earning was reversed (its payment refunded) is never payable.
    public function scopeWhereCounsellorEarningNotReversed($query)
    {
        return $query->whereHas('counsellorEarning', fn ($query) => $query->where('status', '!=', CounsellorEarningStatusEnum::reversed->value));
    }

    public function scopeWhereBeingRefunded($query)
    {
        return $query->whereHas('transaction.refunds', fn ($query) => $query->whereIn('status', RefundStatusEnum::activeValues()));
    }
}
