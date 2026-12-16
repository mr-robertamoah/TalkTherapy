<?php

namespace App\Http\Controllers;

use App\DTOs\OrganizationDTO;
use App\Models\Organization;
use App\Services\OrganizationPayoutService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redirect;
use Throwable;

// SCRUM-545 (P8-5): an owner withdraws the organisation's available revenue share from its dashboard (shown there by
// OrganizationController::dashboard()). A platform administrator starts one from the admin payouts page instead
// (AdminOrganizationPayoutController); both go through TriggerOrganizationPayoutAction.
class OrganizationPayoutController extends Controller
{
    public function store(Request $request, $organizationId)
    {
        try {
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
