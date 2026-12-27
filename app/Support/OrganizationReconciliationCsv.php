<?php

namespace App\Support;

use App\Enums\OrganizationInvoiceStatusEnum;
use App\Support\OrganizationReconciliationFormat as Format;

// SCRUM-533: the reconciliation page's two lists as CSV. Built ONLY from the rows the page itself receives (the
// resources' JSON -- OrganizationFinancedTransactionResource, OrganizationInvoiceResource), and only from the fields
// its tables show, in the same order, under the same column names (the same lang lines as Organization/
// Reconciliation.vue) -- so an export never carries more than the page. Money is in major units with a Currency
// column (a spreadsheet can add it up); statuses are the words the page shows (OrganizationReconciliationFormat).
// Dates are the UTC day (OrganizationReconciliationFormat::day). Written by App\Support\Csv, which guards every cell
// against formula injection.
//
// SCRUM-566 (SCRUM-561): records made while payments were simulated follow the real ones in their own labelled section.
class OrganizationReconciliationCsv
{
    public const SECTION_CHARGES = 'charges';

    public const SECTION_INVOICES = 'invoices';

    // The charges table's columns (Reconciliation.vue's transactionColumns), plus the two its cells show inside
    // others: the waived fee (the fee cell's badge) and the currency (in every amount).
    public const CHARGE_COLUMNS = [
        'date' => 'organizations.reconciliation.column_date',
        'member' => 'organizations.reconciliation.column_member',
        'engagement' => 'organizations.reconciliation.column_engagement',
        'counsellor' => 'organizations.reconciliation.column_counsellor',
        'total' => 'organizations.reconciliation.column_total',
        'share' => 'organizations.reconciliation.column_share',
        'fee' => 'organizations.reconciliation.column_fee',
        'waived' => 'organizations.reconciliation.waived',
        'refunds' => 'organizations.reconciliation.column_refunds',
        'payout' => 'organizations.reconciliation.column_payout',
        'status' => 'organizations.reconciliation.column_status',
        'currency' => 'organizations.reconciliation.column_currency',
    ];

    // The invoices table's columns, then its sessions' (each invoice's lines, shown under it on the page): an
    // invoice's own row, followed by a row per line with the line's columns filled and the period repeated.
    public const INVOICE_COLUMNS = [
        'period' => 'organizations.reconciliation.column_period',
        'members' => 'organizations.reconciliation.column_members',
        'amount' => 'organizations.reconciliation.column_amount',
        'refunds' => 'organizations.reconciliation.column_refunds',
        'status' => 'organizations.reconciliation.column_status',
        'session' => 'organizations.reconciliation.line_session',
        'counsellor' => 'organizations.reconciliation.column_counsellor',
        'net' => 'organizations.reconciliation.line_net',
        'fee' => 'organizations.reconciliation.line_fee',
        'waived' => 'organizations.reconciliation.waived',
        'currency' => 'organizations.reconciliation.column_currency',
    ];

    /**
     * @param  array<int, array<string, mixed>>  $rows  OrganizationFinancedTransactionResource rows, as the page gets them
     * @param  array<int, array<string, mixed>>  $simulatedRows  the same, made while payments were simulated
     */
    public static function charges(array $rows, array $simulatedRows = []): string
    {
        $toLines = fn (array $rows) => array_map(fn (array $row) => [
            'date' => Format::day($row['createdAt'] ?? null),
            'engagement' => $row['subjectLabel'] ?? '',
            'member' => $row['memberLabel'] ?? '',
            'counsellor' => $row['counsellorName'] ?? '',
            'total' => Csv::minorToMajor($row['amount'] ?? null),
            'share' => Csv::minorToMajor($row['counsellorShare'] ?? null),
            'fee' => Csv::minorToMajor($row['platformFee'] ?? null),
            'waived' => ($row['feeWaived'] ?? false) ? Csv::minorToMajor($row['waivedFeeAmount'] ?? null) : '',
            'refunds' => Format::refunds($row['refunds'] ?? [], $row['refundOutcome'] ?? null, $row['currency'] ?? null),
            'payout' => Format::payoutStatus($row['payoutStatus'] ?? null),
            'status' => Format::transactionStatus($row['status'] ?? null),
            'currency' => $row['currency'] ?? '',
        ], $rows);

        return self::write(self::CHARGE_COLUMNS, [...$toLines($rows), ...self::simulatedSection('date', $toLines($simulatedRows))]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows  OrganizationInvoiceResource rows, as the page gets them
     * @param  array<int, array<string, mixed>>  $simulatedRows  the same, made while payments were simulated
     */
    public static function invoices(array $rows, array $simulatedRows = []): string
    {
        return self::write(self::INVOICE_COLUMNS, [...self::invoiceLines($rows), ...self::simulatedSection('period', self::invoiceLines($simulatedRows))]);
    }

    // SCRUM-566 (SCRUM-561): simulated rows come after the real ones, under a blank row and a label row of their own
    // (in the first column), so they are never read -- or added up -- as real money. Nothing when there are none.
    private static function simulatedSection(string $firstColumn, array $lines): array
    {
        return $lines === [] ? [] : [[], [$firstColumn => __('organizations.reconciliation.simulated.csv_section')], ...$lines];
    }

    private static function invoiceLines(array $rows): array
    {
        $lines = [];

        foreach ($rows as $invoice) {
            $period = Format::period($invoice);

            $lines[] = [
                'period' => $period,
                'members' => $invoice['memberLabel'] ?? '',
                'amount' => self::invoiceAmount($invoice),
                'refunds' => Format::refunds($invoice['refunds'] ?? [], $invoice['refundOutcome'] ?? null, $invoice['currency'] ?? null),
                // SCRUM-566: as on the page, a settled simulated invoice was never paid.
                'status' => ($invoice['isSimulated'] ?? false) && ($invoice['status'] ?? null) === OrganizationInvoiceStatusEnum::settled->value
                    ? __('organizations.reconciliation.simulated.nothing_to_pay')
                    : Format::invoiceStatus($invoice['status'] ?? null),
                'currency' => $invoice['currency'] ?? '',
            ];

            foreach ($invoice['lines'] ?? [] as $line) {
                $lines[] = [
                    'period' => $period,
                    'members' => $line['memberLabel'] ?? '',
                    'session' => $line['sessionLabel'] ?? '',
                    'counsellor' => $line['counsellorName'] ?? '',
                    'net' => Csv::minorToMajor($line['netAmount'] ?? null),
                    'fee' => Csv::minorToMajor($line['feeAmount'] ?? null),
                    'waived' => ($line['feeWaived'] ?? false) ? Csv::minorToMajor($line['waivedFeeAmount'] ?? null) : '',
                    'currency' => $line['currency'] ?? '',
                ];
            }
        }

        return $lines;
    }

    // As the page: the invoice's amount, or -- still open, no amount yet -- what has accrued, marked "(so far)".
    private static function invoiceAmount(array $invoice): string
    {
        if (! is_null($invoice['amount'] ?? null)) {
            return Csv::minorToMajor($invoice['amount']);
        }

        $accrued = Csv::minorToMajor($invoice['accruedAmount'] ?? null);

        return $accrued === '' ? '' : $accrued.' '.__('organizations.reconciliation.accrued_so_far');
    }

    /**
     * @param  array<string, string>  $columns
     * @param  array<int, array<string, string>>  $rows
     */
    private static function write(array $columns, array $rows): string
    {
        return Csv::write(
            array_map(fn (string $key) => __($key), array_values($columns)),
            array_map(fn (array $row) => array_map(fn (string $column) => $row[$column] ?? '', array_keys($columns)), $rows),
        );
    }
}
