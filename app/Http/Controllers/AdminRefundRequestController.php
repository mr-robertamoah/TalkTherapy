<?php

namespace App\Http\Controllers;

use App\Enums\RefundStatusEnum;
use App\Enums\RequestTypeEnum;
use App\Http\Middleware\EnsureUserIsAdmin;
use App\Http\Resources\AdminFailedRefundResource;
use App\Http\Resources\RefundRequestResource;
use App\Models\Refund;
use App\Models\Request as RefundRequest;
use App\Models\Transaction;
use App\Models\User;
use App\Services\RequestService;
use App\Support\AdminListFilters;
use App\Support\AdminSearch;
use App\Support\SimulatedPayments;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redirect;
use Inertia\Inertia;

// TT-7.7c/SCRUM-251: mirrors AdminOrganizationBillingController's own shape exactly -- a
// dedicated page, not another Admin.vue dispatch-table tab (see Payouts.vue's own top comment).
// Approve/reject themselves are NOT handled here -- the page's own action buttons post directly
// to the existing generic `requests.respond` endpoint (admin-authorized by
// EnsureUserCanRespondToRequestAction, refunds being an admin queue type), mirroring
// RequestQueueSection.vue's identical precedent. This controller only serves the read-side list.
//
// SCRUM-554: both lists are paged, 20 at a time, and filtered by a date range (AdminListFilters): the requests waiting
// (no prefix: page, from, to -- the day it was asked) and the failed refunds (failed_page, failed_from, failed_to -- the
// day it failed). The page's search (`search`, the payer's names or a reference) applies to both, as before, and is
// their name filter too. Each list is a closure, so a partial reload of one computes only that one.
//
// SCRUM-569 (SCRUM-561 M7): both lists are about real payments only. Refunds of simulated payments have their own
// "Simulated" section with the same two lists (sim_*, sim_failed_*: requests waiting, failed refunds), shown while
// payments are simulated or once there is any (the two simulated props are null otherwise); a real server never shows it.
class AdminRefundRequestController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        if (is_null($user) || $user->isNotAdmin()) {
            return Redirect::route('home')->with('message', EnsureUserIsAdmin::MESSAGE);
        }

        $search = AdminSearch::term($request);
        $pendingList = AdminListFilters::fromRequest($request);
        $failedList = AdminListFilters::fromRequest($request, 'failed');
        $simulatedPendingList = AdminListFilters::fromRequest($request, 'sim');
        $simulatedFailedList = AdminListFilters::fromRequest($request, 'sim_failed');
        // Worked out once, and only when a prop needs it; the simulated lists are null when the section isn't shown.
        $shown = null;
        $showSimulated = function () use (&$shown): bool {
            return $shown ??= SimulatedPayments::adminSectionShown(
                Refund::query()->whereSimulated(),
                RefundRequest::query()->whereType(RequestTypeEnum::refund->value)->whereHasMorph('for', [Transaction::class], fn ($query) => $query->whereSimulated()),
            );
        };

        return Inertia::render('Admin/RefundRequests', [
            'refundRequests' => fn () => $pendingList->toProp(RefundRequestResource::collection(
                RequestService::new()->getPendingRefundRequestsForAdmin($user, $search, $pendingList)
            )),
            'failedRefunds' => fn () => $failedList->toProp(AdminFailedRefundResource::collection(
                $failedList->paginate($this->failedRefunds($user, $search, $failedList))
            )),
            'simulatedRefundRequests' => fn () => $showSimulated() ? $simulatedPendingList->toProp(RefundRequestResource::collection(
                RequestService::new()->getPendingRefundRequestsForAdmin($user, $search, $simulatedPendingList, simulated: true)
            )) : null,
            'simulatedFailedRefunds' => fn () => $showSimulated() ? $simulatedFailedList->toProp(AdminFailedRefundResource::collection(
                $simulatedFailedList->paginate($this->failedRefunds($user, $search, $simulatedFailedList, simulated: true))
            )) : null,
            'search' => $search ?? '',
        ]);
    }

    // SCRUM-387 (review): the failed refunds too -- the admin overview counts them and links here. Nothing retries one,
    // so they are listed only, newest first. SCRUM-390: searched by the payer's names and username, or a reference --
    // the refund's own (the one its row shows) or the payment's.
    // SCRUM-569: real refunds, or ($simulated) simulated ones.
    // SCRUM-589: a refund involving the viewer (Refund::involvesAdmin -- their own, a ward's, or of a payment for care they
    // aren't overseeing) shows only as "involved" (AdminFailedRefundResource); a search or a date range never finds it by
    // what it hides, so it is left out before paging, as the refund requests above (GetPendingRefundRequestsForAdminAction).
    private function failedRefunds(User $viewer, ?string $search, AdminListFilters $list, bool $simulated = false): Builder
    {
        $query = $this->failedRefundsQuery($search, $list, $simulated);

        if ($search || $list->from || $list->to) {
            $involved = (clone $query)->reorder()->withoutEagerLoads()->with('transaction.for')->get()
                ->filter(fn (Refund $refund) => $refund->involvesAdmin($viewer))
                ->modelKeys();
            $query->whereKeyNot($involved);
        }

        return $query;
    }

    private function failedRefundsQuery(?string $search, AdminListFilters $list, bool $simulated): Builder
    {
        $failed = RefundStatusEnum::failed->value;
        $failures = fn ($query) => $query->where('status', $failed);

        return Refund::query()->whereSimulation($simulated)->where('status', $failed)
            ->when($search, fn ($query, $term) => $query->where(fn ($query) => $query
                ->whereHas('requestedBy', fn ($query) => AdminSearch::person($query, $term))
                ->orWhere(fn ($query) => $query->whereContains('refunds.reference', $term))
                ->orWhereHas('transaction', fn ($query) => $query->whereContains('reference', $term))))
            // The day it failed, as the row shows it: its failed status change, or (with none recorded) its last update. A
            // refund that failed more than once matches on any of its failures, so it can match on an earlier one than
            // the latest its row shows (rare: a failed refund is not retried).
            ->when($list->from || $list->to, fn ($query) => $query->where(fn ($query) => $query
                ->whereHas('statusHistories', fn ($query) => $list->whereDateBetween($failures($query), 'created_at'))
                ->orWhere(fn ($query) => $list->whereDateBetween($query->whereDoesntHave('statusHistories', $failures), 'refunds.updated_at'))))
            ->with([
                'requestedBy',
                'transaction.for',
                // SCRUM-621: whose place it was (AdminFailedRefundResource's paidFor), deleted accounts too.
                'transaction.user' => fn ($query) => $query->withTrashed(),
                'statusHistories' => fn ($query) => $failures($query)->latest('id'),
            ])
            ->latest('id');
    }
}
