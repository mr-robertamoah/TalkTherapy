<?php

namespace App\Services\Paystack;

use App\Models\Refund;
use App\Models\Transaction;
use App\Support\SimulatedPayments;
use Illuminate\Http\Client\PendingRequest;
use LogicException;

// SCRUM-561 (TT-7.12): what a simulated record gets instead of Paystack (PaystackClient::for(true)) -- no HTTP call is
// ever made. Each money flow is switched over to it by its own milestone (M2 client checkout, M3 payouts and payout
// accounts, M4 organisation billing, M6 refunds); until a method is, it throws instead of answering (the transfer
// methods: a simulated payout stops before sending, SendPaystackTransferAction).
//
// Its answers are shaped like Paystack's, so the code reading a real answer reads these unchanged. Every identifier it
// makes carries SimulatedPayments::MARKER, which the real client refuses.
//
// request() is overridden to always throw: a Paystack method added to PaystackClient later and not overridden here
// can never fall through to a real HTTP call.
class SimulatedPaystackClient extends PaystackClient
{
    // What the gateway "said" about a simulated charge (recorded on its status history).
    public const GATEWAY_RESPONSE = 'Simulated: nothing was charged.';

    // SCRUM-564 / SCRUM-566 (M2, M4): a checkout that never leaves the app -- the "checkout page" is the caller's own
    // callback URL, with a new simulated reference (the caller's own, if it brought one). The callback then verifies it
    // with verifyTransaction() below. Used by a client's checkout (M2) and the organisation card registration (M4).
    public function initializeTransaction(array $data): array
    {
        $reference = $data['reference'] ?? SimulatedPayments::identifier();
        self::ensureSimulated($reference, __FUNCTION__);

        // The caller's own callback (a client checkout and an organisation's card registration both pass one), else ours.
        $callbackUrl = (string) ($data['callback_url'] ?? route('transactions.callback'));

        return [
            'status' => true,
            'message' => 'Authorization URL created',
            'data' => [
                'authorization_url' => $callbackUrl.(str_contains($callbackUrl, '?') ? '&' : '?').http_build_query(['trxref' => $reference, 'reference' => $reference]),
                'access_code' => SimulatedPayments::identifier(),
                'reference' => $reference,
            ],
        ];
    }

    // SCRUM-564 / SCRUM-566 (M2, M4): a simulated transaction always succeeds, for exactly what it was for (its own
    // amount and currency, so the amount check passes). Only a simulated transaction is ever answered: a real one sent
    // here by mistake errors instead of being marked paid for free.
    public function verifyTransaction(string $reference): array
    {
        // A reference without the marker is never a simulated transaction's -- refused before any lookup.
        self::ensureSimulated($reference, __FUNCTION__);

        $transaction = Transaction::query()->whereSimulated()->whereReference($reference)->first()
            ?? throw new LogicException('Simulated payments: there is no simulated transaction with this reference.');

        return [
            'status' => true,
            'message' => 'Verification successful',
            'data' => self::successfulCharge($transaction->reference, $transaction->amount, $transaction->currency) + [
                // A reusable card, as Paystack returns for a card checkout -- what an organisation's card registration
                // saves (CaptureOrganizationPaymentInstrumentAction). Its code carries the marker, so the real client
                // refuses to charge it.
                'authorization' => [
                    'authorization_code' => SimulatedPayments::identifier('AUTH_'),
                    'bin' => '000000',
                    'last4' => '0000',
                    'exp_month' => '12',
                    'exp_year' => (string) (now()->year + 5),
                    'channel' => 'card',
                    'card_type' => 'Simulated',
                    'bank' => 'Simulated',
                    'country_code' => 'GH',
                    'brand' => 'Simulated',
                    'reusable' => true,
                    'signature' => SimulatedPayments::identifier('SIG_'),
                ],
            ],
        ];
    }

    // SCRUM-565 (M3): any account is accepted, with no lookup -- nobody's name is returned for a number (the user,
    // 2026-12-27: payout accounts skip Paystack entirely and are saved as simulated).
    public const ACCOUNT_NAME = 'Simulated account';

    public const BANK_NAME = 'Simulated bank';

    public function resolveAccountNumber(string $accountNumber, string $bankCode): array
    {
        return [
            'status' => true,
            'message' => 'Account number resolved',
            'data' => ['account_number' => $accountNumber, 'account_name' => self::ACCOUNT_NAME],
        ];
    }

