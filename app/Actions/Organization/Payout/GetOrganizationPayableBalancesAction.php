<?php

namespace App\Actions\Organization\Payout;

use App\Actions\Action;
use App\Enums\OrganizationEarningStatusEnum;
use App\Models\OrganizationEarning;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

// SCRUM-545 (P8-5): what organisations could be paid now, by currency -- the sum of their PENDING shares a payout may
// claim (not being refunded, counsellor earning not REVERSED: the same filters as TriggerOrganizationPayoutAction).
// A display figure only; the payout re-reads it under locks. Keyed by organisation id, then currency => minor units.
// SCRUM-567 (SCRUM-561 M5): real shares by default; $simulated true gives the simulated ones instead (what a simulated
// payout would claim -- TriggerOrganizationPayoutAction's whereSimulation()), never the two added together.
class GetOrganizationPayableBalancesAction extends Action
{
    /**
     * @param  array<int, int>|null  $organizationIds  null for every organisation with something pending
     * @return Collection<int, array<string, int>>
     */
    public function execute(?array $organizationIds = null, bool $simulated = false): Collection
    {
        return self::payable($simulated)
            ->when(! is_null($organizationIds), fn ($query) => $query->whereIn('organization_id', $organizationIds))
            ->groupBy('organization_id', 'currency')
            ->selectRaw('organization_id, currency, SUM(amount) as total')
            ->orderBy('organization_id')
            ->orderBy('currency')
            ->toBase()
            ->get()
            ->groupBy('organization_id')
            ->map(fn (Collection $rows) => $rows->mapWithKeys(fn ($row) => [$row->currency => (int) $row->total])->all());
    }

    // The shares a payout could claim now. SCRUM-554: the admin page pages the organisations having any
    // (whereIn('id', payable()->select('organization_id'))) and reads the balances of one page only.
    public static function payable(bool $simulated = false): Builder
    {
        return OrganizationEarning::query()
            ->where('status', OrganizationEarningStatusEnum::pending->value)
            ->whereNotBeingRefunded()
            ->whereCounsellorEarningNotReversed()
            // SCRUM-561: real shares only -- a simulated payment's share is never owed. SCRUM-567: or, when asked, the
            // simulated ones only (shown labelled, apart from the real ones).
            ->whereSimulation($simulated);
    }
}
