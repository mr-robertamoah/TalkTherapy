<?php

namespace App\Services\Paystack;

use App\Support\SimulatedPayments;
use Illuminate\Http\Client\PendingRequest;
use LogicException;

// SCRUM-561 (TT-7.12): what a simulated record gets instead of Paystack (PaystackClient::for(true)) -- no HTTP call is
// ever made. Each money flow is switched over to it by its own milestone (M2 client checkout, M3 payouts and payout
// accounts, M4 organisation billing, M6 refunds); until a method is, it throws instead of answering.
//
// Its answers are shaped like Paystack's, so the code reading a real answer reads these unchanged. Every identifier it
// makes carries SimulatedPayments::MARKER, which the real client refuses.
//
// request() is overridden to always throw: a Paystack method added to PaystackClient later and not overridden here
// can never fall through to a real HTTP call.
class SimulatedPaystackClient extends PaystackClient
{
    public function initializeTransaction(array $data): array
    {
        throw self::notConvertedYet(__FUNCTION__);
    }

    public function verifyTransaction(string $reference): array
    {
        throw self::notConvertedYet(__FUNCTION__);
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

    public function chargeAuthorization(array $data): array
    {
        throw self::notConvertedYet(__FUNCTION__);
    }

    public function refundTransaction(array $data): array
    {
        throw self::notConvertedYet(__FUNCTION__);
    }

    public function fetchRefund(int|string $id): array
    {
        throw self::notConvertedYet(__FUNCTION__);
    }

    protected function request(): PendingRequest
    {
        throw new LogicException('The simulated Paystack client never makes an HTTP call.');
    }

    private static function notConvertedYet(string $method): LogicException
    {
        return new LogicException("Simulated payments: {$method}() has not been converted yet (SCRUM-561), so nothing was sent.");
    }
}
