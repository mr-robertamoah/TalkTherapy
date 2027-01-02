<?php

namespace App\Actions\PaymentHistory;

use App\Actions\Action;
use App\Actions\Transaction\LoadTransactionSubjectsAction;
use App\Actions\Transaction\ResolveTransactionSubjectAction;
use App\Enums\RefundStatusEnum;
use App\Models\Refund;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Money;
use App\Support\PaymentSubjectLabel;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;

// SCRUM-531 (P3): what a client's PDF receipt (resources/views/pdf/receipt.blade.php) shows, or null when there is no
// receipt for this person. A receipt exists only for a payment that has one (Transaction::hasClientReceipt()), and only
// the person who paid it gets it: the lookup is scoped to their own payer_id (SCRUM-619 -- the client themselves, or a
// guardian who paid for their ward), so someone else's payment, a ward's own (even for their guardian), a missing id
// and an ineligible payment all look the same.
//
// It carries the same safe things a payment-history row does (PaymentHistoryRowResource): the reference, the date, the
// amount and currency, a PaymentSubjectLabel (never a therapy's or session's own `name`) and the refunds without their
// reason. For an anonymous therapy the label names no one (PaymentSubjectLabel::forReceipt()), so the only person on
// the receipt is its holder.
class GetPaymentReceiptAction extends Action
{
    /**
     * @return array<string, mixed>|null
     */
    public function execute(User $owner, int $transactionId): ?array
    {
        $transaction = Transaction::query()
            ->paidBy($owner)
            ->with(['refunds' => fn ($query) => $query->oldest('id')])
            ->find($transactionId);

        if (! $transaction?->hasClientReceipt()) {
            return null;
        }

        LoadTransactionSubjectsAction::new()->execute(new Collection([$transaction]));
        $subject = ResolveTransactionSubjectAction::new()->forTransaction($transaction);

        // Only refunds that went through count. No currency filter: a refund is always raised in its payment's currency
        // (RespondToRefundRequestAction copies it), so every row listed below adds up to the total.
        $refunded = $transaction->refunds
            ->filter(fn (Refund $refund) => $refund->status === RefundStatusEnum::success->value)
            ->sum('amount');

        return [
            // SCRUM-564 (SCRUM-561): a simulated payment's receipt says so -- its title, a notice and its footer.
            'simulated' => (bool) $transaction->is_simulated,
            'holder' => $owner->name ?: $owner->username,
            'reference' => $transaction->reference,
            'paidOn' => self::day($transaction->created_at),
            'issuedOn' => self::day(now()),
            'subjectLabel' => PaymentSubjectLabel::forReceipt($subject) ?? __('payments.receipt.pdf.unknown_subject'),
            'amount' => self::money($transaction->amount, $transaction->currency),
            'currency' => $transaction->currency,
            'refunds' => $transaction->refunds->map(fn (Refund $refund) => [
                'status' => in_array($refund->status, RefundStatusEnum::values(), true) ? __('payments.refund.'.$refund->status) : __('payments.refund.unknown'),
                'amount' => self::money($refund->amount, $refund->currency),
                // A refund that went through is dated when it completed; any other, when it was approved.
                'on' => self::day($refund->status === RefundStatusEnum::success->value ? ($refund->updated_at ?? $refund->created_at) : $refund->created_at),
            ])->values()->all(),
            'refunded' => $refunded > 0 ? self::money($refunded, $transaction->currency) : null,
            // Never below zero, whatever the refund rows add up to.
            'net' => $refunded > 0 ? self::money(max(0, $transaction->amount - $refunded), $transaction->currency) : null,
        ];
    }

    private static function day(?\DateTimeInterface $at): ?string
    {
        return $at ? Carbon::instance($at)->translatedFormat('j F Y') : null;
    }

    private static function money(int $minor, string $currency): string
    {
        return Money::format($minor, $currency);
    }
}
