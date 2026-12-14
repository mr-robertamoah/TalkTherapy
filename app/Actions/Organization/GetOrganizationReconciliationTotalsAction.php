<?php

namespace App\Actions\Organization;

use App\Actions\Action;
use App\DTOs\OrganizationDTO;
use App\DTOs\PaymentHistoryDTO;
use App\Enums\OrganizationInvoiceStatusEnum;
use App\Enums\RefundStatusEnum;
use App\Enums\TransactionStatusEnum;
use App\Models\OrganizationInvoice;
use App\Models\Refund;
use App\Models\Transaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

// SCRUM-533: the reconciliation page's totals for the filters in force, one entry per currency (amounts in minor units
// are never added across currencies). Built from the same filtered queries as the two lists (their actions' query()),
// so a total always covers exactly the rows the page lists, across every page -- by aggregate queries, never by loading
// rows.
//
// Only money that moved counts: paid pay-per-use charges, settled retainer invoices, and the refunds of those rows that
// went through. A failed, abandoned or still-pending charge, and an open or failed invoice, add nothing. A charge or
// invoice that also covers counsellors other than the one filtered by counts in full -- it's what the card was charged.
class GetOrganizationReconciliationTotalsAction extends Action
{
    /**
     * @return array<int, array{currency: string, payPerUse: int, retainer: int, refunded: int, net: int}>
     */
    public function execute(OrganizationDTO $dto, ?PaymentHistoryDTO $chargeFilters, ?PaymentHistoryDTO $invoiceFilters): array
    {
        $charges = GetOrganizationFinancedTransactionsAction::new()->query($dto, $chargeFilters);
        $invoices = GetOrganizationRetainerInvoicesAction::new()->query($dto, $invoiceFilters);

        $payPerUse = $this->sumByCurrency(
            (clone $charges)->where('transactions.status', TransactionStatusEnum::success->value),
            'transactions',
        );
        $retainer = $this->sumByCurrency(
            (clone $invoices)->where('organization_invoices.status', OrganizationInvoiceStatusEnum::settled->value),
            'organization_invoices',
        );

        $refunded = $this->sumByCurrency(
            Refund::query()
                ->where('refunds.status', RefundStatusEnum::success->value)
                ->where(fn (Builder $query) => $query
                    ->whereIn('refunds.transaction_id', $this->ids(clone $charges, 'transactions'))
                    ->orWhereIn('refunds.transaction_id', Transaction::query()
                        ->select('transactions.id')
                        ->where('transactions.for_type', OrganizationInvoice::class)
                        ->whereIn('transactions.for_id', $this->ids(clone $invoices, 'organization_invoices')))),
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
