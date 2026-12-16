<?php

namespace App\Actions\Request;

use App\Actions\Action;
use App\Enums\RequestTypeEnum;
use App\Models\Request;
use App\Models\Transaction;
use App\Models\User;
use App\Support\AdminListFilters;
use App\Support\AdminSearch;
use Illuminate\Pagination\LengthAwarePaginator;

// TT-7.7c/SCRUM-251: the admin-facing list this whole review queue hangs off of. Deliberately its
// own dedicated query, not RequestService::getRequests() -- that method's `to`/`from` scoping
// (whereTo($user)) can never surface a refund request, since its `to` is always null by design
// (TT-7.7a: any admin may respond).
class GetPendingRefundRequestsForAdminAction extends Action
{
    // SCRUM-554: 20 a page, filtered by the day it was asked (AdminListFilters, no prefix); the search is the name filter.
    public function execute(?User $user, ?string $search, AdminListFilters $list): LengthAwarePaginator
    {
        EnsureCanManageRefundRequestsAction::new()->execute($user);

        // Reviewer finding: `for` is the Transaction, but RefundRequestResource also reads the
        // TRANSACTION's own `for` (the Therapy/Session, for its `subjectName` field) -- without
        // `for.for` eager-loaded too, that was a clean +1-query-per-row N+1 on this page.
        $query = Request::query()
            ->whereType(RequestTypeEnum::refund->value)
            ->wherePending()
            // SCRUM-390: the payer's names and username, or the payment's reference.
            ->when($search, fn ($query, $term) => $query->where(fn ($query) => $query
                ->whereHasMorph('from', [User::class], fn ($query) => AdminSearch::person($query, $term))
                ->orWhereHasMorph('for', [Transaction::class], fn ($query) => $query->whereContains('reference', $term))))
            ->with(['from', 'for.for'])
            ->latest()
            ->latest('id');

        return $list->paginate($list->whereDateBetween($query, 'requests.created_at'));
    }
}
