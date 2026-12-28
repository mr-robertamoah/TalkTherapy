<?php

namespace App\Http\Controllers;

use App\Actions\Organization\GetOrganizationFinancedTransactionsAction;
use App\Actions\Organization\GetOrganizationReconciliationCounsellorsAction;
use App\Actions\Organization\GetOrganizationReconciliationTotalsAction;
use App\Actions\Organization\GetOrganizationRetainerInvoicesAction;
use App\DTOs\OrganizationDTO;
use App\DTOs\PaymentHistoryDTO;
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
            $organization = $dto->organization;
            $real = $this->section($request, $dto, simulated: false);

            // SCRUM-566 (SCRUM-561): records made while payments were simulated are a section of their own, with their
            // own totals -- never in the real lists or totals. Shown once the organisation has any.
            $simulated = $this->hasSimulatedRecords($dto) ? $this->section($request, $dto, simulated: true) : null;

            return Inertia::render('Organization/Reconciliation', [
                'organization' => new OrganizationResource($organization),
                ...$real,
                'simulatedRecords' => $simulated,
                // TT-7.10b/SCRUM-468: a platform-wide commission-free period running or coming up -- its dates only.
                'commissionFreeNotice' => PlatformFeeWaiverService::new()->getCommissionFreeNotice(),
                'filters' => (object) $request->filters(),
                'statuses' => OrganizationReconciliationStatusEnum::values(),
                'counsellors' => GetOrganizationReconciliationCounsellorsAction::new()->execute($dto),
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
                OrganizationService::new()->getOrganizationFinancedTransactions($this->dto($request), $request->chargeFilters())->appends($request->pagingQuery())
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
                OrganizationService::new()->getOrganizationRetainerInvoices($this->dto($request), $request->invoiceFilters())->appends($request->pagingQuery())
            );
        } catch (Throwable $th) {
            $status = $this->statusFor($th);

            return response()->json(['message' => $this->messageFor($th, $status)], $status);
        }
    }

    // One section of the page -- the real rows or the simulated ones: both lists' first pages (each paginator's path
    // set to its own JSON route, so paging gets JSON back) and the totals for the filters. Each list's query is built
    // once (its action checks the viewer is this organisation's admin) and reused for its page and for the totals.
    private function section(OrganizationReconciliationRequest $request, OrganizationDTO $dto, bool $simulated): array
    {
        $chargeFilters = $request->chargeFilters($simulated);
        $invoiceFilters = $request->invoiceFilters($simulated);
        $chargesAction = GetOrganizationFinancedTransactionsAction::new();
        $invoicesAction = GetOrganizationRetainerInvoicesAction::new();
        $charges = $chargesAction->query($dto, $chargeFilters);
        $invoices = $invoicesAction->query($dto, $invoiceFilters);
        $route = ['organizationId' => $dto->organization->id];

        $transactionsPaginator = $chargesAction->paginate(clone $charges, $chargeFilters);
        $transactionsPaginator->setPath(route('organizations.reconciliation.transactions', $route))->appends($request->pagingQuery($simulated));

        $invoicesPaginator = $invoicesAction->paginate(clone $invoices, $invoiceFilters);
        $invoicesPaginator->setPath(route('organizations.reconciliation.invoices', $route))->appends($request->pagingQuery($simulated));

        return [
            'financedTransactions' => $this->paginatedResource(OrganizationFinancedTransactionResource::collection($transactionsPaginator)),
            'retainerInvoices' => $this->paginatedResource(OrganizationInvoiceResource::collection($invoicesPaginator)),
            'totals' => GetOrganizationReconciliationTotalsAction::new()->execute($charges, $invoices, $simulated),
        ];
    }

    // Whether this organisation has any simulated charge or invoice at all, whatever the filters.
    private function hasSimulatedRecords(OrganizationDTO $dto): bool
    {
        $simulatedOnly = PaymentHistoryDTO::new()->fromArray(['simulated' => true]);

        return GetOrganizationFinancedTransactionsAction::new()->query($dto, $simulatedOnly)->exists()
            || GetOrganizationRetainerInvoicesAction::new()->query($dto, $simulatedOnly)->exists();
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
