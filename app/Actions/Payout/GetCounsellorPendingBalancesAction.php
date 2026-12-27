<?php

namespace App\Actions\Payout;

use App\Actions\Action;
use App\Models\Counsellor;
use App\Models\CounsellorEarning;
use App\Support\SimulatedPayments;

// SCRUM-532: a counsellor's pending (not yet paid out) balance in every currency they have earned in -- one query.
// Only the payout destination's own currency can be withdrawn (TriggerCounsellorPayoutAction: no conversion exists),
// so each balance says whether it is that one. Not an authorization action: callers pass the counsellor whose own
// page this is (GetCounsellorPayoutOverviewAction, the earnings history page).
class GetCounsellorPendingBalancesAction extends Action
{
    /**
     * @return array<int, array{currency: string, amount: int, earnings: int, withdrawable: bool}>
     */
    // SCRUM-565 (SCRUM-561): $simulated false (the default) gives the real balances, true the simulated ones -- shown in
    // their own labelled place, never added in. A simulated balance is `withdrawable` only while payments are simulated
    // (once the switch is off no payout ever takes it -- TriggerCounsellorPayoutAction). A real balance keeps the
    // currency-only answer even while simulated: the page words "not withdrawable" as "not in your payout currency",
    // and the settings page explains the simulated switch (counsellors.profile.payouts.destination_*).
    public function execute(Counsellor $counsellor, ?string $payoutCurrency, bool $simulated = false): array
    {
        return CounsellorEarning::query()
            ->where('counsellor_id', $counsellor->id)
            ->wherePending()
            // Bugfix (2026-12-14): money whose payment is being refunded is held, not owed -- left out, so these totals
            // agree with the Available Balance (the held amount is shown on its own).
            ->whereNotBeingRefunded()
            // SCRUM-561: real money only -- what a simulated payment "earned" is never owed or withdrawable as real money.
            ->whereSimulation($simulated)
            ->selectRaw('currency, SUM(net_amount) as amount, COUNT(*) as earnings')
            ->groupBy('currency')
            ->orderBy('currency')
            ->toBase()
            ->get()
            ->map(fn ($balance) => [
                'currency' => $balance->currency,
                'amount' => (int) $balance->amount,
                'earnings' => (int) $balance->earnings,
                'withdrawable' => ! is_null($payoutCurrency) && $balance->currency === $payoutCurrency && (! $simulated || SimulatedPayments::isOn()),
            ])
            ->values()
            ->all();
    }
}
