<?php

namespace App\Services;

use App\Actions\EnsureIsAdminAction;
use App\Actions\Organization\EnsureUserIsOrganizationAdminAction;
use App\Actions\Organization\Payout\GetOrganizationPayableBalancesAction;
use App\Actions\Organization\Payout\GetOrganizationPayoutHoldAction;
use App\Actions\Organization\Payout\TriggerOrganizationPayoutAction;
use App\DTOs\OrganizationDTO;
use App\Http\Resources\AdminOrganizationPayoutResource;
use App\Http\Resources\OrganizationPayoutResource;
use App\Models\Organization;
use App\Models\OrganizationPayout;
use App\Models\OrganizationPayoutAccount;
use MrRobertAmoah\DTO\BaseDTO;

// SCRUM-545 (P8-5): payouts of a provider organisation's revenue share -- started by an owner, or a platform
// administrator on its behalf; seen by its owners and admins. Kept apart from PayoutService (counsellors) so the two
// sets of authorisation rules stay apart (proposal 4.6). Behind PAYMENTS_ORGANIZATION_REVENUE_SHARE_ENABLED (the routes'
// org_revenue_share middleware, and the two read methods below return null while it is off).
class OrganizationPayoutService extends Service
{
    // How many recent payouts the dashboard lists.
    public const DASHBOARD_LIMIT = 10;

    // The admin payouts page: organisations with something to pay out, and recent organisation payouts.
    public const ADMIN_ORGANIZATIONS_LIMIT = 50;

    public const ADMIN_PAYOUTS_LIMIT = 20;

    public function trigger(OrganizationDTO $dto): OrganizationPayout
    {
        return TriggerOrganizationPayoutAction::new()->execute($dto);
    }

    // The organisation dashboard's "Payouts" section, for any owner or admin of a provider organisation; null when
    // there is no section (the flag is off, or it isn't a provider). Only an owner may withdraw.
    public function getDashboardSection(OrganizationDTO $dto): ?array
    {
        EnsureUserIsOrganizationAdminAction::new()->execute($dto);

        $organization = $dto->organization;

        if (! OrganizationPayoutAccountService::enabled() || ! $organization->is_provider) {
            return null;
        }

        $account = $organization->payoutAccount()->first();
        $balances = GetOrganizationPayableBalancesAction::new()->execute([$organization->id])->get($organization->id, []);
        $summary = $this->summary($organization, $account, $balances);
        $isOwner = $organization->isOwnedBy($dto->user);

        return [
            ...$summary,
            'isOwner' => $isOwner,
            'canWithdraw' => $isOwner && $summary['canStart'],
            'payouts' => OrganizationPayoutResource::collection(
                $organization->organizationPayouts()->latest()->latest('id')->limit(self::DASHBOARD_LIMIT)->get()
            )->resolve(),
        ];
    }

    // The admin payouts page's organisation section: every organisation with PENDING shares (the first
    // ADMIN_ORGANIZATIONS_LIMIT by id) -- not filtered on is_provider, so one that has stopped being a provider (or was
    // deleted or unverified) is still listed, with its NOT_ELIGIBLE hold -- each with what can be paid and why it's
    // held, and the latest organisation payouts. Null while the flag is off.
    public function getAdminSection(BaseDTO $dto): ?array
    {
        EnsureIsAdminAction::new()->execute($dto, 'You must be an administrator to view organisation payouts.');

        if (! OrganizationPayoutAccountService::enabled()) {
            return null;
        }

        $balances = GetOrganizationPayableBalancesAction::new()->execute();
        $organizations = Organization::withTrashed()
            ->whereIn('id', $balances->keys()->take(self::ADMIN_ORGANIZATIONS_LIMIT)->all())
            ->with('payoutAccount')
            ->orderBy('id')
            ->get();

        return [
            'organizations' => $organizations->map(fn (Organization $organization) => [
                'id' => $organization->id,
                'name' => $organization->name,
                'isDeleted' => $organization->trashed(),
                ...$this->summary($organization, $organization->payoutAccount, $balances->get($organization->id, [])),
            ])->values()->all(),
            'organizationsTotal' => $balances->count(),
            'organizationsLimit' => self::ADMIN_ORGANIZATIONS_LIMIT,
            'payouts' => AdminOrganizationPayoutResource::collection(
                OrganizationPayout::query()->with(['organization', 'initiatedBy'])->latest()->latest('id')->limit(self::ADMIN_PAYOUTS_LIMIT)->get()
            )->resolve(),
        ];
    }

    /** @var array<string, int> the minimum per currency, read once per service instance (one page build). */
    private array $minimums = [];

    private function minimum(string $currency): int
    {
        return $this->minimums[$currency] ??= SettingsService::new()->getMinimumPayoutAmount($currency);
    }

    // What can be paid out now: the balance in the account's currency (other currencies can't be paid to it), the
    // minimum for that currency, and the hold, if any.
    private function summary(Organization $organization, ?OrganizationPayoutAccount $account, array $balances): array
    {
        $currency = $account?->currency;
        $available = $currency ? ($balances[$currency] ?? 0) : 0;
        $minimum = $currency ? $this->minimum($currency) : null;
        $hold = GetOrganizationPayoutHoldAction::new()->execute($organization, $account);

        return [
            'currency' => $currency,
            'available' => $available,
            'otherBalances' => collect($balances)
                ->reject(fn (int $amount, string $balanceCurrency) => $balanceCurrency === $currency)
                ->map(fn (int $amount, string $balanceCurrency) => ['currency' => $balanceCurrency, 'amount' => $amount])
                ->values()->all(),
            'minimum' => $minimum,
            'hold' => $hold,
            'holdMessage' => $hold ? GetOrganizationPayoutHoldAction::message($hold) : null,
            'canStart' => ! $hold && $available > 0 && $available >= $minimum,
        ];
    }
}
