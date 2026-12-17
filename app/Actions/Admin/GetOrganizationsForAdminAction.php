<?php

namespace App\Actions\Admin;

use App\Actions\Action;
use App\Enums\RequestTypeEnum;
use App\Models\Organization;
use App\Models\User;
use App\Support\AdminListFilters;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

// SCRUM-526: Admin > People > Organisations -- every organisation, searchable by its name, legal name or registration
// number (AdminSearch's term; the organisation's own details, not a person's), filtered by where its verification
// stands. Organisations waiting to be verified come first, then the newest. SCRUM-555: 20 a page (AdminListFilters);
// `status` is one of STATUSES (none: all of them).
class GetOrganizationsForAdminAction extends Action
{
    public const PENDING = 'pending';

    public const VERIFIED = 'verified';

    public const UNVERIFIED = 'unverified';

    public const STATUSES = [self::PENDING => 'waiting for verification', self::VERIFIED => 'verified', self::UNVERIFIED => 'not verified'];

    public function execute(?User $viewer, AdminListFilters $list): LengthAwarePaginator
    {
        EnsureCanReviewOrganizationsAction::new()->execute($viewer);

        $search = $list->search;
        $status = $list->status;

        return $list->paginate(Organization::query()
            ->withExists(['sentRequests as pending_verification' => fn (Builder $query) => self::pendingVerification($query)])
            ->with(['latestFailedInvoice'])
            ->when($search, fn (Builder $query, string $term) => $query->whereContains(['name', 'legal_name', 'registration_number'], $term))
            ->when($status === self::PENDING, fn (Builder $query) => $query->whereHas('sentRequests', fn (Builder $query) => self::pendingVerification($query)))
            ->when($status === self::VERIFIED, fn (Builder $query) => $query->whereNotNull('verified_at'))
            ->when($status === self::UNVERIFIED, fn (Builder $query) => $query->whereNull('verified_at'))
            ->orderByDesc('pending_verification')
            ->latest('id'));
    }

    // An organisation's verification request still waiting on an administrator.
    public static function pendingVerification(Builder $query): Builder
    {
        return $query->where('type', RequestTypeEnum::organization->value)->wherePending();
    }
}
