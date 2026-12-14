<?php

namespace App\Actions\Payout;

use App\Actions\Action;
use App\Models\Counsellor;
use App\Models\CounsellorEarning;

// SCRUM-532: a counsellor's pending (not yet paid out) balance in every currency they have earned in -- one query.
// Only the payout destination's own currency can be withdrawn (TriggerCounsellorPayoutAction: no conversion exists),
// so each balance says whether it is that one. Not an authorization action: callers pass the counsellor whose own
// page this is (GetCounsellorPayoutOverviewAction, the earnings history page).
class GetCounsellorPendingBalancesAction extends Action
{
    /**
     * @return array<int, array{currency: string, amount: int, earnings: int, withdrawable: bool}>
     */
    public function execute(Counsellor $counsellor, ?string $payoutCurrency): array
    {
        return CounsellorEarning::query()
            ->where('counsellor_id', $counsellor->id)
            ->wherePending()
            ->selectRaw('currency, SUM(net_amount) as amount, COUNT(*) as earnings')
            ->groupBy('currency')
            ->orderBy('currency')
            ->toBase()
            ->get()
            ->map(fn ($balance) => [
                'currency' => $balance->currency,
                'amount' => (int) $balance->amount,
                'earnings' => (int) $balance->earnings,
                'withdrawable' => ! is_null($payoutCurrency) && $balance->currency === $payoutCurrency,
            ])
            ->values()
            ->all();
    }
}
