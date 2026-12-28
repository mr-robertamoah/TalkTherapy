<?php

namespace App\Actions\Transaction;

use App\Actions\Action;
use App\Enums\RefundStatusEnum;
use App\Models\Refund;
use App\Services\Paystack\PaystackClient;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Support\Facades\Log;

// SCRUM-378, moved here by SCRUM-549: asks Paystack what became of a refund (GET /refund/{id}, by Paystack's own refund
// id) and returns its response only when the answer is definite -- 'processed' (refunded) or 'failed' -- and is about
// this refund. Anything else is null: no stored id (Paystack's List Refunds has no filter by transaction, so there is
// nothing to ask by), Paystack's other refund statuses (pending, processing, needs-attention), a 404, Paystack
// unreachable, or a record that doesn't match. Never a failure guessed from an inconclusive lookup, never a success
// Paystack didn't state. Used by ProcessRefundJob (a refused retry) and AlertStuckRefundsAction (a refund stuck in
// PENDING/PROCESSING); both record the outcome through RecordRefundStatusAction.
class LookUpRefundOutcomeAction extends Action
{
    // Paystack's refund statuses that are a final answer, as ours.
    public const DEFINITE = [
        'processed' => RefundStatusEnum::success->value,
        'failed' => RefundStatusEnum::failed->value,
    ];

    public function execute(Refund $refund): ?array
    {
        if (! $refund->paystack_refund_id) {
            return null;
        }

        try {
            // SCRUM-568 (SCRUM-561 M6): by the refund's own flag -- a simulated refund is never asked of Paystack.
            $response = PaystackClient::for($refund->is_simulated)->fetchRefund($refund->paystack_refund_id);
        } catch (HttpClientException) {
            return null;
        }

        // Security L3: a status that isn't a string (an array, a number) is never a definite answer.
        $status = $response['data']['status'] ?? null;
        if (! is_string($status) || ! array_key_exists($status, self::DEFINITE)) {
            return null;
        }

        // Same rule as the payout lookup: only this refund's own record counts -- its id, the
        // original transaction's reference, and the refund's amount and currency. Anything that
        // doesn't match stays pending for someone to check by hand.
        // Each field must be a plain value before it is compared (code review): an array or object there is no match.
        $data = $response['data'];
        $id = $data['id'] ?? null;
        $amount = $data['amount'] ?? null;
        $currency = $data['currency'] ?? null;
        if (! is_scalar($id) || (string) $id !== $refund->paystack_refund_id
            || ($data['transaction_reference'] ?? null) !== $refund->transaction->reference
            || ! is_numeric($amount) || (int) $amount !== $refund->amount
            || ! is_string($currency) || strtoupper($currency) !== strtoupper((string) $refund->currency)) {
            Log::warning('A refund lookup returned a refund that does not match this one; left for manual follow-up.', [
                'refund_id' => $refund->id,
            ]);

            return null;
        }

        return $response;
    }

    // Our status for a definite response from execute().
    public static function statusOf(array $response): string
    {
        return self::DEFINITE[$response['data']['status']];
    }
}
