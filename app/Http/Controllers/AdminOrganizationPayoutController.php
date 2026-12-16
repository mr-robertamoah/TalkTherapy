<?php

namespace App\Http\Controllers;

use App\DTOs\OrganizationDTO;
use App\Models\Organization;
use App\Services\OrganizationPayoutService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redirect;
use Throwable;

// SCRUM-545 (P8-5): a platform administrator starts a payout on an organisation's behalf from the admin payouts page
// (listed by AdminPayoutController::index()) -- the same action, holds and minimum as an owner's withdrawal; no bypass.
class AdminOrganizationPayoutController extends Controller
{
    public function store(Request $request, $organizationId)
    {
        try {
            OrganizationPayoutService::new()->trigger(OrganizationDTO::new()->fromArray([
                'user' => $request->user(),
                // A soft-deleted organisation is found too, so the administrator gets its hold rather than "not found".
                'organization' => Organization::withTrashed()->find($organizationId),
            ]));

            return Redirect::back();
        } catch (Throwable $th) {
            return $this->failureResponse($request, $th);
        }
    }
}
