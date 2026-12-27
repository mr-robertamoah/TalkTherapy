<?php

namespace App\Actions\Organization;

use App\Actions\Action;
use App\Actions\PaymentHistory\ApplyPaymentHistoryFiltersAction;
use App\DTOs\OrganizationDTO;
use App\DTOs\PaymentHistoryDTO;
use App\Enums\OrganizationInvoiceStatusEnum;
use App\Exceptions\PaymentHistoryException;
use App\Models\OrganizationInvoice;
use App\Support\OrganizationReconciliationMemberLabel;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;

// TT-7.3b-j/SCRUM-241: the retainer half of the org-admin reconciliation view -- mirrors
// GetOrganizationFinancedTransactionsAction's own org-scoped-list shape (TT-6.6a). Newest period
// first (an org cares most about its CURRENT open period's accrued balance and the most recent
// settlement outcome), unlike the transactions list above, which orders by created_at.
//
// SCRUM-533: the page's filters, and the admin check inside (as the charges list does since SCRUM-529).
// - Dates: an invoice belongs to the day its period ENDS (when it is charged), so consecutive date ranges never count
//   the same invoice twice.
// - Status: the invoice statuses a page status code covers (OrganizationReconciliationStatusEnum).
// - Counsellor: invoices with a line for that counsellor, listing only those lines.
// query() is the filtered rows alone, for the totals and the CSV export.
class GetOrganizationRetainerInvoicesAction extends Action
{
    public function execute(OrganizationDTO $dto, ?PaymentHistoryDTO $filters = null): LengthAwarePaginator
    {
        return $this->paginate($this->query($dto, $filters), $filters);
    }

    // A page of an already-built query() -- so the page can reuse one query for its list and its totals.
    public function paginate(Builder $query, ?PaymentHistoryDTO $filters): LengthAwarePaginator
    {
        $paginator = $this->ordered($query)
            ->paginate(ApplyPaymentHistoryFiltersAction::new()->perPage($filters), ['*'], 'page', $filters?->page);
        // SCRUM-535: which members consented to be named on these lines -- per page, never per row.
        OrganizationReconciliationMemberLabel::loadForInvoices($paginator->getCollection());

        return $paginator;
    }

    // SCRUM-533: every invoice the filters match, in the page's order, up to $limit (the CSV export).
    public function all(OrganizationDTO $dto, ?PaymentHistoryDTO $filters, int $limit): Collection
    {
        $invoices = $this->ordered($this->query($dto, $filters))->limit($limit)->get();
        OrganizationReconciliationMemberLabel::loadForInvoices($invoices);

        return $invoices;
    }

    // How many CSV rows these invoices make -- one per invoice and one per listed line (only the filtered
    // counsellor's, if any) -- counted before any relation is loaded, so an oversized export is refused cheaply.
    public function rowCount(OrganizationDTO $dto, ?PaymentHistoryDTO $filters): int
    {
        $invoices = $this->query($dto, $filters)
            ->setEagerLoads([])
            ->withCount(['lines' => $this->linesFor($filters?->counsellorId)])
            ->get(['organization_invoices.id']);

        return $invoices->count() + (int) $invoices->sum('lines_count');
    }

    public function query(OrganizationDTO $dto, ?PaymentHistoryDTO $filters = null): Builder
    {
        EnsureUserIsOrganizationAdminAction::new()->execute($dto);

        [$from, $to] = ApplyPaymentHistoryFiltersAction::new()->range($filters);
        $statuses = $filters?->statuses;

        if (! is_null($statuses) && array_diff($statuses, OrganizationInvoiceStatusEnum::values()) !== []) {
            throw new PaymentHistoryException('That is not a status these invoices can have.', 422);
        }

        $counsellorId = $filters?->counsellorId;

        return OrganizationInvoice::query()
            ->where('organization_invoices.organization_id', $dto->organization->id)
            // SCRUM-566: real and simulated invoices are listed (and totalled) apart.
            ->when(! is_null($filters?->simulated), fn (Builder $query) => $query->whereSimulation($filters->simulated))
            // Y-m-d strings, not datetimes: period_end is a DATE column, and a date compared with a datetime string
            // reads differently on MySQL and SQLite.
            ->when($from, fn (Builder $query) => $query->where('organization_invoices.period_end', '>=', $from->toDateString()))
            ->when($to, fn (Builder $query) => $query->where('organization_invoices.period_end', '<=', $to->toDateString()))
            ->when(! is_null($statuses), fn (Builder $query) => $query->whereIn('organization_invoices.status', $statuses))
            ->when($counsellorId, fn (Builder $query) => $query->whereHas('lines', fn (Builder $lines) => $lines->where('counsellor_id', $counsellorId)))
            ->with($this->relations($counsellorId));
    }

    // What a row needs: its lines (the filtered counsellor's only), their counsellor and session, and the
    // settlement charge(s) with their refunds and earnings (the refunds column).
    public function relations(?int $counsellorId = null): array
    {
        return [
            'lines' => fn ($query) => $this->linesFor($counsellorId)($query)->orderBy('id'),
            'lines.counsellor',
            // lines.session feeds OrganizationInvoiceLineResource's sessionLabel (its start date
            // only, never the client-authored name -- SCRUM-385). withTrashed() so a session
            // soft-deleted after settlement still shows its date.
            'lines.session' => fn ($query) => $query->withTrashed(),
            // SCRUM-533: the settlement charges' refunds and the earnings ReconcileOrgFinancedRefundAction reverses.
            // These are the whole settlement's, even under a counsellor filter: a refund isn't split by counsellor.
            'transactions.refunds' => fn ($query) => $query->latest('id'),
            'transactions.earnings',
        ];
    }

    // SCRUM-535: one invoice (the PDF) loaded as a page's rows are: relations(), then the members to name on its lines.
    public function loadRow(OrganizationInvoice $invoice): OrganizationInvoice
    {
        $invoice->load($this->relations());
        OrganizationReconciliationMemberLabel::loadForInvoices(new Collection([$invoice]));

        return $invoice;
    }

    private function linesFor(?int $counsellorId): Closure
    {
        return fn ($query) => $query->when($counsellorId, fn ($query) => $query->where('counsellor_id', $counsellorId));
    }

    private function ordered(Builder $query): Builder
    {
        return $query->orderByDesc('organization_invoices.period_start')->orderByDesc('organization_invoices.id');
    }
}
