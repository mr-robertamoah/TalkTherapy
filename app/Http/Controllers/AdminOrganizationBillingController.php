<?php

namespace App\Http\Controllers;

use App\Actions\Organization\GetSimulatedOrganizationInvoicesForAdminAction;
use App\Enums\OrganizationInvoiceStatusEnum;
use App\Http\Middleware\EnsureUserIsAdmin;
use App\Http\Resources\AdminBillingSuspendedOrganizationResource;
use App\Http\Resources\AdminSimulatedOrganizationInvoiceResource;
use App\Models\Organization;
use App\Models\OrganizationInvoice;
use App\Services\OrganizationService;
use App\Support\AdminAuthority;
use App\Support\AdminListFilters;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redirect;
use Inertia\Inertia;
use Throwable;

// TT-7.3b-followup/SCRUM-245: the manual "resolve this" surface SCRUM-238 deliberately left
// unbuilt. Mirrors AdminPayoutController's own shape -- inline admin-gate on index() (a page,
// redirected home on failure), Redirect::back() on the two write actions (mirrors
// PayoutController::triggerPayout()'s identical convention).
class AdminOrganizationBillingController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        if (is_null($user) || $user->isNotAdmin()) {
            return Redirect::route('home')->with('message', EnsureUserIsAdmin::MESSAGE);
        }

        // SCRUM-555: 20 a page, searched by name with the shared filter bar (AdminListFilters).
        $list = AdminListFilters::fromRequest($request, search: true);
        // SCRUM-569 (SCRUM-561 M7): the Simulated section's invoices (`simulated_*`), null when it isn't shown.
        $simulatedList = AdminListFilters::fromRequest($request, 'simulated', statuses: OrganizationInvoiceStatusEnum::values());

        return Inertia::render('Admin/OrganizationBilling', [
            'organizations' => fn () => $list->toProp(AdminBillingSuspendedOrganizationResource::collection(
                OrganizationService::new()->getBillingSuspendedOrganizationsForAdmin($user, $list)
            )),
            'simulatedInvoices' => fn () => GetSimulatedOrganizationInvoicesForAdminAction::shown()
                ? $simulatedList->toProp(AdminSimulatedOrganizationInvoiceResource::collection(
                    GetSimulatedOrganizationInvoicesForAdminAction::new()->execute($user, $simulatedList)
                ))
                : null,
        ]);
    }

    public function retrySettlement(Request $request)
    {
        try {
            $invoice = OrganizationInvoice::find($request->route('organizationInvoiceId'));
            // SCRUM-587 (M3): never their own organisation's bill.
            AdminAuthority::refuseIfOwnOrganization($request->user(), $invoice?->organization);

            OrganizationService::new()->retryOrganizationInvoiceSettlement($request->user(), $invoice);

            return Redirect::back();
        } catch (Throwable $th) {
            $status = $this->statusFor($th);
            $message = $this->messageFor($th, $status);

            return Redirect::back()->withErrors(['alert' => $message]);
        }
    }

    public function liftSuspension(Request $request)
    {
        // SCRUM-513: lifting is a recorded decision -- it says why. Outside the try, so a missing reason comes back as
        // the field's own error (errors.reason), not a generic alert.
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        try {
            $organization = Organization::find($request->route('organizationId'));
            // SCRUM-587 (M3): never their own organisation's suspension.
            AdminAuthority::refuseIfOwnOrganization($request->user(), $organization);

            OrganizationService::new()->liftOrganizationBillingSuspension(
                $request->user(),
                $organization,
                trim($validated['reason'])
            );

            return Redirect::back();
        } catch (Throwable $th) {
            $status = $this->statusFor($th);
            $message = $this->messageFor($th, $status);

            return Redirect::back()->withErrors(['alert' => $message]);
        }
    }
}
