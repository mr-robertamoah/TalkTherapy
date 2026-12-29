<?php

namespace App\Actions\Organization;

use App\Actions\Action;
use App\Actions\Organization\Payout\GetOrganizationPayableBalancesAction;
use App\Actions\Organization\Payout\GetOrganizationPayoutHoldAction;
use App\Actions\Organization\Payout\TriggerOrganizationPayoutAction;
use App\DTOs\OrganizationDTO;
use App\Enums\OrganizationEarningStatusEnum;
use App\Models\Organization;
use App\Models\OrganizationEarning;
use App\Support\SimulatedPayments;

// SCRUM-546 (P8-6): the revenue page's summary, for the organisation's owners and admins only (checked here) -- every
// revenue share it has ever taken, per currency (minor units, never added across currencies), by where the money is:
// - available: PENDING and payable now (GetOrganizationPayableBalancesAction's rule: not being refunded, the
//   counsellor's earning not reversed);
// - waiting: PENDING but not payable now (its payment is being refunded, or its counsellor earning was reversed);
// - inPayout: PROCESSING (claimed by a payout being sent);
// - paidOut: PAID_OUT;
// - reversed: REVERSED (its payment was refunded before it was paid out).
// Plus the payout account's currency and why payouts are held (GetOrganizationPayoutHoldAction), if they are. Totals
// only: no row, payment or client.
//
// SCRUM-567 (SCRUM-561 M5): `balances` are real shares only. What simulated payments would have earned is in
// `simulatedBalances` (the same shape; empty when there is none -- a real server never shows it), never added in.
// `simulatedPayable` says whether a simulated "available" balance can be withdrawn at all: only while payments are
// simulated (once the switch is off no payout ever claims it -- TriggerOrganizationPayoutAction). `accountKindMismatch`
// says the payout account is the other kind from a payout made now (TriggerOrganizationPayoutAction refuses it), so
// neither balance is "available" -- the dashboard's accountMessage says the same.
class GetOrganizationRevenueSummaryAction extends Action
{
    public function execute(OrganizationDTO $dto): array
    {
        EnsureUserIsOrganizationAdminAction::new()->execute($dto);

        $organization = $dto->organization;
        $account = $organization->payoutAccount()->first();
        $hold = GetOrganizationPayoutHoldAction::new()->execute($organization, $account);

        return [
            'payoutCurrency' => $account?->currency,
            'balances' => $this->balances($organization, simulated: false),
            'simulatedBalances' => $this->balances($organization, simulated: true),
            'simulatedPayable' => SimulatedPayments::isOn(),
            'accountKindMismatch' => TriggerOrganizationPayoutAction::accountKindMismatch($account, SimulatedPayments::isOn()),
            'hold' => $hold,
            'holdMessage' => $hold ? GetOrganizationPayoutHoldAction::message($hold) : null,
        ];
    }

    /** @return array<int, array{currency: string, available: int, waiting: int, inPayout: int, paidOut: int, reversed: int}> */
    private function balances(Organization $organization, bool $simulated): array
    {
        $payable = GetOrganizationPayableBalancesAction::new()->execute([$organization->id], $simulated)->get($organization->id, []);

        $byStatus = OrganizationEarning::query()
            ->where('organization_id', $organization->id)
            ->whereSimulation($simulated)
            ->toBase()
            ->selectRaw('currency, status, sum(amount) as total')
            ->groupBy('currency', 'status')
            ->get();

        $balances = [];

        foreach ($byStatus->pluck('currency')->merge(array_keys($payable))->unique()->sort()->values() as $currency) {
            $total = fn (OrganizationEarningStatusEnum $status) => (int) $byStatus
                ->where('currency', $currency)
                ->where('status', $status->value)
                ->sum('total');
            $available = $payable[$currency] ?? 0;

            $balances[] = [
                'currency' => $currency,
                'available' => $available,
                'waiting' => max($total(OrganizationEarningStatusEnum::pending) - $available, 0),
                'inPayout' => $total(OrganizationEarningStatusEnum::processing),
                'paidOut' => $total(OrganizationEarningStatusEnum::paidOut),
                'reversed' => $total(OrganizationEarningStatusEnum::reversed),
            ];
        }

        return $balances;
    }
}
