<?php

namespace App\Actions\Transaction;

use App\Actions\Action;
use App\DTOs\TransactionDTO;
use App\Enums\TransactionStatusSourceEnum;
use App\Exceptions\PaymentsSimulatedException;
use App\Exceptions\TransactionException;
use App\Models\Transaction;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Support\Facades\Log;

class VerifyPaystackTransactionAction extends Action
{
    // The fallback path for when webhook delivery is delayed or missed entirely -- called from
    // the browser callback route Paystack redirects back to after checkout.
    public function execute(TransactionDTO $dto): Transaction
    {
        $transaction = FindTransactionByReferenceAction::new()->execute($dto->reference);

        if (! $transaction) {
            throw new TransactionException('Transaction not found.', 404);
        }

        // Reference alone isn't enough to trust the caller -- without this, any signed-in user
        // could verify (and see the gateway response for) a transaction reference belonging to
        // someone else, just by guessing/observing it. SCRUM-619: the person who paid (payer_id) is
        // the one Paystack sends back here, whoever the place was for.
        if (! $dto->user || (int) $transaction->payer_id !== (int) $dto->user->id) {
            throw new TransactionException('Transaction not found.', 404);
        }

        try {
            return ResolveTransactionWithPaystackAction::new()->execute($transaction, TransactionStatusSourceEnum::verify->value);
        } catch (HttpClientException $exception) { // SCRUM-272: an error response or no response at all
            throw new TransactionException('Unable to verify the payment right now. Please try again shortly.', 502, $exception);
        } catch (PaymentsSimulatedException $exception) {
            // SCRUM-564 (SCRUM-561): a real checkout still in flight when payments were switched to simulated -- the
            // payer may well have paid, but Paystack can't be asked now. Left PENDING for Paystack's webhook to complete
            // (it needs no outbound call); the callback tells them it will be confirmed shortly
            // (TransactionController::callback()). A simulated transaction never gets here: it has its own client.
            if ($transaction->is_simulated) {
                throw $exception;
            }

            Log::info('A real checkout returned while payments are simulated -- left pending for the webhook.', ['transaction_id' => $transaction->id]);

            return $transaction;
        }
    }
}
