<?php

namespace App\Actions\PaymentHistory;

use App\Actions\Action;
use App\Actions\Transaction\LoadTransactionSubjectsAction;
use App\Actions\Transaction\ResolveTransactionSubjectAction;
use App\Enums\RefundStatusEnum;
use App\Enums\TransactionStatusEnum;
use App\Models\GroupTherapy;
use App\Models\Refund;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use App\Support\PaymentSubjectLabel;
use Illuminate\Database\Eloquent\Collection;

// SCRUM-531 (P3): what a client's PDF receipt (resources/views/pdf/receipt.blade.php) shows, or null when there is no
// receipt for this person. A receipt exists only for a successful payment the person made themselves, for a therapy,
// session or group place (isEligible()). Only the account owner gets one: the lookup is scoped to their own user_id, so
// someone else's payment, a ward's (even for their guardian), a missing id and an ineligible payment all look the same.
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
            ->where('user_id', $owner->id)
            ->with(['refunds' => fn ($query) => $query->oldest('id')])
            ->find($transactionId);

        if (! $transaction || ! self::isEligible($transaction)) {
            return null;
        }

        LoadTransactionSubjectsAction::new()->execute(new Collection([$transaction]));

        $for = $transaction->for;
        $subject = $for instanceof Therapy || $for instanceof GroupTherapy || $for instanceof Session
            ? ResolveTransactionSubjectAction::new()->execute($for)
            : null;

        $refunded = $transaction->refunds
            ->filter(fn (Refund $refund) => $refund->status === RefundStatusEnum::success->value && $refund->currency === $transaction->currency)
            ->sum('amount');

        return [
            'holder' => $owner->name ?: $owner->username,
            'reference' => $transaction->reference,
            'paidOn' => $transaction->created_at->format('j F Y'),
            'issuedOn' => now()->format('j F Y'),
            'subjectLabel' => PaymentSubjectLabel::forReceipt($subject) ?? __('payments.receipt.pdf.unknown_subject'),
            'amount' => self::money($transaction->amount, $transaction->currency),
            'currency' => $transaction->currency,
            'refunds' => $transaction->refunds->map(fn (Refund $refund) => [
                'status' => in_array($refund->status, RefundStatusEnum::values(), true) ? __('payments.refund.'.$refund->status) : __('payments.refund.unknown'),
                'amount' => self::money($refund->amount, $refund->currency),
                'on' => $refund->created_at?->format('j F Y'),
            ])->values()->all(),
            'refunded' => $refunded > 0 ? self::money($refunded, $transaction->currency) : null,
            'net' => $refunded > 0 ? self::money(max(0, $transaction->amount - $refunded), $transaction->currency) : null,
        ];
    }

    // The one rule for "this payment has a receipt": it succeeded, the person paid it themselves (an organisation's
    // payment is the organisation's terms, never shown to the member -- SCRUM-530), and it was for a therapy, session
    // or group place. PaymentHistoryRowResource sends it as `receiptAvailable`.
    public static function isEligible(Transaction $transaction): bool
    {
        return $transaction->status === TransactionStatusEnum::success->value
            && is_null($transaction->organization_id)
            && in_array($transaction->for_type, GetUserTransactionHistoryAction::SUBJECT_TYPES, true);
    }

    private static function money(int $minor, string $currency): string
    {
        return $currency.' '.number_format($minor / 100, 2);
    }
}
