<?php

namespace App\Http\Controllers;

use App\DTOs\OrganizationPayoutAccountDTO;
use App\Enums\PayoutDestinationTypeEnum;
use App\Http\Requests\OrganizationPayoutAccountRequest;
use App\Models\Organization;
use App\Services\OrganizationPayoutAccountService;
use Illuminate\Support\Facades\Redirect;
use Throwable;

// SCRUM-544 (P8-4): an owner adds or changes the organisation's payout account from its dashboard. The account is shown
// on the dashboard itself (OrganizationController::dashboard()), so there is no page of its own here.
class OrganizationPayoutAccountController extends Controller
{
    public function store(OrganizationPayoutAccountRequest $request, $organizationId)
    {
        try {
            OrganizationPayoutAccountService::new()->set(OrganizationPayoutAccountDTO::new()->fromArray([
                'user' => $request->user(),
                'organization' => Organization::find($organizationId),
                'type' => PayoutDestinationTypeEnum::from($request->validated('type')),
                'accountNumber' => $request->validated('accountNumber'),
                'bankCode' => $request->validated('bankCode'),
                'currency' => $request->validated('currency'),
                'taxIdentificationNumber' => $request->validated('taxIdentificationNumber'),
            ]));

            return Redirect::back();
        } catch (Throwable $th) {
            // Back with the alert; an unexpected failure (500) is reported, shown as the generic message.
            return $this->failureResponse($request, $th);
        }
    }
}
