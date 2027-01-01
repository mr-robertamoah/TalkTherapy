<?php

namespace App\Services;

use App\Actions\EnsureIsAdminAction;
use App\Actions\Organization\EnsureUserIsOrganizationAdminAction;
use App\Actions\Organization\PayoutAccount\EnsureCanSetOrganizationPayoutAccountAction;
use App\Actions\Organization\PayoutAccount\GetPayoutAccountReviewWarningsAction;
use App\Actions\Organization\PayoutAccount\ReviewOrganizationPayoutAccountAction;
use App\Actions\Organization\PayoutAccount\SetOrganizationPayoutAccountAction;
use App\DTOs\OrganizationDTO;
use App\DTOs\OrganizationPayoutAccountDTO;
use App\DTOs\ReviewOrganizationPayoutAccountDTO;
use App\Http\Resources\AdminOrganizationPayoutAccountResource;
use App\Http\Resources\OrganizationPayoutAccountResource;
use App\Models\OrganizationAdminEvent;
use App\Models\OrganizationPayoutAccount;
use App\Support\AdminAuthority;
use App\Support\AdminListFilters;
use App\Support\OrganizationsFeature;
use MrRobertAmoah\DTO\BaseDTO;

// SCRUM-544 (P8-4): an organisation's payout account -- set by an owner, reviewed by a platform administrator, seen by
// the organisation's owners and admins. Everything here is behind PAYMENTS_ORGANIZATION_REVENUE_SHARE_ENABLED (the
// routes' org_revenue_share middleware, and the two read methods below).
class OrganizationPayoutAccountService extends Service
{
    public function set(OrganizationPayoutAccountDTO $dto): OrganizationPayoutAccount
    {
        return SetOrganizationPayoutAccountAction::new()->execute($dto);
    }

    // SCRUM-587 (M3): never an organisation of the administrator's own.
    public function review(ReviewOrganizationPayoutAccountDTO $dto): OrganizationPayoutAccount
    {
        AdminAuthority::refuseIfOwnOrganization($dto->user, $dto->account?->organization_id);

        return ReviewOrganizationPayoutAccountAction::new()->execute($dto);
    }

    public static function enabled(): bool
    {
        // SCRUM-600: the revenue share is a sub-flag of the organisations feature.
        return OrganizationsFeature::revenueShareEnabled();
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
        // SCRUM-553: an owner or admin removed or demoted in the last 72 hours -- no change until then (shown to owners).
        $blockedUntil = $isOwner && $canTakeRevenueShare ? OrganizationAdminEvent::payoutAccountChangeBlockedUntil($organization->id) : null;

        return [
            'account' => $account ? (new OrganizationPayoutAccountResource($account))->withTaxIdentificationNumber($isOwner)->resolve() : null,
            'isOwner' => $isOwner,
            'canEdit' => $isOwner && $canTakeRevenueShare && is_null($blockedUntil),
            'changeBlockedUntil' => $blockedUntil?->toJSON(),
            // The same "21 Dec 2026, 09:04 UTC" as the refusal message.
            'changeBlockedUntilLabel' => $blockedUntil ? EnsureCanSetOrganizationPayoutAccountAction::utcLabel($blockedUntil) : null,
            'canTakeRevenueShare' => $canTakeRevenueShare,
            'waitHours' => OrganizationPayoutAccount::waitHours(),
        ];
    }

    // SCRUM-554: how many accounts wait for review (the Payouts page's tab badge) -- one count; null while the flag is off.
    public function countPendingForAdmin(BaseDTO $dto): ?int
    {
        EnsureIsAdminAction::new()->execute($dto, 'You must be an administrator to review organisation payout accounts.');

        return self::enabled() ? OrganizationPayoutAccount::query()->wherePendingReview()->count() : null;
    }

    // The admin payouts page's review list: the accounts waiting for review, oldest first, 20 a page (SCRUM-554; the
    // `accounts` list), as { data, links, meta, filters, options }; null when the flag is off. Each row says whether this
    // administrator may decide it.
    public function getPendingForAdmin(BaseDTO $dto, AdminListFilters $list): ?array
    {
        EnsureIsAdminAction::new()->execute($dto, 'You must be an administrator to review organisation payout accounts.');

        if (! self::enabled()) {
            return null;
        }

        $accounts = $list->paginate(OrganizationPayoutAccount::query()
            ->wherePendingReview()
            ->with(['organization.admins', 'organization.acceptedVerificationRequest', 'createdBy'])
            ->oldest('updated_at')
            ->oldest('id'));

        // SCRUM-553: recent roster changes and accounts shared with other organisations or counsellors, for the page.
        $warnings = GetPayoutAccountReviewWarningsAction::new()->execute($accounts->getCollection());

        return $list->toProp($accounts->through(fn (OrganizationPayoutAccount $account) => (new AdminOrganizationPayoutAccountResource($account))
            ->forViewer($dto->user)
            ->withWarnings($warnings[$account->id] ?? null)
            ->resolve()));
    }
}
