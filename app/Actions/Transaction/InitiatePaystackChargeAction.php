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

        // Paystack expects the smallest currency unit (e.g. pesewas, not cedis), never a float.
        $minorUnitsAmount = Money::toMinor($payable['amount']);

        $simulated = SimulatedPayments::appliesTo($dto->for);

        try {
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
        // locks the price (TherapyPrice::lockingPayments) until the checkout is done or abandoned.
        $transaction = DB::transaction(function () use ($dto, $payable, $minorUnitsAmount, $response, $simulated) {
            TherapyPrice::lockForPayment($dto->for);

            // The whole price as it stands -- payment type, per, amount and currency (and, for a session, its own
            // payment type and type, read back by the lock) -- must be what the checkout was started for.
            if (GetPayableAmountAction::new()->execute($dto->for) !== $payable) {
                throw new TransactionException(__('payments.errors.price_changed'), 409);
            }

            $transaction = Transaction::query()->create([
                'for_type' => $dto->for::class,
                'for_id' => $dto->for->id,
                'user_id' => $dto->user->id,
                'reference' => $response['data']['reference'],
                'amount' => $minorUnitsAmount,
                'currency' => $payable['currency'],
                'status' => TransactionStatusEnum::pending->value,
                'is_simulated' => $simulated,
            ]);

            $transaction->statusHistories()->create([
                'status' => TransactionStatusEnum::pending->value,
                'source' => TransactionStatusSourceEnum::initiate->value,
                'message' => $simulated ? 'Simulated charge initiated: nothing to pay.' : 'Charge initiated.',
            ]);

            return $transaction;
        });

        return [
            'transaction' => $transaction,
            'authorizationUrl' => $response['data']['authorization_url'],
        ];
    }
}
