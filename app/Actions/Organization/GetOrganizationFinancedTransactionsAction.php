<?php

namespace App\Actions\Organization;

use App\Actions\Action;
use App\Actions\PaymentHistory\ApplyPaymentHistoryFiltersAction;
use App\Actions\Transaction\LoadTransactionSubjectsAction;
use App\DTOs\OrganizationDTO;
use App\DTOs\PaymentHistoryDTO;
use App\Enums\TransactionStatusEnum;
use App\Models\OrganizationInvoice;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Support\OrganizationReconciliationMemberLabel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;

// TT-7.3b-j/SCRUM-241: mirrors GetOrganizationMembersAction/GetOrganizationCounsellorsAction's own
// org-scoped-list shape (TT-6.6a) -- the pay-per-use half of the org-admin reconciliation view.
// `organization_id` is only ever set on a Transaction that either financed a Therapy/Session/
// GroupTherapy payment on a member's behalf, or settled a retainer invoice (Transaction's own
// header comment) -- excluding `for_type = OrganizationInvoice` here is what keeps this list to
// the former only; retainer settlements are a separate section (GetOrganizationRetainerInvoicesAction),
// never mixed into the same table.
//
// SCRUM-529: the organisation's view of payment history -- takes the shared filters (date range, status, currency,
// page size; ApplyPaymentHistoryFiltersAction), attaches each row's refunds, and checks the viewer is this
// organisation's admin itself rather than trusting every caller to have done so.
//
// SCRUM-533: query() is the filtered rows alone (unordered, unpaged), so the reconciliation page's totals and CSV export
// read exactly what the page lists; and a counsellor filter (PaymentHistoryDTO::$counsellorId) -- the rows that name
// that counsellor, by the same rule as the row's own counsellor column (the therapy's counsellor, directly or through a
// session, or a counsellor an earning went to).
class GetOrganizationFinancedTransactionsAction extends Action
{
    public function execute(OrganizationDTO $dto, ?PaymentHistoryDTO $filters = null): LengthAwarePaginator
    {
        return $this->paginate($this->query($dto, $filters), $filters);
    }

    // A page of an already-built query() -- so the page can reuse one query for its list and its totals.
    public function paginate(Builder $query, ?PaymentHistoryDTO $filters): LengthAwarePaginator
    {
        $paginator = ApplyPaymentHistoryFiltersAction::new()->paginate($query, $filters);

        // The subject label's Session -> Therapy -> counsellor chain, loaded per page rather than per row (SCRUM-241
        // reviewer finding: a confirmed N+1 without it).
        LoadTransactionSubjectsAction::new()->execute($paginator->getCollection());
        // SCRUM-535: which members consented to be named on these rows -- per page, never per row.
        OrganizationReconciliationMemberLabel::loadForCharges($paginator->getCollection());

        return $paginator;
    }

    // SCRUM-533: every row the filters match, in the page's order, up to $limit (the CSV export).
    public function all(OrganizationDTO $dto, ?PaymentHistoryDTO $filters, int $limit): Collection
    {
        $transactions = ApplyPaymentHistoryFiltersAction::new()->order($this->query($dto, $filters))->limit($limit)->get();

        LoadTransactionSubjectsAction::new()->execute($transactions);
        OrganizationReconciliationMemberLabel::loadForCharges($transactions);

        return $transactions;
    }

    public function query(OrganizationDTO $dto, ?PaymentHistoryDTO $filters = null): Builder
    {
        EnsureUserIsOrganizationAdminAction::new()->execute($dto);

        $query = Transaction::query()
            ->where('transactions.organization_id', $dto->organization->id)
            ->where('transactions.for_type', '!=', OrganizationInvoice::class)
            // SCRUM-566: real and simulated rows are listed (and totalled) apart.
            ->when(! is_null($filters?->simulated), fn (Builder $query) => $query->whereSimulation($filters->simulated))
            ->with([
                'earnings.payout',
                'earnings.counsellor',
                'refunds' => fn ($query) => $query->latest('id'),
            ])
            ->when($filters?->counsellorId, fn (Builder $query, int $counsellorId) => $query->where(
                fn (Builder $query) => $query
                    ->whereHas('earnings', fn (Builder $earnings) => $earnings->where('counsellor_id', $counsellorId))
                    ->orWhere(fn (Builder $query) => $query
                        ->where('transactions.for_type', Therapy::class)
                        ->whereIn('transactions.for_id', $this->therapiesOf($counsellorId)))
                    ->orWhere(fn (Builder $query) => $query
                        ->where('transactions.for_type', Session::class)
                        ->whereIn('transactions.for_id', Session::withTrashed()->select('id')
                            ->where('for_type', Therapy::class)
                            ->whereIn('for_id', $this->therapiesOf($counsellorId))))
            ));

        return ApplyPaymentHistoryFiltersAction::new()->filter($query, $filters, TransactionStatusEnum::values());
    }

    private function therapiesOf(int $counsellorId): Builder
    {
        return Therapy::withTrashed()->select('id')->where('counsellor_id', $counsellorId);
    }
}
