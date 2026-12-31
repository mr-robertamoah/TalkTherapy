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
use App\Support\AdminAuthority;
use App\Support\AdminListFilters;
use App\Support\SimulatedPayments;
use MrRobertAmoah\DTO\BaseDTO;

// SCRUM-545 (P8-5): payouts of a provider organisation's revenue share -- started by an owner, or a platform
// administrator on its behalf; seen by its owners and admins. Kept apart from PayoutService (counsellors) so the two
// sets of authorisation rules stay apart (proposal 4.6). Behind PAYMENTS_ORGANIZATION_REVENUE_SHARE_ENABLED (the routes'
// org_revenue_share middleware, and the two read methods below return null while it is off).
class OrganizationPayoutService extends Service
{
    // How many recent payouts the dashboard lists.
    public const DASHBOARD_LIMIT = 10;

    // SCRUM-569 (SCRUM-561 M7): why an admin list's Pay out is off when the list is not the kind the switch pays.
    public const ADMIN_REAL_WHILE_SIMULATED = 'Paid out once payments are real again. While payments are simulated, Pay out runs a simulated payout of the simulated balance (on the Simulated tab).';

    public const ADMIN_SIMULATED_NOT_PAYABLE = 'Never paid out: payments are no longer simulated on this server, so no payout takes a simulated balance.';

    public function trigger(OrganizationDTO $dto): OrganizationPayout
    {
        return TriggerOrganizationPayoutAction::new()->execute($dto);
    }

    // SCRUM-587 (M3): a platform administrator paying an organisation out from the admin area -- never one of their own
    // (an owner withdrawing from their own organisation's dashboard goes through trigger() as its owner).
    public function triggerAsAdministrator(OrganizationDTO $dto): OrganizationPayout
    {
        AdminAuthority::refuseIfOwnOrganization($dto->user, $dto->organization);

        return $this->trigger($dto);
    }

    // The organisation dashboard's "Payouts" section, for any owner or admin of a provider organisation; null when
    // there is no section (the flag is off, or it isn't a provider). Only an owner may withdraw.
    // SCRUM-567 (SCRUM-561 M5): the balance is the one Withdraw would pay out -- simulated while payments are simulated,
    // real otherwise, never the two added together (`simulated` says which; the revenue page shows both, apart). A
    // payout account of the other kind can't be paid (TriggerOrganizationPayoutAction): `accountMessage` says why and
    // Withdraw is off.
    public function getDashboardSection(OrganizationDTO $dto): ?array
    {
        EnsureUserIsOrganizationAdminAction::new()->execute($dto);

        $organization = $dto->organization;

        if (! OrganizationPayoutAccountService::enabled() || ! $organization->is_provider) {
            return null;
        }

        $account = $organization->payoutAccount()->first();
        $simulated = SimulatedPayments::isOn();
        $balances = GetOrganizationPayableBalancesAction::new()->execute([$organization->id], $simulated)->get($organization->id, []);
        $summary = $this->summary($organization, $account, $balances);
        $isOwner = $organization->isOwnedBy($dto->user);
        $accountMessage = match (true) {
            ! TriggerOrganizationPayoutAction::accountKindMismatch($account, $simulated) => null,
            $simulated => __('organizations.payouts.account_real_while_simulated'),
            default => __('organizations.payouts.account_simulated'),
        };

        return [
            ...$summary,
            'simulated' => $simulated,
            'accountMessage' => $accountMessage,
            'isOwner' => $isOwner,
            'canWithdraw' => $isOwner && $summary['canStart'] && is_null($accountMessage),
            'payouts' => OrganizationPayoutResource::collection(
                $organization->organizationPayouts()->latest()->latest('id')->limit(self::DASHBOARD_LIMIT)->get()
            )->resolve(),
        ];
    }

    // The admin payouts page's "Organisations to pay out" (SCRUM-554: 20 a page, filtered by name; null while the flag
    // is off): every organisation with PENDING shares, by id -- not filtered on is_provider, so one that has stopped being
    // a provider (or was deleted or unverified) is still listed, with its NOT_ELIGIBLE hold -- each with what can be paid
    // and why it's held. Paged in SQL; only the page's balances are read.
    //
    // SCRUM-569 (SCRUM-561 M7): real balances by default; $simulated true lists the simulated ones instead (the page's
    // Simulated tab). Pay out runs TriggerOrganizationPayoutAction, which pays the simulated balance while payments are
    // simulated and the real one otherwise -- so a row can be paid out only from the list matching the switch, and
    // `payOutMessage` says why not otherwise (or why its payout account is the wrong kind). The figure shown is always
    // the one the button would pay.
    public function getPayableOrganizationsForAdmin(BaseDTO $dto, AdminListFilters $list, bool $simulated = false): ?array
    {
        if (! $this->adminSectionShown($dto)) {
            return null;
        }

        $organizations = $list->paginate(
            Organization::withTrashed()
                ->whereIn('id', GetOrganizationPayableBalancesAction::payable($simulated)->select('organization_id'))
                ->when($list->name, fn ($query, $name) => $query->whereContains('name', $name))
                ->with('payoutAccount')
                ->orderBy('id')
        );
        $balances = GetOrganizationPayableBalancesAction::new()->execute($organizations->getCollection()->modelKeys(), $simulated);
        $simulatedNow = SimulatedPayments::isOn();

        return $list->toProp($organizations->through(function (Organization $organization) use ($balances, $simulated, $simulatedNow) {
            $summary = $this->summary($organization, $organization->payoutAccount, $balances->get($organization->id, []));
            $payOutMessage = match (true) {
                $simulated && ! $simulatedNow => self::ADMIN_SIMULATED_NOT_PAYABLE,
                ! $simulated && $simulatedNow => self::ADMIN_REAL_WHILE_SIMULATED,
                TriggerOrganizationPayoutAction::accountKindMismatch($organization->payoutAccount, $simulated) => $simulated
                    ? __('organizations.payouts.account_real_while_simulated')
                    : __('organizations.payouts.account_simulated'),
                default => null,
            };

            return [
                'id' => $organization->id,
                'name' => $organization->name,
                'isDeleted' => $organization->trashed(),
                ...$summary,
                'simulated' => $simulated,
                'payOutMessage' => $payOutMessage,
                'canStart' => $summary['canStart'] && is_null($payOutMessage),
            ];
        }));
    }

    // The admin payouts page's organisation payout history (SCRUM-554: 20 a page, newest first, filtered by status,
    // organisation name and the day it was made; null while the flag is off).
    // SCRUM-569 (SCRUM-561 M7): real payouts by default; $simulated true lists the simulated ones (the Simulated tab).
    public function getOrganizationPayoutsForAdmin(BaseDTO $dto, AdminListFilters $list, bool $simulated = false): ?array
    {
        if (! $this->adminSectionShown($dto)) {
            return null;
        }

        $payouts = OrganizationPayout::query()
            ->whereSimulation($simulated)
            ->when($list->name, fn ($query, $name) => $query->whereHas('organization', fn ($query) => $query->whereContains('name', $name)))
            ->when($list->status, fn ($query, $status) => $query->where('status', $status))
            ->with(['organization', 'initiatedBy'])
            ->latest()
            ->latest('id');

        return $list->toProp(AdminOrganizationPayoutResource::collection($list->paginate($list->whereDateBetween($payouts, 'created_at'))));
    }

    private function adminSectionShown(BaseDTO $dto): bool
    {
        EnsureIsAdminAction::new()->execute($dto, 'You must be an administrator to view organisation payouts.');

        return OrganizationPayoutAccountService::enabled();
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
