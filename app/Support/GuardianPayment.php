<?php

namespace App\Support;

use App\Actions\Transaction\ResolveTransactionSubjectAction;
use App\Models\Transaction;
use App\Models\User;

// SCRUM-621 (SCRUM-593 M3): the one set of rules for a payment a guardian made with their own card for someone else's
// place (their ward's) -- shared by its payment-history row (PaymentHistoryRowResource), the admin refund lists
// (paidFor) and the three notices about it (PaymentMadeForYouNotification, PaymentForWardConfirmedNotification,
// PaymentForYouRefundedNotification):
// - applies(): a guardian paid for someone else (never an organisation's charge -- its payer is the member);
// - a person is named only while their account exists and isn't erased (nameOf);
// - the payer is told the ward's name and the usual subject label only while they are still the ward's guardian that
//   counts and the ward a minor (SCRUM-534's rule, payerStillGuards -- the payment history asks the same for a whole page
//   at once, GetUserTransactionHistoryAction; a test keeps the two in agreement); otherwise "a former ward" and the
//   receipt's nameless label (no counsellor -- PaymentSubjectLabel::forReceipt);
// - (security review L2) an email always uses the receipt's nameless label: it leaves the platform, as a receipt does
//   (SCRUM-531). The in-app notification centre may use the full label under the rules above.
// The notices save only ids: their words are built from the live records each time (the centre's entries too), so an
// erased account leaves no name behind and the guardian's entry follows the guardianship as it is now.
final class GuardianPayment
{
    public static function applies(?Transaction $transaction): bool
    {
        return $transaction !== null && is_null($transaction->organization_id) && $transaction->paidForSomeoneElse();
    }

    // A person's name for a label -- none for an account that is deleted or erased (the label goes nameless).
    public static function nameOf(?User $person): ?string
    {
        return $person && ! $person->trashed() && ! $person->anonymised_at ? $person->name : null;
    }

    // The payment a notice is about, from its saved id, with who paid and whose place it is (deleted accounts too).
    public static function find(mixed $transactionId): ?Transaction
    {
        if (! is_int($transactionId) && ! (is_string($transactionId) && ctype_digit($transactionId))) {
            return null;
        }

        return Transaction::query()
            ->with(['payer' => fn ($query) => $query->withTrashed(), 'user' => fn ($query) => $query->withTrashed()])
            ->find((int) $transactionId);
    }

    // Whether the payer is, now, still the beneficiary's guardian that counts while they are a minor (both accounts still
    // there). Reads the people as loaded, else loads them (deleted ones too).
    public static function payerStillGuards(Transaction $transaction): bool
    {
        $payer = self::payerOf($transaction);
        $ward = self::wardOf($transaction);

        return $payer !== null && $ward !== null && ! $payer->trashed() && ! $ward->trashed()
            && $payer->isActiveGuardianOfMinor($ward);
    }

    // What the ward is told: their guardian's name (null once that account is gone or erased) and what was paid for.
    public static function wardWords(Transaction $transaction, bool $email): array
    {
        return ['name' => self::nameOf(self::payerOf($transaction)), 'label' => self::label($transaction, nameless: $email)];
    }

    // What the payer is told: the ward's name while they still guard them (else null: "a former ward") and what was paid
    // for -- the full label only then, and never in an email.
    public static function payerWords(Transaction $transaction, bool $email): array
    {
        $ward = self::payerStillGuards($transaction) ? self::nameOf(self::wardOf($transaction)) : null;

        return ['ward' => $ward, 'label' => self::label($transaction, nameless: $email || $ward === null)];
    }

    // SCRUM-621: whose place a payment a guardian made was, for administrators (RefundRequestResource,
    // AdminFailedRefundResource) -- name and username only, deleted accounts too; null for anyone's own payment.
    public static function paidFor(?Transaction $transaction): ?array
    {
        return self::applies($transaction) ? NarrowUserProjection::of(self::wardOf($transaction)) : null;
    }

    private static function label(Transaction $transaction, bool $nameless): string
    {
        $subject = ResolveTransactionSubjectAction::new()->forTransaction($transaction);

        return ($nameless ? PaymentSubjectLabel::forReceipt($subject) : PaymentSubjectLabel::forSubject($subject))
            ?? __('payments.guardian_paid.a_place');
    }

    private static function payerOf(Transaction $transaction): ?User
    {
        return $transaction->relationLoaded('payer') ? $transaction->payer : $transaction->payer()->withTrashed()->first();
    }

    private static function wardOf(Transaction $transaction): ?User
    {
        return $transaction->relationLoaded('user') ? $transaction->user : $transaction->user()->withTrashed()->first();
    }
}
