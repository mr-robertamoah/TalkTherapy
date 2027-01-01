<?php

namespace App\Enums;

use App\Traits\EnumTrait;

// SCRUM-533: the reconciliation page's one status filter, for both of its lists. A pay-per-use charge
// (TransactionStatusEnum) and a retainer invoice (OrganizationInvoiceStatusEnum) have different statuses, so each code
// says which of each list's own statuses it covers.
enum OrganizationReconciliationStatusEnum: string
{
    use EnumTrait;

    // Money taken: a paid charge, a settled invoice.
    case paid = 'paid';
    // Not finished yet: a charge still going through; an invoice still collecting sessions or being charged.
    case inProgress = 'in_progress';
    // Nothing taken: a charge that failed or was never completed (or was refunded because the price changed); an invoice
    // whose charge failed.
    case failed = 'failed';

    /**
     * @return array<int, string>
     */
    public function transactionStatuses(): array
    {
        return match ($this) {
            self::paid => [TransactionStatusEnum::success->value],
            self::inProgress => [TransactionStatusEnum::pending->value],
            // SCRUM-612: a charge refused because the price changed is refunded in full -- nothing kept.
            self::failed => [TransactionStatusEnum::failed->value, TransactionStatusEnum::abandoned->value, TransactionStatusEnum::priceChanged->value, TransactionStatusEnum::alreadyPaid->value],
        };
    }

    /**
     * @return array<int, string>
     */
    public function invoiceStatuses(): array
    {
        return match ($this) {
            self::paid => [OrganizationInvoiceStatusEnum::settled->value],
            self::inProgress => [OrganizationInvoiceStatusEnum::open->value, OrganizationInvoiceStatusEnum::pending->value],
            self::failed => [OrganizationInvoiceStatusEnum::failed->value],
        };
    }
}
