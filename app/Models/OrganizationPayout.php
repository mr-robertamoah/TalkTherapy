<?php

namespace App\Models;

use App\Enums\CounsellorPayoutStatusEnum;
use App\Traits\Simulatable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

// SCRUM-545 (P8-5): one payout of a provider organisation's revenue shares (see its migration). Created only by
// TriggerOrganizationPayoutAction, sent by ProcessOrganizationPayoutJob, settled only by
// RecordOrganizationPayoutStatusAction. Statuses are CounsellorPayoutStatusEnum's.
class OrganizationPayout extends Model
{
    use HasFactory, Simulatable;

    // Every payout reference starts with this -- how ProcessPaystackWebhookJob routes a transfer event here.
    public const REFERENCE_PREFIX = 'org_payout_';

    protected $fillable = [
        'organization_id', 'initiated_by_id', 'reference', 'transfer_code', 'amount', 'currency', 'status',
        'payout_account_revision', 'recipient_code', 'failure_reason',
    ];

    // Paystack's recipient code is for transfers only (like OrganizationPayoutAccount's).
    protected $hidden = ['recipient_code'];

    // send_attempted_at is set only by SendPaystackTransferAction (forceFill), never mass-assigned.
    protected $casts = [
        'amount' => 'integer',
        'payout_account_revision' => 'integer',
        'send_attempted_at' => 'datetime',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class)->withTrashed();
    }

    public function initiatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'initiated_by_id')->withTrashed();
    }

    public function earnings(): HasMany
    {
        return $this->hasMany(OrganizationEarning::class);
    }

    public function statusHistories(): HasMany
    {
        return $this->hasMany(OrganizationPayoutStatusHistory::class);
    }

    public function scopeWhereReference($query, string $reference)
    {
        return $query->where('reference', $reference);
    }

    public static function isOrganizationReference(?string $reference): bool
    {
        return is_string($reference) && str_starts_with($reference, self::REFERENCE_PREFIX);
    }

    public function isPending(): bool
    {
        return $this->status === CounsellorPayoutStatusEnum::pending->value;
    }
}
