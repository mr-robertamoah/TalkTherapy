<?php

namespace App\Actions\Transaction;

use App\Actions\Action;
use App\Enums\CounsellorEarningStatusEnum;
use App\Enums\CounsellorEarningStatusSourceEnum;
use App\Enums\OrganizationEarningStatusEnum;
use App\Enums\OrganizationEarningStatusSourceEnum;
use App\Models\CounsellorEarning;
use App\Models\Organization;
use App\Models\OrganizationEarning;
use App\Models\Transaction;
use App\Models\User;
use App\Notifications\OrganizationShareRefundedAfterPayoutNotification;
use App\Notifications\RefundedEarningNeedsManualReviewNotification;
use Illuminate\Support\Collection;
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
// SCRUM-543 (P8-3): and, in the same transaction and after the counsellor earnings, the provider organisations' revenue
// shares of them (organization_earnings, SCRUM-542) by the same rules -- PENDING -> REVERSED; PROCESSING/PAID_OUT
// flagged once, and the organisation's owners and admins told as well as the platform admins.
//
// Lock order (every path that locks more than one of these must take them in this order): the refund row (taken by
// RecordRefundStatusAction), then counsellor_earnings, then organization_earnings. RecordCounsellorPayoutStatusAction
// takes payout -> refunds -> counsellor earnings; organisation payouts (P8-5) must keep counsellor earnings before
// organisation earnings if they ever lock both.
//
// Returns whether any COUNSELLOR earning needs manual review (already claimed by a payout, or paid out) -- what
// ReconcileOrgFinancedRefundAction tells a financing org. Organisation earnings don't count here: they only exist on
// personal payments, which have no financing org, and their own review is notified from this action.
class ReconcileRefundedTransactionEarningsAction extends Action
{
    public function execute(Transaction $transaction): bool
    {
        // Reads and updates inside one locked transaction (reviewer + security-engineer finding on
        // SCRUM-239, HIGH): two concurrent/replayed invocations for the same Transaction must not
        // both read a `pending` earning before either commits and double-reverse it. Nests as a
        // savepoint inside RecordRefundStatusAction's own transaction.
        $needsManualReview = false;

        [$flagged, $flaggedShares] = DB::transaction(function () use ($transaction, &$needsManualReview) {
            // Ordered, like the organisation earnings below, so concurrent lockers take rows in a stable order.
            $earnings = CounsellorEarning::query()
                ->where('transaction_id', $transaction->id)
                ->orderBy('id')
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
                // If that payout hasn't been sent yet, ProcessCounsellorPayoutJob fails it instead of
                // sending it; if it later FAILS, RecordCounsellorPayoutStatusAction reverses this
                // earning then (it checks for a successful refund) -- never re-queued for payout.
                if (in_array($earning->status, [CounsellorEarningStatusEnum::processing->value, CounsellorEarningStatusEnum::paidOut->value], true)) {
                    // Still needs review -- reported again (needsManualReview) to the caller.
                    $needsManualReview = true;

                    // Flagged once: a replayed reconciliation neither writes another flag nor
                    // notifies the admins again.
                    if ($earning->statusHistories()->where('source', CounsellorEarningStatusSourceEnum::refundReconciliation->value)->exists()) {
                        continue;
                    }

                    // The flag is stored, not just logged: a history row with the status unchanged.
                    $earning->statusHistories()->create([
                        'status' => $earning->status,
                        'source' => CounsellorEarningStatusSourceEnum::refundReconciliation->value,
                        'message' => "Flagged for manual review -- transaction {$transaction->reference} refunded after payout claim.",
                    ]);

                    $flagged[] = $earning;

                    Log::warning('Cannot automatically reverse a refunded transaction\'s earning -- a payout has already claimed or paid it out. Flagging for manual reconciliation.', [
                        'transaction_id' => $transaction->id,
                        'counsellor_earning_id' => $earning->id,
                        'earning_status' => $earning->status,
                    ]);
                }

                // Already REVERSED: no-op -- a replayed reconciliation finds nothing left to reverse.
            }

            [$shares, $flaggedShares] = $this->reconcileOrganizationEarnings($transaction);

            // Described (snapshotted) after both loops, so a flagged counsellor earning's organisation share shows its
            // final status, and inside the lock, since the queued notifications render later.
            return [
                array_map(fn (CounsellorEarning $earning) => $this->describe($earning, $shares), $flagged),
                $flaggedShares->map(fn (OrganizationEarning $share) => $this->describeShare($share))->values(),
            ];
        });

        // The organisations first, so the platform admins' email can say, per share, whether its organisation was told
        // (one with no admins left can't be -- review finding).
        $notified = $flaggedShares->groupBy('organizationId')
            ->filter(fn (Collection $shares, $organizationId) => $this->notifyOrganization($transaction, (int) $organizationId, $shares->all()))
            ->keys()->map(fn ($id) => (int) $id)->all();
        $flaggedShares = $flaggedShares->map(fn (array $share) => [...$share, 'organizationNotified' => in_array($share['organizationId'], $notified, true)]);

        // SCRUM-568 (SCRUM-561 M6): a simulated payment's earnings were never paid in real money ("Simulated: not
        // sent"), so there is nothing to recover -- the flag is still written (testers see the step) and the
        // organisation told, labelled, but no platform administrator is asked to review it.
        if (($flagged || $flaggedShares->isNotEmpty()) && ! $transaction->is_simulated) {
            $this->notifyPlatformAdmins($transaction, $flagged, $flaggedShares->all());
        }

