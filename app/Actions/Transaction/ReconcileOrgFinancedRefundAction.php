<?php

namespace App\Actions\Transaction;

use App\Actions\Action;
use App\Enums\CounsellorEarningStatusEnum;
use App\Enums\RefundStatusEnum;
use App\Exceptions\TransactionException;
use App\Models\CounsellorEarning;
use App\Models\Refund;
use App\Models\Transaction;
use App\Notifications\OrganizationFinancedTransactionRefundedNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

// TT-7.3b-g/SCRUM-239: refund reconciliation for an org-financed transaction, called by
// RecordRefundStatusAction (TT-7.7d) for a successful refund of one. Since the 2026-12-14 bugfix the
// earnings reversal itself lives in ReconcileRefundedTransactionEarningsAction (used for EVERY
// successful refund, client-paid too); this action adds the org-specific part -- notifying the
// financing org's admins, with whether manual review is needed.
//
// Works across BOTH org-billing modes -- a pay-per-use transaction has one CounsellorEarning per
// counsellor (SCRUM-420: a group's has one for each counsellor running it); a retainer SETTLEMENT
// transaction (`for` an OrganizationInvoice) has one per line, fanned out by
// GenerateCounsellorEarningsAction's own settled-invoice branch.
//
// Interpretation of the ticket's own "adjusts the org's recorded ledger/invoice line" wording:
// CounsellorEarning IS the actual financial ledger entry (the org's own OrganizationInvoiceLine,
// once a retainer period has settled, is an immutable historical record of what was actually
// invoiced and charged -- mutating it after the fact would corrupt that history, and TT-7.7a's
// own architect decision already keeps refund tracking in a separate, not-yet-built `refunds`
// table rather than mutating existing settled records). Reversing the earning is the correct and
// sufficient "ledger" adjustment this hook makes.
class ReconcileOrgFinancedRefundAction extends Action
{
    public function execute(Transaction $transaction): void
    {
        if (is_null($transaction->organization_id)) {
            throw new TransactionException('Only an org-financed transaction can be reconciled for a refund.', 422);
        }

        // Bugfix (2026-12-14): the earnings themselves are reconciled by the generic action every
        // successful refund now uses -- this one only adds the org-specific part, telling the
        // financing org's admins. Reconciled first, so a financing org that no longer exists can
        // never leave a refunded earning PENDING (it used to return before reversing anything).
        $needsManualReview = ReconcileRefundedTransactionEarningsAction::new()->execute($transaction);

        // Reviewer + security-engineer finding (both independently): a soft-deleted financing
        // Organization must not crash this action -- Transaction::organization() is a plain
        // belongsTo, which Eloquent's default query excludes trashed rows from, so a refund
        // reconciled well after the org was deactivated would otherwise dereference null.
        $organization = $transaction->organization()->withTrashed()->first();

        if (is_null($organization)) {
            Log::warning('Cannot notify of an org-financed refund -- the financing organization no longer exists.', [
                'transaction_id' => $transaction->id,
                'organization_id' => $transaction->organization_id,
            ]);

            return;
        }

        // Notification is queued (ShouldQueue) and afterCommit() -- a worker never picks it up
        // before the reversed rows it describes are committed.
        $admins = $organization->admins;

        if ($admins->isEmpty()) {
            Log::warning('Cannot notify of an org-financed refund -- this organization has no admins.', [
                'transaction_id' => $transaction->id,
                'organization_id' => $transaction->organization_id,
            ]);

            return;
        }

        Notification::send($admins, new OrganizationFinancedTransactionRefundedNotification($transaction, $needsManualReview));
    }

    // SCRUM-533: what this action did for a charge, read back from its earnings and refunds (the organisation's
    // reconciliation page, CSV and invoice PDF) -- null when nothing was refunded or reversed.
    // - reversedAmount: the counsellors' shares reversed for the refund (by the refund itself, or by a failed payout
    //   that held them since -- the 2026-12-14 bugfix), null if none.
    // - needsManualReview: a refund succeeded but an earning still isn't reversed -- it was already claimed by or paid
    //   in a payout when the refund landed (the flag its notification carries), so a counsellor holds, or will be
    //   sent, money for a refunded charge.
    /**
     * @param  Collection<int, CounsellorEarning>  $earnings
     * @param  Collection<int, Refund>  $refunds
     * @return array{reversedAmount: ?int, needsManualReview: bool}|null
     */
    public static function outcome(Collection $earnings, Collection $refunds): ?array
    {
        $reversed = $earnings->filter(fn (CounsellorEarning $earning) => $earning->status === CounsellorEarningStatusEnum::reversed->value);
        $refunded = $refunds->contains(fn (Refund $refund) => $refund->status === RefundStatusEnum::success->value);
        $needsManualReview = $refunded && $reversed->count() < $earnings->count();

        if ($reversed->isEmpty() && ! $needsManualReview) {
            return null;
        }

        return [
            'reversedAmount' => $reversed->isEmpty() ? null : (int) $reversed->sum('net_amount'),
            'needsManualReview' => $needsManualReview,
        ];
    }
}
