<?php

namespace App\Models;

use App\Models\Concerns\AppendOnly;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// SCRUM-544 (P8-4): see the organization_payout_account_events migration. Written only by
// SetOrganizationPayoutAccountAction, ReviewOrganizationPayoutAccountAction and (SCRUM-553)
// RecordOrganizationIdentityChangeAction.
class OrganizationPayoutAccountEvent extends Model
{
    use AppendOnly;

    public const CREATED = 'created';

    public const CHANGED = 'changed';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    // SCRUM-553: an owner changed the organisation's legal name or registration number (the old and new values are in
    // `reason`, the new legal name in `legal_name`). Recorded on a verified organisation, or whenever it sent the
    // payout account back for review -- with the account's snapshot when there is one, without when there isn't.
    public const IDENTITY_CHANGED = 'identity_changed';

    // SCRUM-553 (security review M1): an owner or admin was removed, or an owner demoted (who, in `reason`). Sends an
    // approved or pending account back for review, like an identity change.
    public const ROSTER_CHANGED = 'roster_changed';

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

    // SCRUM-553: an organisation-level event (identity or roster change), with or without a payout account to snapshot.
    public static function recordOrganizationEvent(Organization $organization, ?OrganizationPayoutAccount $account, string $action, ?User $actor, string $reason): self
    {
        if ($account) {
            return self::record($account, $action, $actor, $reason, $organization->legal_name);
        }

        return self::query()->create([
            'organization_id' => $organization->id,
            'action' => $action,
            'reason' => $reason,
            'actor_id' => $actor?->id,
            'legal_name' => $organization->legal_name,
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