        return $needsManualReview;
    }

    // SCRUM-543 (P8-3): the organisations' shares of this payment, after its counsellor earnings (lock order above),
    // locked FOR UPDATE. Returns every share, and the ones flagged by this call.
    // History messages never name the transaction reference: an organisation's own pages may show these (SCRUM-546
    // rules) -- the row keeps its transaction_id for staff.
    /**
     * @return array{0: Collection<int, OrganizationEarning>, 1: Collection<int, OrganizationEarning>}
     */
    private function reconcileOrganizationEarnings(Transaction $transaction): array
    {
        $shares = OrganizationEarning::query()
            ->where('transaction_id', $transaction->id)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $flagged = collect();

        foreach ($shares as $share) {
            if ($share->status === OrganizationEarningStatusEnum::pending->value) {
                // Reversal, never deletion -- REVERSED is final (nothing moves a share out of it).
                $share->update(['status' => OrganizationEarningStatusEnum::reversed->value]);

                $share->statusHistories()->create([
                    'status' => OrganizationEarningStatusEnum::reversed->value,
                    'source' => OrganizationEarningStatusSourceEnum::refundReconciliation->value,
                    'message' => 'Reversed -- the payment was refunded.',
                ]);

                continue;
            }

            // Claimed by an organisation payout (P8-5) or paid out: never changed automatically, like a counsellor's.
            if (in_array($share->status, [OrganizationEarningStatusEnum::processing->value, OrganizationEarningStatusEnum::paidOut->value], true)) {
                // Flagged once: a replay neither writes another flag nor notifies anyone again.
                if ($share->statusHistories()->where('source', OrganizationEarningStatusSourceEnum::refundReconciliation->value)->exists()) {
                    continue;
                }

                $share->statusHistories()->create([
                    'status' => $share->status,
                    'source' => OrganizationEarningStatusSourceEnum::refundReconciliation->value,
                    'message' => 'Flagged for manual review -- the payment was refunded after a payout claim.',
                ]);

                $flagged->push($share);

                Log::warning('Cannot automatically reverse a refunded transaction\'s organisation earning -- a payout has already claimed or paid it out. Flagging for manual reconciliation.', [
                    'transaction_id' => $transaction->id,
                    'organization_earning_id' => $share->id,
                    'organization_id' => $share->organization_id,
                    'earning_status' => $share->status,
                ]);
            }

            // Already REVERSED: no-op.
        }

        return [$shares, $flagged];
    }

    // What the admins' notification shows about a flagged earning -- snapshotted now (the queued
    // notification renders later) and limited to what reconciling a payout needs: no client, no
    // therapy/session names, no refund reason.
    // SCRUM-543: with the organisation's share of it, if one was taken, so the admins know that part went to (or is
    // owed to) a clinic, not the counsellor.
    private function describe(CounsellorEarning $earning, Collection $shares): array
    {
        $share = $shares->firstWhere('counsellor_earning_id', $earning->id);

        return [
            'id' => $earning->id,
            'status' => $earning->status,
            'payoutReference' => $earning->payout?->reference,
            'counsellorName' => $earning->counsellor?->getName(),
            'organizationShare' => $earning->organization_share_amount > 0 ? [
                'organizationEarningId' => $share?->id,
                'amount' => $earning->organization_share_amount,
                'currency' => $earning->currency,
                'organizationName' => $earning->revenueShareOrganization?->name,
                'status' => $share?->status,
            ] : null,
        ];
    }

    // SCRUM-543: a flagged organisation share, for the platform admins and the organisation's own admins -- the same
    // privacy rules (no client, therapy/session names, refund reason or transaction reference).
    private function describeShare(OrganizationEarning $share): array
    {
        return [
            'id' => $share->id,
            'organizationId' => $share->organization_id,
            'status' => $share->status,
            'amount' => $share->amount,
            'currency' => $share->currency,
            'organizationName' => $share->organization?->name,
            'counsellorName' => $share->counsellor?->getName(),
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $earnings
     * @param  array<int, array<string, mixed>>  $shares
     */
    private function notifyPlatformAdmins(Transaction $transaction, array $earnings, array $shares): void
    {
        // Same recipients as RefundExecutionFailedNotification/PayoutFailedNotification: 2 random
        // platform admins. The notification is afterCommit(), so sending it from inside the
        // caller's open transaction is safe.
        $admins = User::query()->whereAdmin()->inRandomOrder()->limit(2)->get();

        if ($admins->isEmpty()) {
            Log::warning('Cannot notify of a refunded earning needing manual review -- no admins exist on the platform.', [
                'transaction_id' => $transaction->id,
                'counsellor_earning_ids' => array_column($earnings, 'id'),
                'organization_earning_ids' => array_column($shares, 'id'),
            ]);

            return;
        }

        Notification::send($admins, new RefundedEarningNeedsManualReviewNotification($transaction, $earnings, $shares));
    }

    // SCRUM-543: every owner and admin of the organisation whose flagged share(s) these are (`admins` holds both roles,
    // as ReconcileOrgFinancedRefundAction uses it) -- one notification per organisation, only about its own shares.
    // withTrashed: a soft-deleted clinic's admins are still told about money paid to it.
    /**
     * @param  array<int, array<string, mixed>>  $shares
     */
    // Returns whether anyone was told.
    private function notifyOrganization(Transaction $transaction, int $organizationId, array $shares): bool
    {
        $admins = Organization::withTrashed()->find($organizationId)?->admins ?? collect();

        if ($admins->isEmpty()) {
            Log::warning('Cannot notify an organisation of a refunded share needing manual review -- it has no admins.', [
                'transaction_id' => $transaction->id,
                'organization_id' => $organizationId,
                'organization_earning_ids' => array_column($shares, 'id'),
            ]);

            return false;
        }

        // Queued and afterCommit(), like its siblings -- safe from inside the caller's open transaction.
        Notification::send($admins, new OrganizationShareRefundedAfterPayoutNotification($organizationId, $shares, (bool) $transaction->is_simulated));

        return true;
    }
}
