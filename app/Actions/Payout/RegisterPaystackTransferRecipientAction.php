<?php

namespace App\Actions\Payout;

use App\Actions\Action;
use App\Enums\PayoutDestinationTypeEnum;
use App\Exceptions\PayoutException;
use App\Models\User;
use App\Services\Paystack\PaystackClient;
use App\Support\PayoutRecipientFingerprint;
use App\Support\SimulatedPayments;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

// SCRUM-544 (P8-4): the Paystack half of setting up a payout destination, shared by counsellors
// (CreateCounsellorPayoutDestinationAction, TT-7.6a/SCRUM-225) and organisations (SetOrganizationPayoutAccountAction):
// resolve the account (Paystack returns the holder's name) and register it as a Transfer Recipient. Nothing is stored
// here -- each caller writes its own row. The full account number goes to Paystack only; callers keep the masked one.
// Each person may resolve at most payments.account_resolves_per_day accounts a day, across both flows (security review:
// resolving returns the holder's name, so unlimited lookups would let anyone find out whose account a number is).
//
// SCRUM-565 (SCRUM-561 M3): while payments are simulated, nothing goes to Paystack -- any account is accepted as
// "Simulated account" (SimulatedPaystackClient) with a simulated recipient code, and `isSimulated` tells the caller to
// flag its row. The one decision, made here once, picks the client AND the flag, so the two can't disagree; callers set
// is_simulated from it on every write (their rows are single-row upserts -- a real row re-registered while simulated
// becomes simulated, and the reverse). The daily limit still counts simulated attempts: one rule, and harmless.
class RegisterPaystackTransferRecipientAction extends Action
{
    public const TOO_MANY = 'You have checked too many payout accounts today. Please try again tomorrow, or contact support.';

    public static function limiterKey(User $user): string
    {
        return 'paystack-account-resolve:'.$user->id;
    }

    /**
     * @return array{accountName: string, bankName: string, recipientCode: string, maskedAccountNumber: string, recipientFingerprint: string, isSimulated: bool}
     */
    public function execute(User $user, PayoutDestinationTypeEnum $type, string $accountNumber, string $bankCode, string $currency): array
    {
        $key = self::limiterKey($user);

        if (RateLimiter::tooManyAttempts($key, (int) config('payments.account_resolves_per_day'))) {
            throw (new PayoutException(self::TOO_MANY, 429))->withContactSupport();
        }

        RateLimiter::hit($key, 86400);

        $simulated = SimulatedPayments::isOn();
        $paystack = PaystackClient::for($simulated);

        try {
            $resolved = $paystack->resolveAccountNumber($accountNumber, $bankCode);
        } catch (RequestException $exception) {
            throw new PayoutException('Could not verify that account number. Please double-check the details and try again.', 422);
        } catch (ConnectionException $exception) {
            // SCRUM-272: Paystack unreachable -- not a bad account number.
            throw new PayoutException('Unable to verify that account right now. Please try again shortly.', 502, $exception);
        }

        $accountName = $resolved['data']['account_name'] ?? null;

        if (! $accountName) {
            throw new PayoutException('Could not verify that account number. Please double-check the details and try again.', 422);
        }

        try {
            $recipient = $paystack->createTransferRecipient([
                'type' => $type->paystackValue(),
                'name' => $accountName,
                'account_number' => $accountNumber,
                'bank_code' => $bankCode,
                'currency' => $currency,
            ]);
        } catch (HttpClientException $exception) { // SCRUM-272: an error response or no response at all
            throw new PayoutException('Unable to set up this payout destination right now. Please try again shortly.', 502, $exception);
        }

        $recipientCode = $recipient['data']['recipient_code'] ?? null;

        if (! $recipientCode) {
            throw new PayoutException('Unable to set up this payout destination right now. Please try again shortly.', 502);
        }

        return [
            'accountName' => $accountName,
            // Paystack's real /bank/resolve response doesn't include bank_name (only account_number/account_name) --
            // the recipient-creation response's details.bank_name is the actual source; the first branch is a
            // defensive no-op kept only in case that ever changes.
            'bankName' => $resolved['data']['bank_name'] ?? ($recipient['data']['details']['bank_name'] ?? ''),
            'recipientCode' => $recipientCode,
            'maskedAccountNumber' => self::mask($accountNumber),
            // SCRUM-553: a keyed hash of the bank code and full number, so the same account given by another
            // organisation or a counsellor can be noticed without the number ever being stored. Hashed from the details
            // Paystack registered (what the backfill reads back too), falling back to what was typed.
            'recipientFingerprint' => PayoutRecipientFingerprint::fromPaystackDetails($recipient['data']['details'] ?? [], $bankCode, $accountNumber),
            'isSimulated' => $simulated,
        ];
    }

    public static function mask(string $accountNumber): string
    {
        return '**** '.Str::substr($accountNumber, -4);
    }
}
