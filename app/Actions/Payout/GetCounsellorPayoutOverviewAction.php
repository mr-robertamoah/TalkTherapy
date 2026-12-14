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

// TT-7.6d/SCRUM-228: read-only aggregation for the counsellor's own payout screen -- deliberately
// not itself an Ensure*/authorization action, since it's only ever called for the counsellor's
// own settings page (CounsellorService::getCounsellorSettingsData(), owner-only since SCRUM-522) and
// their own dashboard.
class GetCounsellorPayoutOverviewAction extends Action
{
    public function execute(Counsellor $counsellor): array
    {
        $payoutAccount = $counsellor->payoutAccount;

        // Only earnings in the payout destination's own currency are actually withdrawable
        // (TriggerCounsellorPayoutAction's own rule -- no cross-currency conversion exists).
        // Shown regardless of whether a destination exists yet, so a counsellor can see they have
        // earnings waiting even before onboarding a payout destination.
        $pendingEarnings = $counsellor->earnings()
            ->where('status', CounsellorEarningStatusEnum::pending->value)
            ->whereNotBeingRefunded()
            ->when($payoutAccount, fn ($query) => $query->where('currency', $payoutAccount->currency))
            ->latest()
            ->get();

        $availableAmount = (int) $pendingEarnings->sum('net_amount');

        // Bugfix (2026-12-14): pending earnings held back while their payment is being refunded --
        // shown so the smaller balance is explained. Released if the refund fails, reversed if not.
        $heldForRefund = $counsellor->earnings()
            ->where('status', CounsellorEarningStatusEnum::pending->value)
            ->whereBeingRefunded()
            ->when($payoutAccount, fn ($query) => $query->where('currency', $payoutAccount->currency))
            ->get(['net_amount', 'currency']);
        $currency = $payoutAccount?->currency ?? $pendingEarnings->first()?->currency;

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
                'currency' => $payoutAccount?->currency ?? $heldForRefund->first()?->currency,
            ],
            'currency' => $currency,
            'minimumPayoutAmount' => $currency ? SettingsService::new()->getMinimumPayoutAmount($currency) : null,
            'payoutHistory' => CounsellorPayoutResource::collection($counsellor->payouts()->latest()->limit(10)->get()),
            // TT-7.10b/SCRUM-468: a commission-free period running or coming up -- its dates only; TT-7.11e/SCRUM-475:
            // platform-wide or this counsellor's own (`scope`). Also the dashboard's (GetCounsellorDashboardAction).
            'commissionFreeNotice' => PlatformFeeWaiverService::new()->getCommissionFreeNotice($counsellor),
        ];
    }
}
