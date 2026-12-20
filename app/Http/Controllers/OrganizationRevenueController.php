<?php

namespace App\Http\Controllers;

use App\Actions\Organization\GetOrganizationEarningHistoryAction;
use App\Actions\Organization\GetOrganizationRevenueSummaryAction;
use App\DTOs\OrganizationDTO;
use App\Http\Requests\OrganizationRevenueRequest;
use App\Http\Resources\OrganizationRevenueEarningResource;
use App\Http\Resources\OrganizationRevenuePayoutResource;
use App\Models\Organization;
use Illuminate\Support\Facades\Redirect;
use Inertia\Inertia;
use Throwable;

// SCRUM-546 (P8-6): a provider organisation's revenue page -- what its revenue share has earned, where that money is,
// and its payouts -- for its owners and admins (every action checks; the routes are a 404 until
// PAYMENTS_ORGANIZATION_REVENUE_SHARE_ENABLED is on). Linked from the dashboard's Payouts section. Read-only: withdrawing
// stays on the dashboard. One list at a time (`?kind=earnings|payouts`), 20 a page, numbered pages in the URL.
// Refusals go home with the alert, as the reconciliation page's do.
class OrganizationRevenueController extends Controller
{
    public function index(OrganizationRevenueRequest $request)
    {
        try {
            $dto = OrganizationDTO::new()->fromArray([
                'user' => $request->user(),
                'organization' => Organization::find($request->route('organizationId')),
            ]);
            $kind = $request->kind();
            $filters = $request->filters();
            $history = GetOrganizationEarningHistoryAction::new();

            $rows = $history->execute($dto, $request->historyFilters())->appends($request->linkQuery());
            $resource = $kind === GetOrganizationEarningHistoryAction::KIND_PAYOUTS
                ? OrganizationRevenuePayoutResource::collection($rows)
                : OrganizationRevenueEarningResource::collection($rows);

            return Inertia::render('Organization/Revenue', [
                'organization' => ['id' => $dto->organization->id, 'name' => $dto->organization->name],
                'kind' => $kind,
                'rows' => $resource->response()->getData(true),
                'filters' => (object) $filters,
                'statuses' => GetOrganizationEarningHistoryAction::statuses($kind),
                'counsellors' => $history->counsellors($dto),
                'summary' => GetOrganizationRevenueSummaryAction::new()->execute($dto),
            ]);
        } catch (Throwable $th) {
            return Redirect::route('home')->withErrors(['alert' => $this->messageFor($th, $this->statusFor($th))]);
        }
    }
}
