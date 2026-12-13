<?php

namespace App\Actions\Admin;

use App\Actions\Action;
use App\Enums\RequestTypeEnum;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

// SCRUM-526: Admin > People > Organisations -- every organisation, searchable by its name, legal name or registration
// number (AdminSearch's term; the organisation's own details, not a person's), filtered by where its verification
// stands. Organisations waiting to be verified come first, then the newest.
class GetOrganizationsForAdminAction extends Action
{
    public const PER_PAGE = 15;

    public const ALL = 'all';

    public const PENDING = 'pending';

    public const VERIFIED = 'verified';

    public const UNVERIFIED = 'unverified';

    public const STATUSES = [self::ALL, self::PENDING, self::VERIFIED, self::UNVERIFIED];

    public function execute(?User $viewer, ?string $search, string $status = self::ALL): LengthAwarePaginator
    {
        EnsureCanReviewOrganizationsAction::new()->execute($viewer);

        return Organization::query()
            ->withExists(['sentRequests as pending_verification' => fn (Builder $query) => self::pendingVerification($query)])
            ->with(['latestFailedInvoice'])
            ->when($search, fn (Builder $query, string $term) => $query->whereContains(['name', 'legal_name', 'registration_number'], $term))
            ->when($status === self::PENDING, fn (Builder $query) => $query->whereHas('sentRequests', fn (Builder $query) => self::pendingVerification($query)))
            ->when($status === self::VERIFIED, fn (Builder $query) => $query->whereNotNull('verified_at'))
            ->when($status === self::UNVERIFIED, fn (Builder $query) => $query->whereNull('verified_at'))
            ->orderByDesc('pending_verification')
            ->latest('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();
    }

    // An organisation's verification request still waiting on an administrator.
    public static function pendingVerification(Builder $query): Builder
    {
        return $query->where('type', RequestTypeEnum::organization->value)->wherePending();
    }
}
