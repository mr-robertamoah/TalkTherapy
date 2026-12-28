<?php

namespace App\Actions\Organization;

use App\Actions\Action;
use App\Enums\OrganizationInvoiceStatusEnum;
use App\Enums\RefundStatusEnum;
use App\Enums\TransactionStatusEnum;
use App\Models\OrganizationInvoice;
use App\Models\Refund;
use App\Models\Transaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

// SCRUM-533: the reconciliation page's totals for the filters in force, one entry per currency (amounts in minor units
// are never added across currencies). It takes the two lists' own filtered queries (their actions' query(), which have
// already checked the viewer is this organisation's admin), so a total always covers exactly the rows the page lists,
// across every page -- by aggregate queries, never by loading rows.
//
// Only money that moved counts: paid pay-per-use charges, settled retainer invoices, and the refunds that went through
// OF THOSE SAME ROWS -- each refund subquery is built from the same paid/settled query as the sum it reduces. A refund
// counts by its charge's (or invoice's) date, not its own: a charge in October refunded in November reduces October.
// A failed, abandoned or still-pending charge, and an open or failed invoice, add nothing. A charge or invoice that also
// covers counsellors other than the one filtered by counts in full -- it's what the card was charged.
//
// SCRUM-566 (SCRUM-561 M4): real totals count real rows only, whatever the queries given hold; the page's simulated
// section asks for its own ($simulated), which never moved money.
class GetOrganizationReconciliationTotalsAction extends Action
{
    /**
     * @param  Builder  $charges  GetOrganizationFinancedTransactionsAction::query()
     * @param  Builder  $invoices  GetOrganizationRetainerInvoicesAction::query()
     * @param  bool  $simulated  the simulated rows' totals instead of the real ones
     * @return array<int, array{currency: string, payPerUse: int, retainer: int, refunded: int, net: int}>
     */
    public function execute(Builder $charges, Builder $invoices, bool $simulated = false): array
    {
        $paidCharges = (clone $charges)->where('transactions.status', TransactionStatusEnum::success->value)->whereSimulation($simulated);
        $settledInvoices = (clone $invoices)->where('organization_invoices.status', OrganizationInvoiceStatusEnum::settled->value)->whereSimulation($simulated);

        $payPerUse = $this->sumByCurrency(clone $paidCharges, 'transactions');
        $retainer = $this->sumByCurrency(clone $settledInvoices, 'organization_invoices');

        $refunded = $this->sumByCurrency(
            Refund::query()
                ->where('refunds.status', RefundStatusEnum::success->value)
                ->where(fn (Builder $query) => $query
                    ->whereIn('refunds.transaction_id', $this->ids(clone $paidCharges, 'transactions'))
                    ->orWhereIn('refunds.transaction_id', Transaction::query()
                        ->select('transactions.id')
                        ->where('transactions.for_type', OrganizationInvoice::class)
                        ->whereIn('transactions.for_id', $this->ids(clone $settledInvoices, 'organization_invoices')))),
            'refunds',
        );
        $currencies = collect([...array_keys($payPerUse), ...array_keys($retainer), ...array_keys($refunded)])->unique()->sort()->values();

        return $currencies->map(function (string $currency) use ($payPerUse, $retainer, $refunded) {
            $totals = [
                'currency' => $currency,
                'payPerUse' => $payPerUse[$currency] ?? 0,
                'retainer' => $retainer[$currency] ?? 0,
                'refunded' => $refunded[$currency] ?? 0,
            ];

            return [...$totals, 'net' => $totals['payPerUse'] + $totals['retainer'] - $totals['refunded']];
        })->all();
    }

    /**
     * @return array<string, int>
     */
    private function sumByCurrency(Builder $query, string $table): array
    {
        return $query->toBase()
            ->reorder()
            ->selectRaw("{$table}.currency as currency, sum({$table}.amount) as total")
            ->groupBy("{$table}.currency")
            ->pluck('total', 'currency')
            ->map(fn ($total) => (int) $total)
            ->all();
    }

    private function ids(Builder $query, string $table): QueryBuilder
    {
        return $query->toBase()->reorder()->select("{$table}.id");
    }
}
