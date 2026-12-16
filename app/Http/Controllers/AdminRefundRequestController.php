<?php

namespace App\Http\Controllers;

use App\Enums\RefundStatusEnum;
use App\Http\Middleware\EnsureUserIsAdmin;
use App\Http\Resources\AdminFailedRefundResource;
use App\Http\Resources\RefundRequestResource;
use App\Models\Refund;
use App\Services\RequestService;
use App\Support\AdminListFilters;
use App\Support\AdminSearch;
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

        return Inertia::render('Admin/RefundRequests', [
            'refundRequests' => fn () => $pendingList->toProp(RefundRequestResource::collection(
                RequestService::new()->getPendingRefundRequestsForAdmin($user, $search, $pendingList)
            )),
            'failedRefunds' => fn () => $failedList->toProp(AdminFailedRefundResource::collection(
                $failedList->paginate($this->failedRefunds($search, $failedList))
            )),
            'search' => $search ?? '',
        ]);
    }

    // SCRUM-387 (review): the failed refunds too -- the admin overview counts them and links here. Nothing retries one,
    // so they are listed only, newest first. SCRUM-390: searched by the payer's names and username, or a reference --
    // the refund's own (the one its row shows) or the payment's.
    private function failedRefunds(?string $search, AdminListFilters $list): Builder
    {
        $failed = RefundStatusEnum::failed->value;
        $failures = fn ($query) => $query->where('status', $failed);

        return Refund::query()->where('status', $failed)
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
                'statusHistories' => fn ($query) => $failures($query)->latest('id'),
            ])
            ->latest('id');
    }
}
