<?php

namespace App\Support;

// SCRUM-533: the reconciliation page's two lists as CSV. Built ONLY from the rows the page itself receives (the
// resources' JSON -- OrganizationFinancedTransactionResource, OrganizationInvoiceResource), and only from the fields
// its tables show, in the same order, under the same column names (the same lang lines as Organization/
// Reconciliation.vue) -- so an export never carries more than the page. Money is in major units with a Currency
// column (a spreadsheet can add it up); statuses are the words the page shows (Support/organizationStatus.js codes).
//
// Every cell goes through cell(): a value a spreadsheet would run as a formula (=, +, -, @, tab, carriage return
// first) is prefixed with an apostrophe (OWASP's CSV injection advice). A counsellor's name is the only free text a
// row can carry; the guard covers every cell anyway.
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

    private const TRANSACTION_STATUS = ['PENDING' => 'pending', 'SUCCESS' => 'paid', 'FAILED' => 'failed', 'ABANDONED' => 'abandoned'];

    private const PAYOUT_STATUS = ['PENDING' => 'starting', 'PROCESSING' => 'in_progress', 'SUCCEEDED' => 'paid_out', 'FAILED' => 'failed', 'MIXED' => 'partly'];

    private const INVOICE_STATUS = ['OPEN' => 'open', 'PENDING' => 'charging', 'SETTLED' => 'paid', 'FAILED' => 'failed'];

    /**
     * @param  array<int, array<string, mixed>>  $rows  OrganizationFinancedTransactionResource rows, as the page gets them
     */
    public static function charges(array $rows): string
    {
        return self::write(self::CHARGE_COLUMNS, array_map(fn (array $row) => [
            'date' => self::day($row['createdAt'] ?? null),
            'engagement' => $row['subjectLabel'] ?? '',
            'member' => $row['memberLabel'] ?? '',
            'counsellor' => $row['counsellorName'] ?? '',
            'total' => self::amount($row['amount'] ?? null),
            'share' => self::amount($row['counsellorShare'] ?? null),
            'fee' => self::amount($row['platformFee'] ?? null),
            'waived' => ($row['feeWaived'] ?? false) ? self::amount($row['waivedFeeAmount'] ?? null) : '',
            'refunds' => self::refunds($row['refunds'] ?? [], $row['refundOutcome'] ?? null, $row['currency'] ?? null),
            'payout' => __('organizations.reconciliation.payout.'.(is_null($row['payoutStatus'] ?? null) ? 'not_paid_out' : (self::PAYOUT_STATUS[$row['payoutStatus']] ?? 'unknown'))),
            'status' => self::status('transaction', self::TRANSACTION_STATUS, $row['status'] ?? null),
            'currency' => $row['currency'] ?? '',
        ], $rows));
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows  OrganizationInvoiceResource rows, as the page gets them
     */
    public static function invoices(array $rows): string
    {
        $lines = [];

        foreach ($rows as $invoice) {
            $period = self::period($invoice);

            $lines[] = [
                'period' => $period,
                'members' => $invoice['memberLabel'] ?? '',
                'amount' => self::amount($invoice['amount'] ?? $invoice['accruedAmount'] ?? null),
                'refunds' => self::refunds($invoice['refunds'] ?? [], $invoice['refundOutcome'] ?? null, $invoice['currency'] ?? null),
                'status' => self::status('invoice', self::INVOICE_STATUS, $invoice['status'] ?? null),
                'currency' => $invoice['currency'] ?? '',
            ];

            foreach ($invoice['lines'] ?? [] as $line) {
                $lines[] = [
                    'period' => $period,
                    'members' => $line['memberLabel'] ?? '',
                    'session' => $line['sessionLabel'] ?? '',
                    'counsellor' => $line['counsellorName'] ?? '',
                    'net' => self::amount($line['netAmount'] ?? null),
                    'fee' => self::amount($line['feeAmount'] ?? null),
                    'waived' => ($line['feeWaived'] ?? false) ? self::amount($line['waivedFeeAmount'] ?? null) : '',
                    'currency' => $line['currency'] ?? '',
                ];
            }
        }

        return self::write(self::INVOICE_COLUMNS, $lines);
    }

    // A cell a spreadsheet won't run: anything starting like a formula gets a leading apostrophe.
    public static function cell(mixed $value): string
    {
        $value = (string) ($value ?? '');

        return $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }

    // The refunds column's words, as the page shows them: each refund's status and amount, then what
    // ReconcileOrgFinancedRefundAction did (the counsellors' shares reversed, or manual follow-up needed).
    public static function refunds(array $refunds, ?array $outcome, ?string $currency): string
    {
        $parts = array_map(fn (array $refund) => is_null($refund['amount'] ?? null)
            ? self::refundStatus($refund['status'] ?? null)
            : __('payments.refund.with_amount', [
                'status' => self::refundStatus($refund['status'] ?? null),
                'amount' => self::money($refund['amount'], $refund['currency'] ?? $currency),
            ]), $refunds);

        if (! is_null($outcome['reversedAmount'] ?? null)) {
            $parts[] = __('organizations.reconciliation.refund_outcome.reversed', ['amount' => self::money($outcome['reversedAmount'], $currency)]);
        }

        if ($outcome['needsManualReview'] ?? false) {
            $parts[] = __('organizations.reconciliation.refund_outcome.needs_review');
        }

        return implode('; ', $parts);
    }

    // Minor units as the page shows money: "GHS 50.00".
    public static function money(?int $minor, ?string $currency): string
    {
        return is_null($minor) || ! $currency ? '--' : $currency.' '.self::amount($minor);
    }

    private static function amount(mixed $minor): string
    {
        return is_null($minor) ? '' : number_format(((int) $minor) / 100, 2, '.', '');
    }

    // A timestamp or date as the day it falls on (Y-m-d, as serialised: UTC).
    public static function day(?string $timestamp): string
    {
        return $timestamp ? substr($timestamp, 0, 10) : '';
    }

    // An invoice's period, "2026-10-01 – 2026-10-31".
    public static function period(array $invoice): string
    {
        return __('organizations.reconciliation.period', ['start' => self::day($invoice['periodStart'] ?? null), 'end' => self::day($invoice['periodEnd'] ?? null)]);
    }

    private static function status(string $group, array $codes, ?string $status): string
    {
        $code = $codes[$status] ?? null;

        return __($code ? "organizations.reconciliation.{$group}.{$code}" : 'organizations.reconciliation.unknown');
    }

    private static function refundStatus(?string $status): string
    {
        return __('payments.refund.'.(in_array($status, ['PENDING', 'PROCESSING', 'SUCCESS', 'FAILED'], true) ? $status : 'unknown'));
    }

    /**
     * @param  array<string, string>  $columns
     * @param  array<int, array<string, string>>  $rows
     */
    private static function write(array $columns, array $rows): string
    {
        $handle = fopen('php://temp', 'r+');
        // A byte-order mark, so a spreadsheet reads the file as UTF-8 (a counsellor's name may not be ASCII).
        fwrite($handle, "\xEF\xBB\xBF");
        fputcsv($handle, array_map(fn (string $key) => self::cell(__($key)), array_values($columns)), ',', '"', '');

        foreach ($rows as $row) {
            fputcsv($handle, array_map(fn (string $column) => self::cell($row[$column] ?? ''), array_keys($columns)), ',', '"', '');
        }

        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }
}
