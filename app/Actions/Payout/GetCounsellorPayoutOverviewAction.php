<?php

namespace App\Actions\Payout;

use App\Actions\Action;
use App\Enums\CounsellorEarningStatusEnum;
use App\Enums\SuspensionScopeEnum;
use App\Http\Resources\CounsellorEarningResource;
use App\Http\Resources\CounsellorPayoutAccountResource;
use App\Http\Resources\CounsellorPayoutResource;
use App\Models\Counsellor;
use App\Services\PlatformFeeWaiverService;
use App\Services\SettingsService;
use App\Support\SimulatedPayments;
use Illuminate\Database\Eloquent\Collection;

// TT-7.6d/SCRUM-228: read-only aggregation for the counsellor's own payout screen -- deliberately
// not itself an Ensure*/authorization action, since it's only ever called for the counsellor's
// own settings page (CounsellorService::getCounsellorSettingsData(), owner-only since SCRUM-522) and
// their own dashboard.
class GetCounsellorPayoutOverviewAction extends Action
{
    // SCRUM-532: `pendingBalances` (every currency's pending total) only when asked -- the settings page shows it; the
    // dashboard and the admin overview don't, so they don't pay for the query.
    public function execute(Counsellor $counsellor, bool $withPendingBalances = false): array
    {
        $payoutAccount = $counsellor->payoutAccount;
        // SCRUM-565 (SCRUM-561 M3): the balance Withdraw would pay out -- real, or simulated while payments are
        // simulated (TriggerCounsellorPayoutAction's own rule), never the two added together.
        $simulated = SimulatedPayments::isOn();
        $pending = fn () => $counsellor->earnings()->where('status', CounsellorEarningStatusEnum::pending->value)->whereSimulation($simulated);

        // Only earnings in the payout destination's own currency are actually withdrawable
        // (TriggerCounsellorPayoutAction's own rule -- no cross-currency conversion exists).
        // Shown regardless of whether a destination exists yet, so a counsellor can see they have
        // earnings waiting even before onboarding a payout destination. SCRUM-532: with no destination yet, that is the
        // currency of their latest pending earning -- one currency, so the list and its total agree (GHS and USD were
        // once added together). Every currency's own total is `pendingBalances`.
        $currency = $payoutAccount?->currency ?? $pending()->latest()->latest('id')->value('currency');

        // SCRUM-542: with the organisation that took a revenue share of each, for the "gross - fee - share = net" line.
        $pendingEarnings = $currency ? $pending()->whereNotBeingRefunded()->where('currency', $currency)->with('revenueShareOrganization:id,name')->latest()->get() : new Collection;

        $availableAmount = (int) $pendingEarnings->sum('net_amount');

        // Bugfix (2026-12-14): pending earnings held back while their payment is being refunded --
        // shown so the smaller balance is explained. Released if the refund fails, reversed if not.
        $heldForRefund = $currency
            ? $pending()->whereBeingRefunded()->where('currency', $currency)->get(['net_amount', 'currency'])
            : new Collection;

        return [
            'payoutAccount' => $payoutAccount ? new CounsellorPayoutAccountResource($payoutAccount) : null,
            // SCRUM-363: suspended -- payouts held until it ends.
            'onHold' => $counsellor->isSuspended(),
            'onHoldUntil' => $counsellor->user?->activeSuspension(SuspensionScopeEnum::counsellor)?->ends_at,
            'pendingEarnings' => CounsellorEarningResource::collection($pendingEarnings),
            'availableAmount' => $availableAmount,
            'heldForRefund' => [
                'count' => $heldForRefund->count(),
                'amount' => (int) $heldForRefund->sum('net_amount'),
                'currency' => $currency,
            ],
            'currency' => $currency,
            // SCRUM-565: whether the balance above (and the pending balances) are simulated -- labelled as such.
            'simulated' => $simulated,
            // SCRUM-532: the pending balance in every currency, not only the withdrawable one above.
            ...($withPendingBalances ? ['pendingBalances' => GetCounsellorPendingBalancesAction::new()->execute($counsellor, $payoutAccount?->currency, $simulated)] : []),
            'minimumPayoutAmount' => $currency ? SettingsService::new()->getMinimumPayoutAmount($currency) : null,
            'payoutHistory' => CounsellorPayoutResource::collection($counsellor->payouts()->latest()->limit(10)->get()),
            // TT-7.10b/SCRUM-468: a commission-free period running or coming up -- its dates only; TT-7.11e/SCRUM-475:
            // platform-wide or this counsellor's own (`scope`). Also the dashboard's (GetCounsellorDashboardAction).
            'commissionFreeNotice' => PlatformFeeWaiverService::new()->getCommissionFreeNotice($counsellor),
        ];
    }
}
