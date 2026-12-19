<?php

namespace App\Support;

use Illuminate\Support\Str;
use RuntimeException;

// SCRUM-553: who a Paystack transfer recipient really is -- the bank (or mobile-money provider) code and the account
// number -- as a keyed hash: HMAC-SHA256 under a key derived from APP_KEY. Stored as recipient_fingerprint on
// organization_payout_accounts and counsellor_payout_accounts so the payout-account review can tell when one account
// is given by two parties, while the full number is still never stored (only Paystack has it) and the hash can't be
// reversed by trying every number without the key. Rotating APP_KEY changes every fingerprint: re-run
// `payouts:backfill-recipient-fingerprints --refresh` afterwards.
class PayoutRecipientFingerprint
{
    public static function make(string $bankCode, string $accountNumber): string
    {
        return hash_hmac('sha256', self::normalise($bankCode).'|'.self::normaliseNumber($accountNumber), self::key());
    }

    // From a Paystack Transfer Recipient's `details` (bank_code, account_number) -- the canonical values, used both when
    // registering and by the backfill -- each falling back to what was typed when Paystack's answer lacks it.
    public static function fromPaystackDetails(array $details, string $bankCode, string $accountNumber): string
    {
        $paystackBank = $details['bank_code'] ?? null;
        $paystackNumber = $details['account_number'] ?? null;

        return self::make(
            is_string($paystackBank) && trim($paystackBank) !== '' ? $paystackBank : $bankCode,
            is_string($paystackNumber) && trim($paystackNumber) !== '' ? $paystackNumber : $accountNumber,
        );
    }

    // Case and surrounding spaces don't make a different bank.
    private static function normalise(string $bankCode): string
    {
        return Str::upper(trim($bankCode));
    }

    // Spaces, dashes and other separators don't make a different account.
    private static function normaliseNumber(string $accountNumber): string
    {
        return preg_replace('/[^0-9A-Za-z]/', '', $accountNumber) ?? '';
    }

    private static function key(): string
    {
        $appKey = (string) config('app.key');

        if ($appKey === '') {
            throw new RuntimeException('APP_KEY is not set.');
        }

        // A key of its own, so this hash is never the same as any other use of APP_KEY.
        return hash_hmac('sha256', 'payout-recipient-fingerprint', $appKey, true);
    }
}
