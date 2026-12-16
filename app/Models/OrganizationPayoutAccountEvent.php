<?php

namespace App\Models;

use App\Models\Concerns\AppendOnly;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// SCRUM-544 (P8-4): see the organization_payout_account_events migration. Written only by
// SetOrganizationPayoutAccountAction and ReviewOrganizationPayoutAccountAction.
class OrganizationPayoutAccountEvent extends Model
{
    use AppendOnly;

    public const CREATED = 'created';

    public const CHANGED = 'changed';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    // $legalName: the organisation's legal name at that moment (pass it from the locked organisation row).
    public static function record(OrganizationPayoutAccount $account, string $action, ?User $actor, ?string $reason = null, ?string $legalName = null): self
    {
        return self::query()->create([
            'organization_id' => $account->organization_id,
            'action' => $action,
            'reason' => $reason,
            'actor_id' => $actor?->id,
            'revision' => $account->revision,
            'masked_account_number' => $account->masked_account_number,
            'bank_name' => $account->bank_name,
            'account_name' => $account->account_name,
            'legal_name' => $legalName,
        ]);
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class)->withTrashed();
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id')->withTrashed();
    }
}
