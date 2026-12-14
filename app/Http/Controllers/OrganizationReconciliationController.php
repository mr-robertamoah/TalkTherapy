<?php

namespace App\Http\Controllers;

use App\Actions\Organization\GetOrganizationFinancedTransactionsAction;
use App\Actions\Organization\GetOrganizationReconciliationCounsellorsAction;
use App\Actions\Organization\GetOrganizationReconciliationTotalsAction;
use App\Actions\Organization\GetOrganizationRetainerInvoicesAction;
use App\DTOs\OrganizationDTO;
use App\Enums\OrganizationReconciliationStatusEnum;
use App\Http\Requests\OrganizationReconciliationRequest;
use App\Http\Resources\OrganizationFinancedTransactionResource;
use App\Http\Resources\OrganizationInvoiceResource;
use App\Http\Resources\OrganizationResource;
use App\Models\Organization;
use App\Services\OrganizationService;
use App\Services\PlatformFeeWaiverService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Redirect;
use Inertia\Inertia;
use Throwable;

// TT-7.3b-j/SCRUM-241: org-admin reconciliation view -- mirrors OrganizationController::dashboard()'s
// own page-plus-dedicated-JSON-endpoints shape (TT-6.6a) exactly, including the paginator-repoint
// trick (each initial paginator's path is set to its own dedicated route, not this page's own
// route, so a later "load more" axios GET gets JSON back rather than a full Inertia page).
//
// SCRUM-533: filters (dates, status, counsellor -- OrganizationReconciliationRequest) shared by the page, both JSON lists
// (each paginator's links carry them) and the CSV export; per-currency totals for the filters; the counsellor options.
class OrganizationReconciliationController extends Controller
{
    public function index(OrganizationReconciliationRequest $request)
    {
        try {
            $dto = $this->dto($request);
            $filters = $request->filters();
            $chargeFilters = $request->chargeFilters();
            $invoiceFilters = $request->invoiceFilters();

            // Each list's query is built once (its action checks the viewer is this organisation's admin) and reused
            // for its page and for the totals.
            $chargesAction = GetOrganizationFinancedTransactionsAction::new();
            $invoicesAction = GetOrganizationRetainerInvoicesAction::new();
            $charges = $chargesAction->query($dto, $chargeFilters);
            $invoices = $invoicesAction->query($dto, $invoiceFilters);
            $organization = $dto->organization;

            $transactionsPaginator = $chargesAction->paginate(clone $charges, $chargeFilters);
            $transactionsPaginator->setPath(route('organizations.reconciliation.transactions', ['organizationId' => $organization->id]))->appends($filters);

            $invoicesPaginator = $invoicesAction->paginate(clone $invoices, $invoiceFilters);
            $invoicesPaginator->setPath(route('organizations.reconciliation.invoices', ['organizationId' => $organization->id]))->appends($filters);

            return Inertia::render('Organization/Reconciliation', [
                'organization' => new OrganizationResource($organization),
                'financedTransactions' => $this->paginatedResource(OrganizationFinancedTransactionResource::collection($transactionsPaginator)),
                'retainerInvoices' => $this->paginatedResource(OrganizationInvoiceResource::collection($invoicesPaginator)),
                // TT-7.10b/SCRUM-468: a platform-wide commission-free period running or coming up -- its dates only.
                'commissionFreeNotice' => PlatformFeeWaiverService::new()->getCommissionFreeNotice(),
                'filters' => (object) $filters,
                'statuses' => OrganizationReconciliationStatusEnum::values(),
                'counsellors' => GetOrganizationReconciliationCounsellorsAction::new()->execute($dto),
                'totals' => GetOrganizationReconciliationTotalsAction::new()->execute($charges, $invoices),
            ]);
        } catch (Throwable $th) {
            $message = $this->messageFor($th, $this->statusFor($th));

            return Redirect::route('home')->withErrors(['alert' => $message]);
        }
    }

    public function transactions(OrganizationReconciliationRequest $request)
    {
        try {
            return OrganizationFinancedTransactionResource::collection(
                OrganizationService::new()->getOrganizationFinancedTransactions($this->dto($request), $request->chargeFilters())->appends($request->filters())
            );
        } catch (Throwable $th) {
            $status = $this->statusFor($th);

            return response()->json(['message' => $this->messageFor($th, $status)], $status);
        }
    }

    public function invoices(OrganizationReconciliationRequest $request)
    {
        try {
            return OrganizationInvoiceResource::collection(
                OrganizationService::new()->getOrganizationRetainerInvoices($this->dto($request), $request->invoiceFilters())->appends($request->filters())
            );
        } catch (Throwable $th) {
            $status = $this->statusFor($th);

            return response()->json(['message' => $this->messageFor($th, $status)], $status);
        }
    }

    private function dto(Request $request): OrganizationDTO
    {
        return OrganizationDTO::new()->fromArray([
            'user' => $request->user(),
            'organization' => Organization::find($request->route('organizationId')),
        ]);
    }

    private function paginatedResource(AnonymousResourceCollection $resource): array
    {
        return $resource->response()->getData(true);
    }
}
