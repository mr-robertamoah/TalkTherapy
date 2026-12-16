<?php

namespace App\Services;

use App\Actions\EnsureIsAdminAction;
use App\Actions\Organization\EnsureUserIsOrganizationAdminAction;
use App\Actions\Organization\PayoutAccount\ReviewOrganizationPayoutAccountAction;
use App\Actions\Organization\PayoutAccount\SetOrganizationPayoutAccountAction;
use App\DTOs\OrganizationDTO;
use App\DTOs\OrganizationPayoutAccountDTO;
use App\DTOs\ReviewOrganizationPayoutAccountDTO;
use App\Http\Resources\AdminOrganizationPayoutAccountResource;
use App\Http\Resources\OrganizationPayoutAccountResource;
use App\Models\OrganizationPayoutAccount;
use MrRobertAmoah\DTO\BaseDTO;

// SCRUM-544 (P8-4): an organisation's payout account -- set by an owner, reviewed by a platform administrator, seen by
// the organisation's owners and admins. Everything here is behind PAYMENTS_ORGANIZATION_REVENUE_SHARE_ENABLED (the
// routes' org_revenue_share middleware, and the two read methods below).
class OrganizationPayoutAccountService extends Service
{
    // How many accounts waiting for review the admin payouts page lists (oldest first).
    public const ADMIN_PENDING_LIMIT = 50;

    public function set(OrganizationPayoutAccountDTO $dto): OrganizationPayoutAccount
    {
        return SetOrganizationPayoutAccountAction::new()->execute($dto);
    }

    public function review(ReviewOrganizationPayoutAccountDTO $dto): OrganizationPayoutAccount
    {
        return ReviewOrganizationPayoutAccountAction::new()->execute($dto);
    }

    public static function enabled(): bool
    {
        return (bool) config('payments.organization_revenue_share.enabled');
    }

    // The organisation dashboard's "Payout account" section, for any owner or admin of a provider organisation; null
    // when there is no section (the flag is off, or it isn't a provider). Only an owner gets the tax number, and only
    // an owner of a verified provider may edit.
    public function getDashboardSection(OrganizationDTO $dto): ?array
    {
        EnsureUserIsOrganizationAdminAction::new()->execute($dto);

        $organization = $dto->organization;

        if (! self::enabled() || ! $organization->is_provider) {
            return null;
        }

        $isOwner = $organization->isOwnedBy($dto->user);
        $canTakeRevenueShare = $organization->canTakeRevenueShare();
        $account = $organization->payoutAccount()->first();

        return [
            'account' => $account ? (new OrganizationPayoutAccountResource($account))->withTaxIdentificationNumber($isOwner)->resolve() : null,
            'isOwner' => $isOwner,
            'canEdit' => $isOwner && $canTakeRevenueShare,
            'canTakeRevenueShare' => $canTakeRevenueShare,
            'waitHours' => OrganizationPayoutAccount::waitHours(),
        ];
    }

    // The admin payouts page's review list: the oldest ADMIN_PENDING_LIMIT accounts waiting for review, and how many
    // wait in all ({ accounts, total }); null when the flag is off. Each row says whether this administrator may decide it.
    public function getPendingForAdmin(BaseDTO $dto): ?array
    {
        EnsureIsAdminAction::new()->execute($dto, 'You must be an administrator to review organisation payout accounts.');

        if (! self::enabled()) {
            return null;
        }

        $accounts = OrganizationPayoutAccount::query()
            ->wherePendingReview()
            ->with(['organization.admins', 'organization.acceptedVerificationRequest', 'createdBy'])
            ->oldest('updated_at')
            ->oldest('id')
            ->limit(self::ADMIN_PENDING_LIMIT)
            ->get();

        return [
            'accounts' => $accounts->map(fn (OrganizationPayoutAccount $account) => (new AdminOrganizationPayoutAccountResource($account))->forViewer($dto->user)->resolve())->all(),
            'total' => $accounts->count() < self::ADMIN_PENDING_LIMIT ? $accounts->count() : OrganizationPayoutAccount::query()->wherePendingReview()->count(),
            'limit' => self::ADMIN_PENDING_LIMIT,
        ];
    }
}
