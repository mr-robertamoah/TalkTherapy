<?php

namespace App\Actions\Transaction;

use App\Actions\Action;
use App\Enums\RefundStatusEnum;
use App\Enums\RefundStatusSourceEnum;
use App\Enums\TransactionStatusEnum;
use App\Jobs\ProcessRefundJob;
use App\Models\Refund;
use App\Models\Transaction;
use App\Notifications\PaymentRefundedAfterPriceChangeNotification;
use App\Support\SimulatedPayments;
use Illuminate\Support\Str;

// SCRUM-612 (the user's decision): a payment that succeeded after the price changed under it (recorded PRICE_CHANGED by
// RecordTransactionStatusAction) is refunded in full automatically -- no refund request, no administrator. The refund
// is an ordinary Refund (request_id null, asked for "by" the payer), so ProcessRefundJob, the refund webhook, the
// stuck-refund sweep and the failed-refund alert all handle it like any other. A simulated payment's refund is
// simulated too (no Paystack call). The payer is told now, not when the refund completes.
//
// Called only from RecordTransactionStatusAction, inside its transaction, once per transaction: PRICE_CHANGED is
// terminal there, so a replayed success (webhook, verify, reconcile) never reaches this again.
//
// SCRUM-595: also a group place's payment refused because that member's place was already paid for (ALREADY_PAID) --
// the same refund, with its own history message and notice.
class RefundPaymentAfterPriceChangeAction extends Action
{
    public const HISTORY_MESSAGE = 'Automatic refund: the price changed while this payment was in progress, so it was not accepted.';

    public const ALREADY_PAID_HISTORY_MESSAGE = 'Automatic refund: this place was already paid for, so this payment was not accepted.';

    public function execute(Transaction $transaction): Refund
    {
        $simulated = (bool) $transaction->is_simulated;
        $alreadyPaid = $transaction->status === TransactionStatusEnum::alreadyPaid->value;
        $history = $alreadyPaid ? self::ALREADY_PAID_HISTORY_MESSAGE : self::HISTORY_MESSAGE;

        $refund = Refund::query()->create([
            'transaction_id' => $transaction->id,
            'request_id' => null,
            // SCRUM-619: the refund goes back to whoever paid.
            'requested_by_id' => $transaction->payer_id,
            'reference' => $simulated ? SimulatedPayments::identifier('refund_') : 'refund_'.Str::uuid(),
            'amount' => $transaction->amount,
            'currency' => $transaction->currency,
            'reason' => null,
            'status' => RefundStatusEnum::pending->value,
            'is_simulated' => $simulated,
        ]);

        $refund->statusHistories()->create([
            'status' => RefundStatusEnum::pending->value,
            'source' => RefundStatusSourceEnum::requested->value,
            'message' => $simulated ? $history.' Nothing will be sent to Paystack.' : $history,
        ]);

        // Queued notification and job, both held until the surrounding transaction commits: the job must never run
        // against a Refund row that could still be rolled back (RespondToRefundRequestAction's reasoning).
        $transaction->payer?->notify(new PaymentRefundedAfterPriceChangeNotification($transaction, $alreadyPaid ? 'already_paid' : 'price_changed'));

        ProcessRefundJob::dispatch($refund->id)->afterCommit();

        return $refund;
    }
}
