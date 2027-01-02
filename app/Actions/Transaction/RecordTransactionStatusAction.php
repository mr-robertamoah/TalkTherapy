<?php

namespace App\Actions\Transaction;

use App\Actions\Action;
use App\Actions\Organization\CaptureOrganizationPaymentInstrumentAction;
use App\Actions\Organization\UpdateOrganizationInvoiceStatusAction;
use App\Enums\TransactionStatusEnum;
use App\Models\GroupTherapy;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Support\BestEffortAfterCommit;
use App\Support\TherapyPrice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class RecordTransactionStatusAction extends Action
{
    private const TERMINAL_STATUSES = [
        TransactionStatusEnum::success->value,
        TransactionStatusEnum::failed->value,
        // SCRUM-612: refused for a price change and refunded -- a replayed success must never turn it into one.
        TransactionStatusEnum::priceChanged->value,
        // SCRUM-595/619: refused because the client's place (a group place, a 1:1 therapy or session) was already paid for, and refunded.
        TransactionStatusEnum::alreadyPaid->value,
    ];

    public const PRICE_CHANGED_MESSAGE = 'Paid after the price changed: not accepted, refunded automatically.';

    public const ALREADY_PAID_MESSAGE = 'This place was already paid for: not accepted, refunded automatically.';

    // The single choke point both the webhook and the verify-callback fallback call into, so
    // idempotency lives once: Paystack retries webhook delivery, and the verify-callback can
    // race the webhook for the same reference. $gatewayData, when given, is Paystack's own
    // 'data' object from that same response/payload -- TT-7.3b-a/SCRUM-231 needs its
    // 'authorization' object to capture an organization's payment instrument, but this action
    // stays domain-agnostic (a no-op for every other caller, which simply omits it).
    public function execute(Transaction $transaction, string $status, string $source, ?string $message = null, ?array $gatewayData = null): Transaction
    {
        if ($transaction->status === $status) {
            return $transaction;
        }

        // Once success or failed, a transaction is terminal -- a later, differently-statused
        // event for the same reference (out-of-order delivery, a stale replay, or the webhook
        // and verify-callback racing each other) must never regress it. This isn't just about
        // not losing a good record: EnsureCanInitiateChargeAction's "already paid" guard
        // depends on `success` staying true once recorded, so flipping it back to `failed`
        // would reopen the therapy/session to being charged a second time.
        if (in_array($transaction->status, self::TERMINAL_STATUSES, true)) {
            Log::warning('Ignored a transaction status update that would have moved it away from a terminal state.', [
                'transaction_id' => $transaction->id,
                'current_status' => $transaction->status,
                'attempted_status' => $status,
                'source' => $source,
            ]);

            return $transaction;
        }

        // TT-7.6b/SCRUM-226 (reviewer finding): the status update and earnings generation below
        // must commit together or not at all. Without this wrapping, a failure inside
        // GenerateCounsellorEarningsAction after the status update had already committed would
        // leave the transaction permanently stuck as `success` with no CounsellorEarning row and
        // no path back through this action to retry -- the terminal-status guard above means a
        // later, identically-successful webhook/verify-callback replay would just short-circuit
        // on the first `if` and never reach the earnings call again. Rolling the status update
        // back too (by throwing out of this DB::transaction()) keeps the transaction in a
        // genuinely retriable non-terminal state instead.
        // SCRUM-619 (review): what a success is for, read before the transaction so the place's lock below is its first read
        // (SessionService::withSessionLock's reasoning).
        $place = $status === TransactionStatusEnum::success->value ? $transaction->for : null;

        return DB::transaction(function () use ($transaction, $status, $source, $message, $gatewayData, $place) {
            // SCRUM-619 (review): a success takes the place's row locks (TherapyPrice::lockForPayment: the therapy's or
            // group's row, then the session's) BEFORE its own transaction row -- the order every other path takes them
            // (InitiatePaystackChargeAction and ChargeOrganizationForModelAction lock the place, then write or re-record the
            // transaction). The other way round, two successes for the same place at once deadlocked: each held its own
            // transaction row and waited on the place (or on the other's row, in placeAlreadyPaid's locking scan). Now the
            // second waits for the first to commit, then sees it. Other statuses lock only the transaction row.
            if ($place instanceof Therapy || $place instanceof GroupTherapy || $place instanceof Session) {
                TherapyPrice::lockForPayment($place);
            }

            // SCRUM-248 (architecture review): the checks above read the caller's copy, which can be
            // minutes old (the reconciliation sweep waits on Paystack per row) while a webhook lands.
            // Re-read under a row lock and re-check, so a second writer can never re-apply a
            // terminal status, duplicate its history or re-run the success hooks.
            $current = Transaction::query()->lockForUpdate()->findOrFail($transaction->id);
            if ($current->status === $status || in_array($current->status, self::TERMINAL_STATUSES, true)) {
                return $current;
            }
            $transaction = $current;

            // SCRUM-612 (the user's decision): a success for a price that has changed since the payment started is not
            // accepted -- recorded as PRICE_CHANGED (no earnings, no access, nothing "already paid") and refunded
            // automatically. Asked under the price's row locks, so a change can't land after this answer.
            if ($status === TransactionStatusEnum::success->value && TherapyPrice::changedSinceStart($transaction)) {
                $status = TransactionStatusEnum::priceChanged->value;
                $message = self::PRICE_CHANGED_MESSAGE.($message ? " Paystack: {$message}" : '');
            }

            // SCRUM-595 (security review): a place paid twice -- the member's own checkout and their organisation's charge (or
            // two of either) both coming back successful. The later success is refused and refunded the same way.
            // SCRUM-619 (SCRUM-593): every place, not only a group's -- once a guardian can pay too, a 1:1 therapy or session
            // can be paid by the client and their guardian at once.
            if ($status === TransactionStatusEnum::success->value && $this->placeAlreadyPaid($transaction)) {
                $status = TransactionStatusEnum::alreadyPaid->value;
                $message = self::ALREADY_PAID_MESSAGE.($message ? " Paystack: {$message}" : '');
            }

            $transaction->update(['status' => $status]);

            $transaction->statusHistories()->create([
                'status' => $status,
                'source' => $source,
                'message' => $message,
            ]);

            $transaction = $transaction->refresh();

            // This is the ONE place a transaction actually transitions to SUCCESS (the
            // terminal-status guard above means that can only ever happen once), so it's the
            // right place to generate the counsellor's earnings for it -- not a separate
            // listener a future change could forget to wire up on one of this action's two
            // callers (the webhook job and the verify-callback fallback).
            if ($status === TransactionStatusEnum::success->value) {
                GenerateCounsellorEarningsAction::new()->execute($transaction);
                CaptureOrganizationPaymentInstrumentAction::new()->execute($transaction, $gatewayData['authorization'] ?? []);
                // SCRUM-621 (SCRUM-593): a guardian's payment for their ward -- the ward is told, the guardian confirmed. Once
                // committed, best-effort: a notice can never undo or hold up the payment.
                BestEffortAfterCommit::run(fn () => NotifyOfPaymentForWardAction::new()->execute($transaction));
            }

            if (in_array($status, [TransactionStatusEnum::priceChanged->value, TransactionStatusEnum::alreadyPaid->value], true)) {
                RefundPaymentAfterPriceChangeAction::new()->execute($transaction);
            }

            // TT-7.3b-e/SCRUM-236: unlike the two hooks above, this fires for EVERY terminal
            // status (success AND failed) -- a failed settlement charge must flip its invoice to
            // `failed` too, not just a successful one to `settled`. A no-op for every other
            // transaction subject (Therapy/Session/GroupTherapy/Organization).
            UpdateOrganizationInvoiceStatusAction::new()->execute($transaction, $status);

            return $transaction;
        });
    }

    // SCRUM-595: whether this is a payment for a client's place -- a group place, and (SCRUM-619) a 1:1 therapy, or one
    // session of either -- that another successful, un-refunded payment for the same client (user_id, the beneficiary,
    // whoever paid) already paid for. The same thing only: a per-session payment for one session never blocks another
    // session, and a per-therapy payment is for the therapy itself (its sessions are never charged on their own --
    // EnsureCanInitiateChargeAction). Asked under the place's row locks, which execute() takes before anything else on
    // a success, so two successes for one place are decided one after the other.
    private function placeAlreadyPaid(Transaction $transaction): bool
    {
        $for = $transaction->for;

        if (! ($for instanceof Therapy || $for instanceof GroupTherapy || $for instanceof Session)) {
            return false;
        }

        return Transaction::query()
            ->where('for_type', $transaction->for_type)
            ->where('for_id', $transaction->for_id)
            ->where('user_id', $transaction->user_id)
            ->where('status', TransactionStatusEnum::success->value)
            ->whereKeyNot($transaction->id)
            ->whereDoesntHave('successfulRefund')
            // Security re-check (NEW-1): a locking read, so it sees a success committed while this waited on the place's
            // row lock -- a plain read would use this transaction's older InnoDB snapshot and could miss it.
            ->lockForUpdate()
            ->first(['id']) !== null;
    }
}