    // Echoes the details back as Paystack's `details`, so the recipient fingerprint is made from what was typed, as it
    // is when Paystack's answer lacks them.
    public function createTransferRecipient(array $data): array
    {
        return [
            'status' => true,
            'message' => 'Transfer recipient created successfully',
            'data' => [
                'active' => true,
                'currency' => $data['currency'] ?? null,
                'name' => $data['name'] ?? self::ACCOUNT_NAME,
                'recipient_code' => SimulatedPayments::identifier('RCP_'),
                'type' => $data['type'] ?? null,
                'details' => [
                    'account_number' => $data['account_number'] ?? null,
                    'account_name' => $data['name'] ?? self::ACCOUNT_NAME,
                    'bank_code' => $data['bank_code'] ?? null,
                    'bank_name' => self::BANK_NAME,
                ],
            ],
        ];
    }

    public function fetchTransferRecipient(string $recipientCode): array
    {
        throw self::notConvertedYet(__FUNCTION__);
    }

    public function initiateTransfer(array $data): array
    {
        throw self::notConvertedYet(__FUNCTION__);
    }

    public function verifyTransfer(string $reference): array
    {
        throw self::notConvertedYet(__FUNCTION__);
    }

    // SCRUM-566 (M4): an organisation's pay-per-use charge or a simulated retainer invoice's settlement -- always
    // succeeds, echoing what was asked. The card isn't looked at (a simulated invoice needs none). The reference must
    // be a simulated one: a real record sent here errors rather than being recorded as paid.
    public function chargeAuthorization(array $data): array
    {
        $reference = $data['reference'] ?? null;
        self::ensureSimulated($reference, __FUNCTION__);

        return [
            'status' => true,
            'message' => 'Charge attempted',
            'data' => self::successfulCharge($reference, (int) ($data['amount'] ?? 0), (string) ($data['currency'] ?? '')),
        ];
    }

    // SCRUM-568 (M6): what a simulated refund's history records instead of Paystack's status.
    public const REFUND_RESPONSE = 'Simulated: nothing was sent to Paystack, and no money moved.';

    // SCRUM-568 (M6): a simulated payment's refund -- always processed at once, for the payment's full amount (the app
    // only makes full refunds), with a new simulated refund id. Only a simulated transaction is ever answered: a real
    // one sent here by mistake errors instead of being recorded as refunded.
    public function refundTransaction(array $data): array
    {
        $reference = $data['transaction'] ?? null;
        self::ensureSimulated($reference, __FUNCTION__);

        $transaction = Transaction::query()->whereSimulated()->whereReference((string) $reference)->first()
            ?? throw new LogicException('Simulated payments: there is no simulated transaction with this reference.');

        return [
            'status' => true,
            'message' => 'Refund has been queued for processing',
            'data' => self::processedRefund(SimulatedPayments::identifier(), $transaction->reference, $transaction->amount, $transaction->currency),
        ];
    }

    // SCRUM-568 (M6): what became of a simulated refund (by the id refundTransaction() gave it) -- processed. A refund id
    // without the marker, or one no simulated refund holds, errors.
    public function fetchRefund(int|string $id): array
    {
        self::ensureSimulated($id, __FUNCTION__);

        $refund = Refund::query()->whereSimulated()->where('paystack_refund_id', (string) $id)->with('transaction')->first()
            ?? throw new LogicException('Simulated payments: there is no simulated refund with this id.');

        return [
            'status' => true,
            'message' => 'Refund retrieved',
            'data' => self::processedRefund($refund->paystack_refund_id, $refund->transaction?->reference, $refund->amount, $refund->currency),
        ];
    }

    protected function request(): PendingRequest
    {
        throw new LogicException('The simulated Paystack client never makes an HTTP call.');
    }

    // The `data` of a successful Paystack charge or verify.
    private static function successfulCharge(string $reference, int $amount, string $currency): array
    {
        return [
            'status' => 'success',
            'reference' => $reference,
            'amount' => $amount,
            'currency' => $currency,
            'gateway_response' => self::GATEWAY_RESPONSE,
            'channel' => 'card',
            'paid_at' => now()->toIso8601String(),
        ];
    }

    // The `data` of a processed Paystack refund.
    private static function processedRefund(string $id, ?string $transactionReference, int $amount, string $currency): array
    {
        return [
            'id' => $id,
            'status' => 'processed',
            'transaction_reference' => $transactionReference,
            'amount' => $amount,
            'deducted_amount' => $amount,
            'currency' => $currency,
            'merchant_note' => self::REFUND_RESPONSE,
            'refunded_at' => now()->toIso8601String(),
        ];
    }

    private static function ensureSimulated(mixed $reference, string $method): void
    {
        if (! SimulatedPayments::isSimulatedIdentifier($reference)) {
            throw new LogicException("Simulated payments: {$method}() was given a reference that isn't a simulated one, so nothing was recorded.");
        }
    }

    private static function notConvertedYet(string $method): LogicException
    {
        return new LogicException("Simulated payments: {$method}() has not been converted yet (SCRUM-561), so nothing was sent.");
    }
}
