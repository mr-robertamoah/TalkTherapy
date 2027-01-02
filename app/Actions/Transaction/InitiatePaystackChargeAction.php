<?php

namespace App\Actions\Transaction;

use App\Actions\Action;
use App\DTOs\TransactionDTO;
use App\Enums\TransactionStatusEnum;
use App\Enums\TransactionStatusSourceEnum;
use App\Exceptions\TransactionException;
use App\Models\Transaction;
use App\Services\Paystack\PaystackClient;
use App\Support\Money;
use App\Support\SimulatedPayments;
use App\Support\TherapyPrice;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Support\Facades\DB;

// TT-7.3b-c/SCRUM-234, SCRUM-420: TransactionService::initiateCharge() routes every org-financed
// charge, groups included, through ChargeOrganizationForModelAction (the org's own saved
// instrument, at actual cost) -- this action is the personal-pay path only.
//
// SCRUM-564 (SCRUM-561 M2): while payments are simulated for this therapy, session or group
// (SimulatedPayments::appliesTo() -- the switch now, or the payable started while it was on), the
// charge goes to the simulated client: no Paystack call, a `sim_` reference, and an "authorization
// URL" that is our own callback, which then records the success as usual. The transaction is
// marked is_simulated here, once, and everything made from it copies that.
class InitiatePaystackChargeAction extends Action
{
    /**
     * @return array{transaction: Transaction, authorizationUrl: string}
     */
    public function execute(TransactionDTO $dto): array
    {
        $payable = GetPayableAmountAction::new()->execute($dto->for);

        $simulated = SimulatedPayments::appliesTo($dto->for);

        // SCRUM-612 (security review): one live checkout per place for the same thing -- see openCheckout().
        if ($open = $this->openCheckout($dto, $payable, $simulated)) {
            return $open;
        }

        // Paystack expects the smallest currency unit (e.g. pesewas, not cedis), never a float.
        $minorUnitsAmount = Money::toMinor($payable['amount']);

        try {
            // The payer's own email (SCRUM-619: the acting user, who may be paying for someone else's place).
            $response = PaystackClient::for($simulated)->initializeTransaction([
                'email' => $dto->user->email,
                'amount' => $minorUnitsAmount,
                'currency' => $payable['currency'],
                'callback_url' => $dto->callbackUrl,
            ]);
        } catch (HttpClientException $exception) { // SCRUM-272: an error response or no response at all
            throw new TransactionException('Unable to start the payment right now. Please try again shortly.', 502, $exception);
        }

        // SCRUM-605: the price is re-checked when the pending payment is recorded, under the row lock a price change takes
        // (TherapyPrice::lockForPayment) -- not held across the provider call above, which would keep the therapy's or
        // group's row locked (and every change to it waiting) for as long as the provider takes. A change that landed
        // since the price was read is refused here, before anything is recorded: the checkout just started asks for the
        // old amount and is never completed against a transaction of ours. Once this pending payment is recorded, it
        // locks the price (TherapyPrice::lockingPayments) until the checkout is done or abandoned -- for an hour from the
        // payer's first attempt (SCRUM-612).
        return DB::transaction(function () use ($dto, $payable, $minorUnitsAmount, $response, $simulated) {
            TherapyPrice::lockForPayment($dto->for);

            // The whole price as it stands -- payment type, per, amount and currency (and, for a session, its own
            // payment type and type, read back by the lock) -- must be what the checkout was started for.
            if (GetPayableAmountAction::new()->execute($dto->for) !== $payable) {
                throw new TransactionException(__('payments.errors.price_changed'), 409);
            }

            // A second start by the same payer that recorded its checkout first (a double click): theirs is used, and the
            // one just made at Paystack is never recorded (nobody is sent to it).
            if ($open = $this->openCheckout($dto, $payable, $simulated)) {
                return $open;
            }

            $transaction = Transaction::query()->create([
                'for_type' => $dto->for::class,
                'for_id' => $dto->for->id,
                // SCRUM-619: whose place this buys, and who is paying for it -- the same person unless a guardian pays.
                'user_id' => $dto->beneficiary()->id,
                'payer_id' => $dto->user->id,
                'reference' => $response['data']['reference'],
                'amount' => $minorUnitsAmount,
                'currency' => $payable['currency'],
                'status' => TransactionStatusEnum::pending->value,
                'is_simulated' => $simulated,
                // SCRUM-612: the price this checkout was started at -- a success that comes back after it changed is
                // refunded rather than accepted (RecordTransactionStatusAction, TherapyPrice::changedSinceStart).
                'price_snapshot' => TherapyPrice::snapshotOfPayable($payable),
                // SCRUM-612: so starting again within the hour reopens this checkout (openCheckout()).
                'authorization_url' => $response['data']['authorization_url'],
            ]);

            $transaction->statusHistories()->create([
                'status' => TransactionStatusEnum::pending->value,
                'source' => TransactionStatusSourceEnum::initiate->value,
                'message' => $simulated ? 'Simulated charge initiated: nothing to pay.' : 'Charge initiated.',
            ]);

            return [
                'transaction' => $transaction,
                'authorizationUrl' => $response['data']['authorization_url'],
            ];
        });
    }

