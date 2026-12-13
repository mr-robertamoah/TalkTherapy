<?php

namespace App\Actions\Organization;

use App\Actions\Action;
use App\Actions\PaymentHistory\ApplyPaymentHistoryFiltersAction;
use App\Actions\Transaction\LoadTransactionSubjectsAction;
use App\DTOs\OrganizationDTO;
use App\DTOs\PaymentHistoryDTO;
use App\Enums\TransactionStatusEnum;
use App\Models\OrganizationInvoice;
use App\Models\Transaction;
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
class GetOrganizationFinancedTransactionsAction extends Action
{
    public function execute(OrganizationDTO $dto, ?PaymentHistoryDTO $filters = null): LengthAwarePaginator
    {
        EnsureUserIsOrganizationAdminAction::new()->execute($dto);

        $query = Transaction::query()
            ->where('organization_id', $dto->organization->id)
            ->where('for_type', '!=', OrganizationInvoice::class)
            ->with([
                'earnings.payout',
                'earnings.counsellor',
                'refunds' => fn ($query) => $query->latest('id'),
            ]);

        $paginator = ApplyPaymentHistoryFiltersAction::new()->execute($query, $filters, TransactionStatusEnum::values());

        // The subject label's Session -> Therapy -> counsellor chain, loaded per page rather than per row (SCRUM-241
        // reviewer finding: a confirmed N+1 without it).
        LoadTransactionSubjectsAction::new()->execute($paginator->getCollection());

        return $paginator;
    }
}
