<?php

namespace App\Http\Controllers;

use App\DTOs\ReviewOrganizationPayoutAccountDTO;
use App\Http\Requests\ReviewOrganizationPayoutAccountRequest;
use App\Models\OrganizationPayoutAccount;
use App\Services\OrganizationPayoutAccountService;
use Illuminate\Support\Facades\Redirect;
use Throwable;

// SCRUM-544 (P8-4): a platform administrator approves or rejects an organisation's payout account from the admin payouts
// page (listed by AdminPayoutController::index()). Review only -- administrators never edit an account.
class AdminOrganizationPayoutAccountController extends Controller
{
    public function review(ReviewOrganizationPayoutAccountRequest $request, $accountId)
    {
        try {
            OrganizationPayoutAccountService::new()->review(ReviewOrganizationPayoutAccountDTO::new()->fromArray([
                'user' => $request->user(),
                'account' => OrganizationPayoutAccount::find($accountId),
                'approve' => $request->validated('decision') === 'approve',
                'reason' => $request->validated('reason'),
                'revision' => (int) $request->validated('revision'),
            ]));

            return Redirect::back();
        } catch (Throwable $th) {
            // Back with the alert; an unexpected failure (500) is reported, shown as the generic message.
            return $this->failureResponse($request, $th);
        }
    }
}