    // SCRUM-612 (review): how long a kept checkout link is reopened for. Paystack's hosted checkout should accept its
    // link again until the transaction is paid or abandoned, but that is checked before release (production checklist),
    // and an older one is replaced rather than relied on -- if Paystack ever refused a reused link, the payer would be
    // stuck with it for at most this long.
    public const REOPEN_CHECKOUT_MINUTES = 15;

    public const REPLACED_MESSAGE = 'Replaced by a new checkout the payer started (this one could not be reopened).';

    // SCRUM-612 (security review M2): the payer's own checkout for the same thing (same real or simulated kind), still
    // PENDING and started within REOPEN_CHECKOUT_MINUTES, is reopened rather than a second one started -- a double click
    // or a closed tab doesn't open several live checkouts (each one refunded, fees and all, if the price then changes).
    // One that can't be reopened -- no link kept (older rows), for a price that has since changed, or older than that --
    // is marked ABANDONED (recorded as the app records any status) and null is returned: a new checkout starts. If the
    // abandoned one is still paid at Paystack, the usual rules apply to it (a changed price is refunded). The caps on
    // automatic refunds (EnsureCanInitiateChargeAction) bound what starting again can cost. An organisation's card charge
    // is never the member's checkout.
    //
    // SCRUM-619 (SCRUM-593): one open checkout per place (the beneficiary's), whoever started it. One started by someone
    // else -- the ward's own, while their guardian starts one, or the other way round -- is neither handed over (its link
    // is the other person's) nor abandoned: the new one is refused until it finishes or the hour runs out.
    /**
     * @return array{transaction: Transaction, authorizationUrl: string}|null
     */
    private function openCheckout(TransactionDTO $dto, array $payable, bool $simulated): ?array
    {
        $open = $dto->for->transactions()
            ->where('user_id', $dto->beneficiary()->id)
            ->whereNull('organization_id')
            ->where('is_simulated', $simulated)
            ->where('status', TransactionStatusEnum::pending->value)
            ->where('created_at', '>=', now()->subMinutes(TherapyPrice::PENDING_LOCK_MINUTES))
            ->latest('created_at')
            ->latest('id')
            ->first();

        if (! $open) {
            return null;
        }

        if ((int) $open->payer_id !== (int) $dto->user->id) {
            throw new TransactionException(__('payments.errors.payment_in_progress'), 409);
        }

        if ($open->authorization_url
            && $open->created_at->gte(now()->subMinutes(self::REOPEN_CHECKOUT_MINUTES))
            && TherapyPrice::isPriceOf($open, $payable)) {
            return ['transaction' => $open, 'authorizationUrl' => $open->authorization_url];
        }

        RecordTransactionStatusAction::new()->execute(
            $open,
            TransactionStatusEnum::abandoned->value,
            TransactionStatusSourceEnum::initiate->value,
            self::REPLACED_MESSAGE
        );

        return null;
    }
}
