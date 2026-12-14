<?php

namespace App\Models;

use App\Enums\OrganizationMemberStatusEnum;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

class OrganizationMember extends Model
{
    use HasFactory;

    protected $fillable = [
        'organization_id',
        'user_id',
        'status',
        'source',
    ];

    protected function casts(): array
    {
        return [
            'ended_at' => 'datetime',
            'name_shared_with_org_at' => 'datetime',
        ];
    }

    public function organization()
    {
        return $this->belongsTo(Organization::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function isActive(): bool
    {
        return $this->status === OrganizationMemberStatusEnum::active->value;
    }

    public function isEnded(): bool
    {
        return $this->status === OrganizationMemberStatusEnum::ended->value;
    }

    // SCRUM-519: an owner or admin ending the membership (EndOrganizationMembershipAction) -- who, when and why.
    public function end(User $by, ?string $reason): void
    {
        $this->forceFill([
            'status' => OrganizationMemberStatusEnum::ended->value,
            'ended_at' => now(),
            'ended_by_id' => $by->id,
            'end_reason' => $reason,
        ])->save();
    }

    // SCRUM-519: a person whose membership ended joins again (an invitation or application accepted) -- the same row,
    // active again, with the ending cleared. Their last billing configuration still applies. SCRUM-535: their consent to
    // be named is cleared too (fail closed: a new membership starts unnamed); they can turn it back on.
    public function rejoin(string $source): void
    {
        $this->forceFill([
            'status' => OrganizationMemberStatusEnum::active->value,
            'source' => $source,
            'ended_at' => null,
            'ended_by_id' => null,
            'end_reason' => null,
            'name_shared_with_org_at' => null,
        ])->save();
    }

    // SCRUM-535: whether the member lets this organisation see their name on what it pays for (off by default).
    public function sharesNameWithOrganization(): bool
    {
        return ! is_null($this->name_shared_with_org_at);
    }

    // SCRUM-535: consent can be turned on only on an active membership of an organisation that still exists (off: always).
    public function canTurnOnNameSharing(): bool
    {
        return $this->isActive() && ! is_null($this->organization);
    }

    public function billingConfigs()
    {
        return $this->hasMany(OrganizationMemberBillingConfig::class);
    }

    // Latest by effective_from, tie-broken by id -- mirrors OrganizationCounsellor::latestCompensation().
    // An eager-loadable relation so a paginated list of members can load this without N+1 (SCRUM-159).
    public function latestBillingConfig(): HasOne
    {
        return $this->hasOne(OrganizationMemberBillingConfig::class)
            ->ofMany(['effective_from' => 'max', 'id' => 'max']);
    }

    // Unlike the old orderByDesc()->first() form, this is now a cached relation -- if you write
    // a new billing config row and then call this again on the same instance, call refresh()
    // (or unset($this->latestBillingConfig)) first, or you'll get the stale cached value.
    public function currentBillingConfig(): ?OrganizationMemberBillingConfig
    {
        return $this->latestBillingConfig;
    }
}
