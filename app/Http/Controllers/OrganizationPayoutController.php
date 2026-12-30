<?php

namespace App\Http\Controllers;

use App\DTOs\OrganizationDTO;
use App\Models\Organization;
use App\Services\OrganizationPayoutService;
use App\Support\SimulatedPayments;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redirect;
use Throwable;

// SCRUM-545 (P8-5): an owner withdraws the organisation's available revenue share from its dashboard (shown there by
// OrganizationController::dashboard()). A platform administrator starts one from the admin payouts page instead
// (AdminOrganizationPayoutController); both go through TriggerOrganizationPayoutAction.
class OrganizationPayoutController extends Controller
{
    // SCRUM-569 (SCRUM-561 M7): `simulated` (required) is the kind of balance the dashboard showed. A payout is real or
    // simulated by the switch, so if the switch changed since the page loaded it is refused (409) before anything is
    // claimed (SimulatedPayments::ensureSwitchIs(), as the admin's Pay out and the counsellor's Withdraw).
    public function store(Request $request, $organizationId)
    {
        $simulated = (bool) $request->validate(['simulated' => ['required', 'boolean']])['simulated'];

        try {
            SimulatedPayments::ensureSwitchIs($simulated);

            OrganizationPayoutService::new()->trigger(OrganizationDTO::new()->fromArray([
                'user' => $request->user(),
                'organization' => Organization::find($organizationId),
            ]));

            return Redirect::back();
        } catch (Throwable $th) {
            return $this->failureResponse($request, $th);
        }
    }
}
