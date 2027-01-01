<?php

namespace App\Actions\GroupTherapy;

use App\Actions\Action;
use App\Models\Counsellor;
use App\Support\PlatformFeePolicy;
use Illuminate\Support\Collection;

// SCRUM-594/595: the ONE place a payment for a member's place in a group is divided -- whoever pays it. A member's own
// payment (GenerateCounsellorEarningsAction), an organisation's card charge for the place (ChargeOrganizationForModelAction)
// and a retainer's invoice lines for it (RecordOrganizationInvoiceLineForSessionAction, both through
// ComputeOrganizationPlaceLinesAction) all use this, with the same counsellors (GroupTherapy::payableCounsellorsFor) and
// the same price (GroupPlacePrice -- the member's own checkout charges that price too), so the three can't drift.
//
// The whole amount goes to the counsellors: split equally (any remainder on the first), and each counsellor's part pays
// the platform fee as it stood ($policy, a fee-free period included). Nothing is left over: the lines' gross parts add up
// to $amount exactly, and each gross is its fee plus its net. There is no creator's share and no percentage setting any
// more (SCRUM-594, the product owner's decision 2027-01-01).
//
// So gross and fee match line for line whoever pays. A counsellor's provider organisation's revenue share is taken later
// out of the net (GenerateCounsellorEarningsAction) -- since SCRUM-595's decision B on every payer's group place, the
// organisation's included -- so the earnings' net matches across payers too, and net + fee + organisation share = gross.
class SplitGroupPlaceAmongCounsellorsAction extends Action
{
    /**
     * @param  Collection<int, Counsellor>  $counsellors  who share it -- the group's counsellors active when it is paid
     * @return list<array{counsellor: Counsellor, gross: int, fee: int, net: int, platform_fee_waiver_id: ?int, waived_fee_amount: int}>
     */
    public function execute(int $amount, Collection $counsellors, PlatformFeePolicy $policy): array
    {
        $counsellors = $counsellors->values();
        $count = $counsellors->count();

        if ($count === 0) {
            return [];
        }

        $base = intdiv($amount, $count);
        $remainder = $amount - $base * $count;

        return $counsellors->map(function (Counsellor $counsellor, int $index) use ($base, $remainder, $policy) {
            $gross = $base + ($index === 0 ? $remainder : 0);
            $fee = $policy->feeFor($gross, $counsellor);

            return [
                'counsellor' => $counsellor,
                'gross' => $gross,
                'fee' => $fee['fee'],
                'net' => $gross - $fee['fee'],
                'platform_fee_waiver_id' => $fee['waiverId'],
                'waived_fee_amount' => $fee['waived'],
            ];
        })->all();
    }
}
