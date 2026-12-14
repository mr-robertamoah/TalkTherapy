<?php

namespace App\Actions\Transaction;

use App\Actions\Action;
use App\Enums\CounsellorEarningStatusEnum;
use App\Enums\CounsellorEarningStatusSourceEnum;
use App\Models\CounsellorEarning;
use App\Models\Transaction;
use App\Models\User;
use App\Notifications\RefundedEarningNeedsManualReviewNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

// Bugfix (2026-12-14): the counsellor-earnings half of every successful refund, whoever paid --
// extracted from ReconcileOrgFinancedRefundAction (TT-7.3b-g/SCRUM-239), which used to be the only
// place this happened, so a client's own refunded payment left its earning(s) PENDING and they were
// paid out anyway. RecordRefundStatusAction calls this for every successful refund;
// ReconcileOrgFinancedRefundAction calls it and then tells the financing org's admins.
//
// Generic across every kind of transaction: one earning for a one-to-one session/therapy, one per
// counsellor for a group (SCRUM-420), one per line for a retainer settlement. It just reverses every
// earning still tied to $transaction that is still safely reversible.
//
// Returns whether any earning needed manual review (already claimed by a payout, or paid out).
class ReconcileRefundedTransactionEarningsAction extends Action
{
    public function execute(Transaction $transaction): bool
    {
        // Reads and updates inside one locked transaction (reviewer + security-engineer finding on
        // SCRUM-239, HIGH): two concurrent/replayed invocations for the same Transaction must not
        // both read a `pending` earning before either commits and double-reverse it. Nests as a
        // savepoint inside RecordRefundStatusAction's own transaction.
        $flagged = DB::transaction(function () use ($transaction) {
            $earnings = CounsellorEarning::query()
                ->where('transaction_id', $transaction->id)
                ->lockForUpdate()
                ->get();

            $flagged = [];

            foreach ($earnings as $earning) {
                if ($earning->status === CounsellorEarningStatusEnum::pending->value) {
                    // Reversal, never silent deletion -- the row and its full status history stay.
                    $earning->update(['status' => CounsellorEarningStatusEnum::reversed->value]);

                    $earning->statusHistories()->create([
                        'status' => CounsellorEarningStatusEnum::reversed->value,
                        'source' => CounsellorEarningStatusSourceEnum::refundReconciliation->value,
                        'message' => "Reversed -- transaction {$transaction->reference} was refunded.",
                    ]);

                    continue;
                }

                // `processing` is NOT safely reversible the way `pending` is: a CounsellorPayout has
                // already claimed it, its amount is fixed and the Paystack transfer may be in flight.
                // Flagged for manual follow-up, like an already-`paidOut` one, never auto-mutated.
                // If that payout later FAILS, RecordCounsellorPayoutStatusAction reverses it then
                // (it checks for a successful refund), so it is never re-queued for payout.
                if (in_array($earning->status, [CounsellorEarningStatusEnum::processing->value, CounsellorEarningStatusEnum::paidOut->value], true)) {
                    $flagged[] = $earning->id;

                    Log::warning('Cannot automatically reverse a refunded transaction\'s earning -- a payout has already claimed or paid it out. Flagging for manual reconciliation.', [
                        'transaction_id' => $transaction->id,
                        'counsellor_earning_id' => $earning->id,
                        'earning_status' => $earning->status,
                    ]);
                }

                // Already REVERSED: no-op -- a replayed reconciliation finds nothing left to reverse.
            }

            return $flagged;
        });

        if ($flagged) {
            $this->notifyPlatformAdmins($transaction, $flagged);
        }

        return (bool) $flagged;
    }

    /**
     * @param  array<int, int>  $earningIds
     */
    private function notifyPlatformAdmins(Transaction $transaction, array $earningIds): void
    {
        // Same recipients as RefundExecutionFailedNotification/PayoutFailedNotification: 2 random
        // platform admins. The notification is afterCommit(), so sending it from inside the
        // caller's open transaction is safe.
        $admins = User::query()->whereAdmin()->inRandomOrder()->limit(2)->get();

        if ($admins->isEmpty()) {
            Log::warning('Cannot notify of a refunded earning needing manual review -- no admins exist on the platform.', [
                'transaction_id' => $transaction->id,
                'counsellor_earning_ids' => $earningIds,
            ]);

            return;
        }

        Notification::send($admins, new RefundedEarningNeedsManualReviewNotification($transaction, $earningIds));
    }
}
