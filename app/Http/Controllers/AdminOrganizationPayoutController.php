<?php

namespace App\Http\Controllers;

use App\DTOs\OrganizationDTO;
use App\Models\Organization;
use App\Services\OrganizationPayoutService;
use App\Support\AdminAuthority;
use App\Support\SimulatedPayments;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redirect;
use Throwable;

// SCRUM-545 (P8-5): a platform administrator starts a payout on an organisation's behalf from the admin payouts page
// (listed by AdminPayoutController::index()) -- the same action, holds and minimum as an owner's withdrawal; no bypass.
class AdminOrganizationPayoutController extends Controller
{
    // SCRUM-569 (SCRUM-561 M7): the page sends `simulated` (required) -- which list the administrator pressed Pay out on
    // (the real one, or the Simulated tab's). The payout made is real or simulated by the switch
    // (TriggerOrganizationPayoutAction), so a list that no longer matches it (the switch changed since the page loaded)
    // is refused (409) before anything is claimed: the payout made is always the kind of balance the administrator was
    // shown.
    public function store(Request $request, $organizationId)
    {
        $simulated = (bool) $request->validate(['simulated' => ['required', 'boolean']])['simulated'];

        try {
            SimulatedPayments::ensureSwitchIs($simulated);

            // A soft-deleted organisation is found too, so the administrator gets its hold rather than "not found".
            $organization = Organization::withTrashed()->find($organizationId);
            // SCRUM-587 (M3): never their own organisation's payouts.
            AdminAuthority::refuseIfOwnOrganization($request->user(), $organization);

            OrganizationPayoutService::new()->trigger(OrganizationDTO::new()->fromArray([
                'user' => $request->user(),
                'organization' => $organization,
            ]));

            return Redirect::back();
        } catch (Throwable $th) {
            return $this->failureResponse($request, $th);
        }
    }
}
