<?php

namespace App\Support;

// SCRUM-533: the reconciliation page's words and figures as the server writes them -- for its CSV export and a settled
// invoice's PDF -- from the rows the page itself receives. Statuses map to the same codes, and so the same lang lines,
// as resources/js/Support/organizationStatus.js (tests/js/organizationStatus.test.mjs checks the maps stay equal).
class OrganizationReconciliationFormat
{
    // A pay-per-use charge (TransactionStatusEnum) -> organizationStatus.js TRANSACTION_STATUS_CODES.
    public const TRANSACTION_STATUS = ['PENDING' => 'pending', 'SUCCESS' => 'paid', 'FAILED' => 'failed', 'ABANDONED' => 'abandoned', 'PRICE_CHANGED' => 'price_changed', 'ALREADY_PAID' => 'already_paid'];

    // The counsellors' payout for a charge (CounsellorPayoutStatusEnum, or MIXED) -> PAYOUT_STATUS_CODES.
    public const PAYOUT_STATUS = ['PENDING' => 'starting', 'PROCESSING' => 'in_progress', 'SUCCEEDED' => 'paid_out', 'FAILED' => 'failed', 'MIXED' => 'partly'];

    // A retainer invoice (OrganizationInvoiceStatusEnum) -> INVOICE_STATUS_CODES.
    public const INVOICE_STATUS = ['OPEN' => 'open', 'PENDING' => 'charging', 'SETTLED' => 'paid', 'FAILED' => 'failed'];

    private const REFUND_STATUSES = ['PENDING', 'PROCESSING', 'SUCCESS', 'FAILED'];

    public static function transactionStatus(?string $status): string
    {
        return self::status('transaction', self::TRANSACTION_STATUS, $status);
    }

    public static function invoiceStatus(?string $status): string
    {
        return self::status('invoice', self::INVOICE_STATUS, $status);
    }

    // No payout yet (null) is "Not paid out yet", as on the page.
    public static function payoutStatus(?string $status): string
    {
        return is_null($status)
            ? __('organizations.reconciliation.payout.not_paid_out')
            : self::status('payout', self::PAYOUT_STATUS, $status);
    }

    // The refunds column's words, as the page shows them (ReconciliationRefunds.vue): each refund's status and amount,
    // then what ReconcileOrgFinancedRefundAction did (the counsellors' shares reversed, or not reversible automatically).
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

    // Minor units as the page shows money: "GHS 50.00"; "--" for none.
    public static function money(?int $minor, ?string $currency): string
    {
        return Money::formatOrNone($minor, $currency);
    }

    // A timestamp or date as the day it falls on, Y-m-d. Timestamps are serialised in UTC, so this is the UTC day --
    // the page shows the viewer's local day, which can differ near midnight.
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
        return __('payments.refund.'.(in_array($status, self::REFUND_STATUSES, true) ? $status : 'unknown'));
    }
}
