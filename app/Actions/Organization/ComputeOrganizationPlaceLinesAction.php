<?php

namespace App\Actions\Organization;

use App\Actions\Action;
use App\Actions\GroupTherapy\SplitGroupPlaceAmongCounsellorsAction;
use App\Actions\Transaction\ResolveCounsellorListedAmountAction;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\OrganizationCounsellorCompensation;
use App\Models\Session;
use App\Models\Therapy;
use App\Support\GroupPlacePrice;
use App\Support\PlatformFeePolicy;
use Closure;
use Illuminate\Support\Collection;

// SCRUM-595: what an organisation is billed for one member's place, per counsellor -- the one line-building both the
// card charge (ChargeOrganizationForModelAction) and the retainer invoice (RecordOrganizationInvoiceLineForSessionAction)
// use, so the two can't drift.
//  - A group: its listed price for the place (GroupPlacePrice), split among $counsellors exactly as the member's own
//    payment is (SplitGroupPlaceAmongCounsellorsAction). No terms. `unpriced` when the place has no price.
//  - A one-to-one therapy: its counsellor's terms with the organisation (ComputeOrganizationChargeBreakdownAction, with
//    $seat and the listed rate as SCRUM-420 left them). `skipped` lists a counsellor with no terms or an uncomputable share.
class ComputeOrganizationPlaceLinesAction extends Action
{
    /**
     * @param  Collection<int, Counsellor>  $counsellors  who share it -- a group's GroupTherapy::payableCounsellorsFor()
     * @param  Closure(Counsellor): ?OrganizationCounsellorCompensation  $termsFor  one-to-one only
     * @return array{lines: list<array{counsellor: Counsellor, net: int, fee: int, platform_fee_waiver_id: ?int, waived_fee_amount: int}>, skipped: list<array>, unpriced: bool}
     */
    public function execute(Therapy|GroupTherapy $therapy, Therapy|GroupTherapy|Session $for, Collection $counsellors, PlatformFeePolicy $policy, ?Closure $termsFor = null, array $seat = [0, 1]): array
    {
        if ($therapy instanceof GroupTherapy) {
            $price = GroupPlacePrice::minorFor($for instanceof Session ? $for : $therapy);

            return $price === null
                ? ['lines' => [], 'skipped' => [], 'unpriced' => true]
                : ['lines' => SplitGroupPlaceAmongCounsellorsAction::new()->execute($price, $counsellors, $policy), 'skipped' => [], 'unpriced' => false];
        }

        $breakdown = ComputeOrganizationChargeBreakdownAction::new()->execute(
            $counsellors,
            $termsFor,
            ResolveCounsellorListedAmountAction::new()->execute($for),
            $seat,
            $policy
        );

        return [...$breakdown, 'unpriced' => false];
    }
}
