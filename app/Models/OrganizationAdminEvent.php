<?php

namespace App\Models;

use App\Enums\OrganizationAdminRoleEnum;
use App\Models\Concerns\AppendOnly;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// SCRUM-553: see the organization_admin_events migration. Written only by RecordOrganizationRosterChangeAction.
class OrganizationAdminEvent extends Model
{
    use AppendOnly;

    public const ADDED = 'added';

    public const REMOVED = 'removed';

    public const ROLE_CHANGED = 'role_changed';

    // How long after an owner or admin is removed or demoted the payout account can't be set or changed.
    public const PAYOUT_ACCOUNT_COOLDOWN_HOURS = 72;

    // The payout-account review shows roster changes since the account's last approval or the organisation's
    // verification, and never fewer than this many days back (security review L1).
    public const REVIEW_WINDOW_MIN_DAYS = 90;

    public const UPDATED_AT = null;

    // Never created_at (security review): a backdated row would shorten the cooldown. On MySQL a trigger also dates
    // every row by the database clock (2027_01_01_000003).
    protected $fillable = ['organization_id', 'action', 'user_id', 'actor_id', 'from_role', 'to_role'];

    // An owner or admin removed, or an owner demoted -- what starts the payout account cooldown.
    public function scopeWhereRemovalOrDemotion(Builder $query): Builder
    {
        return $query->where(fn (Builder $query) => $query
            ->where('action', self::REMOVED)
            ->orWhere(fn (Builder $query) => $query
                ->where('action', self::ROLE_CHANGED)
                ->where('from_role', OrganizationAdminRoleEnum::owner->value)
                ->where('to_role', '!=', OrganizationAdminRoleEnum::owner->value)));
    }

    // The same rule as scopeWhereRemovalOrDemotion(), for one loaded row.
    public function isRemovalOrDemotion(): bool
    {
        return $this->action === self::REMOVED
            || ($this->action === self::ROLE_CHANGED && $this->from_role === OrganizationAdminRoleEnum::owner->value && $this->to_role !== OrganizationAdminRoleEnum::owner->value);
    }

    // When the organisation's payout account may next be set or changed, or null when it may be now.
    public static function payoutAccountChangeBlockedUntil(int $organizationId): ?CarbonImmutable
    {
        $last = self::query()
            ->where('organization_id', $organizationId)
            ->whereRemovalOrDemotion()
            ->where('created_at', '>', now()->subHours(self::PAYOUT_ACCOUNT_COOLDOWN_HOURS))
            ->max('created_at');

        if (is_null($last)) {
            return null;
        }

        $until = CarbonImmutable::parse($last)->addHours(self::PAYOUT_ACCOUNT_COOLDOWN_HOURS);

        return $until->isFuture() ? $until : null;
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class)->withTrashed();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id')->withTrashed();
    }
}
