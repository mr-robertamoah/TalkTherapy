<?php

namespace App\Actions\Transaction;

use App\Actions\Action;
use App\Models\GroupTherapy;
use App\Models\Session;
use App\Models\Therapy;
use App\Support\Money;

// TT-7.3b-d/SCRUM-235 (reviewer finding): extracted from a byte-for-byte duplicate between
// ChargeOrganizationForModelAction and GenerateCounsellorEarningsAction -- the ONE place a
// GetPayableAmountAction result becomes the minor-units integer both ComputeCounsellorCompensationShareAction's
// COUNSELLOR_RATE basis and ComputePlatformFeeAction's own basis are computed from.
class ResolveCounsellorListedAmountAction extends Action
{
    public function execute(Therapy|GroupTherapy|Session $for): ?int
    {
        $payable = GetPayableAmountAction::new()->execute($for);

        // SCRUM-595 (review): the same conversion the member's checkout uses (Money::toMinor).
        return isset($payable['amount']) && $payable['amount'] !== '' ? Money::toMinor($payable['amount']) : null;
    }
}
