<?php

namespace App\Actions\Admin;

use App\Actions\Action;
use App\Enums\OrganizationCounsellorStatusEnum;
use App\Enums\SuspensionScopeEnum;
use App\Models\Counsellor;
use App\Models\User;
use App\Support\AdminInvolvement;
use App\Support\AdminListFilters;
use App\Support\OrganizationsFeature;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

// SCRUM-555: Admin > People > Counsellors -- every counsellor profile, newest first (by id), 20 a page
// (AdminListFilters). Searched by the counsellor's name or their account's names and username (SCRUM-390), and
// filtered by where their verification stands (Counsellor::verificationState(), the column the row shows), a
// suspension in force (either scope: both keep them from counselling), and an organisation affiliation in force. A
// suspension the viewer is involved in doesn't count (AdminInvolvement::suspensionIds()): someone suspended only by
// those is "not suspended" to them, so the filter can't single out who they are involved with.
class GetCounsellorsForAdminAction extends Action
{
    public const OPTIONS = [
        'verification' => ['verified' => 'verified', 'unverified' => 'not verified', 'lapsed' => 'ended', 'revoked' => 'revoked'],
        'suspended' => ['yes' => 'suspended', 'no' => 'not suspended'],
        'organisation' => ['yes' => 'with an organisation', 'no' => 'independent'],
    ];

    // SCRUM-600: the filters on this server -- the organisation one only while organisations are switched on.
    public static function options(): array
    {
        return OrganizationsFeature::enabled() ? self::OPTIONS : array_diff_key(self::OPTIONS, ['organisation' => true]);
    }

    public function execute(?User $viewer, AdminListFilters $list): LengthAwarePaginator
    {
        if (is_null($viewer) || $viewer->isNotAdmin()) {
            throw new AuthorizationException('You are not authorized to list counsellors.');
        }

        $suspension = fn ($query) => $query->active()->covering(SuspensionScopeEnum::counsellor)
            ->whereNotIn('suspensions.id', AdminInvolvement::suspensionIds($viewer));
        $affiliation = fn ($query) => $query->where('status', OrganizationCounsellorStatusEnum::active->value);

        $query = Counsellor::query()
            ->when($list->search, fn ($query, $term) => $query->whereName($term))
            ->when($list->option('verification'), fn ($query, $state) => $this->inVerificationState($query, $state))
            ->when($list->option('suspended'), fn ($query, $suspended) => $suspended === 'yes'
                ? $query->whereHas('user.suspensions', $suspension)
                : $query->whereDoesntHave('user.suspensions', $suspension))
            ->when($list->option('organisation'), fn ($query, $affiliated) => $affiliated === 'yes'
                ? $query->whereHas('organizationCounsellors', $affiliation)
                : $query->whereDoesntHave('organizationCounsellors', $affiliation))
            ->with(['user', 'avatarFile', 'profession'])
            ->orderByDesc('id');

        return $list->paginate($query);
    }

    // The same rules as Counsellor::verificationState(), in SQL.
    private function inVerificationState(Builder $query, string $state): Builder
    {
        if ($state === 'revoked') {
            return $query->whereNotNull('verification_revoked_at');
        }

        $query->whereNull('verification_revoked_at');

        return match ($state) {
            'unverified' => $query->whereNull('verified_at'),
            'lapsed' => $query->whereNotNull('verified_at')->where(fn ($query) => $query
                ->whereNull('verification_expires_at')->orWhere('verification_expires_at', '<=', now())),
            default => $query->whereNotNull('verified_at')->where('verification_expires_at', '>', now()),
        };
    }
}
