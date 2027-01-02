<?php

namespace App\Notifications;

use App\Contracts\ShownInNotificationCenter;
use App\Models\Transaction;
use App\Support\GuardianPayment;
use App\Support\MailText;
use App\Support\Money;
use App\Support\NotificationEntry;
use App\Support\SimulatedPayments;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

// SCRUM-621 (SCRUM-593 M3): the guardian's confirmation of a payment they made for their ward's place (sent by
// NotifyOfPaymentForWardAction once it has succeeded). It names the ward only while the guardian is still the ward's
// guardian that counts and the ward a minor -- otherwise "a former ward's place" (SCRUM-534's rule, as the guardian's
// own payment history). A payment started while the guardianship counted still counts if it ended mid-checkout
// (SCRUM-620), so this can happen at once. A payments notice the guardian can switch off (NotificationCategories).
//
// Only ids are saved (security review): the words are built from the live records (GuardianPayment), so the centre's
// entry stops naming the ward once the guardianship ends, and an erased ward leaves no name behind. The email uses the
// receipt's nameless label (no counsellor); the centre's entry the full label while the guardianship counts.
class PaymentForWardConfirmedNotification extends Notification implements ShouldQueue, ShownInNotificationCenter
{
    use Queueable;

    public function __construct(private Transaction $transaction)
    {
        $this->afterCommit();
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        $via = ['database'];

        if ($notifiable->email_verified_at) {
            $via[] = 'mail';
        }

        return $via;
    }

    public function toMail(object $notifiable): MailMessage
    {
        $words = GuardianPayment::payerWords($this->transaction, email: true);
        $named = $words['ward'] !== null;

        return SimulatedPayments::labelMail((new MailMessage)
            ->subject(__($named ? 'payments.guardian_paid.payer.subject' : 'payments.guardian_paid.payer.subject_former'))
            ->greeting('Hello '.MailText::inline($notifiable->name).'!')
            ->line(MailText::inline(__($named ? 'payments.guardian_paid.payer.intro' : 'payments.guardian_paid.payer.intro_former', [
                'amount' => Money::format($this->transaction->amount, $this->transaction->currency),
                'ward' => $words['ward'],
                'label' => $words['label'],
                'reference' => $this->transaction->reference,
            ])))
            ->line(__('payments.guardian_paid.payer.receipt'))
            ->action(__('payments.guardian_paid.action'), route('payments'))
            ->line('Thank you for choosing to "TalkTherapy".'), (bool) $this->transaction->is_simulated);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'transactionId' => $this->transaction->id,
            ...($this->transaction->is_simulated ? ['simulated' => true] : []),
        ];
    }

    // In the notification center -- built now from the saved id (GuardianPayment), never a saved name.
    public static function present(array $data): NotificationEntry
    {
        $transaction = GuardianPayment::find($data['transactionId'] ?? null);
        $words = $transaction ? GuardianPayment::payerWords($transaction, email: false) : ['ward' => null, 'label' => __('payments.guardian_paid.a_place')];
        $body = $words['label'].'.';

        if (! empty($data['simulated'])) {
            $body .= ' '.SimulatedPayments::CENTER_NOTE;
        }

        return new NotificationEntry(
            __($words['ward'] !== null ? 'payments.guardian_paid.payer.center_title' : 'payments.guardian_paid.payer.center_title_former', ['ward' => $words['ward']]),
            $body,
            NotificationEntry::link('payments', []),
        );
    }
}
