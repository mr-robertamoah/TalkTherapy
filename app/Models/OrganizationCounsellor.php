<?php

namespace App\Models;

use App\Enums\OrganizationCounsellorStatusEnum;
use App\Enums\RequestStatusEnum;
use App\Enums\RequestTypeEnum;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphOne;

class OrganizationCounsellor extends Model
{
    use HasFactory;

    protected $fillable = [
        'organization_id',
        'counsellor_id',
        'status',
        'source',
    ];

    protected function casts(): array
    {
        return [
            'ended_at' => 'datetime',
        ];
    }

    public function organization()
    {
        return $this->belongsTo(Organization::class);
    }

    public function counsellor()
    {
        return $this->belongsTo(Counsellor::class);
    }

    public function compensations()
    {
        return $this->hasMany(OrganizationCounsellorCompensation::class);
    }

    // Latest by effective_from, tie-broken by id -- the most recently agreed terms supersede
    // any earlier row without ever mutating it (SCRUM-122). An eager-loadable relation (not just
    // a query on compensations()) so a paginated list of affiliations can load this without N+1
    // (SCRUM-159).
    public function latestCompensation(): HasOne
    {
        return $this->hasOne(OrganizationCounsellorCompensation::class)
            ->ofMany(['effective_from' => 'max', 'id' => 'max']);
    }

    // Unlike the old orderByDesc()->first() form, this is now a cached relation -- if you write
    // a new compensation row and then call this again on the same instance, call refresh() (or
    // unset($this->latestCompensation)) first, or you'll get the stale cached value.
    public function currentCompensation(): ?OrganizationCounsellorCompensation
    {
        return $this->latestCompensation;
    }

    // SCRUM-519: the compensation-change negotiation still waiting on someone, if any -- at most one at a time
    // (OrganizationCounsellorCompensationService locks the affiliation around creating one). Eager-loadable, for the
    // organisation's counsellor list ("terms proposed, awaiting the counsellor").
    public function pendingCompensationRequest(): MorphOne
    {
        return $this->morphOne(Request::class, 'for')
            ->where('type', RequestTypeEnum::organizationCounsellorCompensationChange->value)
            ->where('status', RequestStatusEnum::pending->value);
    }

    public function hasCompensation(): bool
    {
        return $this->compensations()->exists();
    }

    public function isActive(): bool
    {
        return $this->status === OrganizationCounsellorStatusEnum::active->value;
    }

    public function isPending(): bool
    {
        return $this->status === OrganizationCounsellorStatusEnum::pending->value;
    }

    public function isEnded(): bool
    {
        return $this->status === OrganizationCounsellorStatusEnum::ended->value;
    }

    // SCRUM-519: an owner or admin ending the affiliation (EndOrganizationCounsellorAffiliationAction).
    public function end(User $by, ?string $reason): void
    {
        $this->forceFill([
            'status' => OrganizationCounsellorStatusEnum::ended->value,
            'ended_at' => now(),
            'ended_by_id' => $by->id,
            'end_reason' => $reason,
        ])->save();
    }

    // SCRUM-519: a counsellor whose affiliation ended is affiliated again (an invitation or application accepted) --
    // the same row, back to pending: new compensation terms must be agreed before it is active again.
    public function reaffiliate(string $source): void
    {
        $this->forceFill([
            'status' => OrganizationCounsellorStatusEnum::pending->value,
            'source' => $source,
            'ended_at' => null,
            'ended_by_id' => null,
            'end_reason' => null,
        ])->save();
    }

    public function activate(): void
    {
        $this->status = OrganizationCounsellorStatusEnum::active->value;
        $this->save();
    }
}
