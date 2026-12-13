<?php

namespace App\Models;

use App\Models\Concerns\AppendOnly;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// SCRUM-513 (security review L1): see the organization_billing_suspension_events migration. Written only by
// Organization::suspendBilling() and resumeBilling().
class OrganizationBillingSuspensionEvent extends Model
{
    use AppendOnly;

    public const SUSPENDED = 'suspended';

    public const LIFTED = 'lifted';

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id')->withTrashed();
    }
}
