<?php

namespace App\Actions\Request;

use App\Actions\Action;
use App\Enums\RequestTypeEnum;
use App\Models\Request;
use App\Models\Transaction;
use App\Models\User;
use App\Support\AdminListFilters;
use App\Support\AdminRequestQueue;
use App\Support\AdminSearch;
use Illuminate\Pagination\LengthAwarePaginator;

// TT-7.7c/SCRUM-251: the admin-facing list this whole review queue hangs off of. Deliberately its
// own dedicated query, not RequestService::getRequests() -- that method's `to`/`from` scoping
// (whereTo($user)) can never surface a refund request, since its `to` is always null by design
// (TT-7.7a: any admin may respond).
class GetPendingRefundRequestsForAdminAction extends Action
{
    // SCRUM-554: 20 a page, filtered by the day it was asked (AdminListFilters, no prefix); the search is the name filter.
    // SCRUM-569 (SCRUM-561 M7): requests about real payments by default; $simulated true lists those about simulated
    // payments instead (the page's Simulated section), never the two together. A request is simulated by its payment's
    // flag (a request has none of its own); one whose payment is gone stays with the real ones.
    public function execute(?User $user, ?string $search, AdminListFilters $list, bool $simulated = false): LengthAwarePaginator
    {
        EnsureCanManageRefundRequestsAction::new()->execute($user);

        // Reviewer finding: `for` is the Transaction, but RefundRequestResource also reads the
        // TRANSACTION's own `for` (the Therapy/Session, for its `subjectName` field) -- without
        // `for.for` eager-loaded too, that was a clean +1-query-per-row N+1 on this page.
        $query = Request::query()
            ->whereType(RequestTypeEnum::refund->value)
            ->wherePending()
            ->when(
                $simulated,
                fn ($query) => $query->whereHasMorph('for', [Transaction::class], fn ($query) => $query->whereSimulated()),
                fn ($query) => $query->whereDoesntHaveMorph('for', [Transaction::class], fn ($query) => $query->whereSimulated()),
            )
            // SCRUM-390: the payer's names and username, or the payment's reference.
            ->when($search, fn ($query, $term) => $query->where(fn ($query) => $query
                ->whereHasMorph('from', [User::class], fn ($query) => AdminSearch::person($query, $term))
                ->orWhereHasMorph('for', [Transaction::class], fn ($query) => $query->whereContains('reference', $term))))
            // SCRUM-621: and whose place it was (RefundRequestResource's paidFor), deleted accounts too.
            ->with(['from', 'for.for', 'for.user' => fn ($query) => $query->withTrashed()])
            ->latest()
            ->latest('id');

        // SCRUM-587 (M3): a request involving the viewer shows only as "involved" (RefundRequestResource) -- so a search or a
        // date range never finds it by what it hides: left out before paging.
        if ($search || $list->from || $list->to) {
            $query->whereNotIn('requests.id', AdminRequestQueue::involvedIds($query->clone()->withoutEagerLoads(), $user));
        }

        return $list->paginate($list->whereDateBetween($query, 'requests.created_at'));
    }
}
