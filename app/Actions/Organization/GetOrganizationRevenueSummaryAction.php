<?php

namespace App\Actions\Organization;

use App\Actions\Action;
use App\Actions\Organization\Payout\GetOrganizationPayableBalancesAction;
use App\Actions\Organization\Payout\GetOrganizationPayoutHoldAction;
use App\DTOs\OrganizationDTO;
use App\Enums\OrganizationEarningStatusEnum;
use App\Models\OrganizationEarning;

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
class GetOrganizationRevenueSummaryAction extends Action
{
    public function execute(OrganizationDTO $dto): array
    {
        EnsureUserIsOrganizationAdminAction::new()->execute($dto);

        $organization = $dto->organization;
        $account = $organization->payoutAccount()->first();
        $payable = GetOrganizationPayableBalancesAction::new()->execute([$organization->id])->get($organization->id, []);

        $byStatus = OrganizationEarning::query()
            ->where('organization_id', $organization->id)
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

        $hold = GetOrganizationPayoutHoldAction::new()->execute($organization, $account);

        return [
            'payoutCurrency' => $account?->currency,
            'balances' => $balances,
            'hold' => $hold,
            'holdMessage' => $hold ? GetOrganizationPayoutHoldAction::message($hold) : null,
        ];
    }
}
