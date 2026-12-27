<?php

namespace App\Models;

use App\Enums\OrganizationPayoutAccountStatusEnum;
use App\Traits\Simulatable;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// SCRUM-544 (P8-4): where a provider organisation's revenue share is paid (see its migration). Written only by
// SetOrganizationPayoutAccountAction (an owner) and ReviewOrganizationPayoutAccountAction (a platform administrator),
// and sent back for review by RecordOrganizationIdentityChangeAction when an owner changes the legal name or
// registration number (SCRUM-553).
class OrganizationPayoutAccount extends Model
{
    use HasFactory, Simulatable;

    protected $guarded = ['id'];

    // Never serialised by accident: the tax number is shown only to an owner and platform administrators
    // (OrganizationPayoutAccountResource), the recipient code is Paystack's, for transfers only, and the fingerprint
    // (SCRUM-553) is for matching the same account across organisations and counsellors, never for display.
    protected $hidden = ['tax_identification_number', 'recipient_code', 'recipient_fingerprint'];

    protected $casts = [
        'tax_identification_number' => 'encrypted',
        'revision' => 'integer',
        'reviewed_at' => 'datetime',
        'usable_from' => 'datetime',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class)->withTrashed();
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id')->withTrashed();
    }

    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_id')->withTrashed();
    }

    public function scopeWherePendingReview(Builder $query): Builder
    {
        return $query->where('status', OrganizationPayoutAccountStatusEnum::pendingReview->value);
    }

    public function isPendingReview(): bool
    {
        return $this->status === OrganizationPayoutAccountStatusEnum::pendingReview->value;
    }

    public function isApproved(): bool
    {
        return $this->status === OrganizationPayoutAccountStatusEnum::approved->value;
    }

    // THE rule for organisation payouts (P8-5): approved, and the wait after approval has passed. The other holds
    // (organisation unverified or deleted, billing suspension) are the payout's own checks.
    public function isUsableForPayouts(): bool
    {
        return $this->isApproved() && $this->usable_from && $this->usable_from->lte(now());
    }

    // Never less than this many hours (security review), whatever the config says.
    public const MINIMUM_WAIT_HOURS = 24;

    // When an account approved at $approvedAt becomes usable.
    public static function usableFromIfApprovedAt(DateTimeInterface $approvedAt): CarbonImmutable
    {
        return CarbonImmutable::instance($approvedAt)->addHours(self::waitHours());
    }

    public static function waitHours(): int
    {
        return max(self::MINIMUM_WAIT_HOURS, (int) config('payments.organization_payout_account.usable_after_hours'));
    }
}
