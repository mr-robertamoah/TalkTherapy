<?php

namespace App\Notifications;

use App\Contracts\ShownInNotificationCenter;
use App\Models\Refund;
use App\Support\GuardianPayment;
use App\Support\MailText;
use App\Support\Money;
use App\Support\NotificationEntry;
use App\Support\SimulatedPayments;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

// SCRUM-621 (SCRUM-593 M3): the ward is told when a payment a guardian made for their place is refunded (the refund
// completed -- RecordRefundStatusAction). The money went back to the guardian, who asked for it (only the payer may) and
// is told separately (RefundSucceededNotification). Only for a payment that was accepted: one refused automatically
// (price changed, already paid) never covered the ward's place, and the ward was never told of it. Like every refund,
// it doesn't change the ward's access. A payments notice (NotificationCategories).
//
// Only ids are saved (security review): the words are built from the live records (GuardianPayment). The email uses
// the receipt's nameless label; the centre's entry the ward's own label.
class PaymentForYouRefundedNotification extends Notification implements ShouldQueue, ShownInNotificationCenter
{
    use Queueable;

    public function __construct(private Refund $refund)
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
        $simulated = (bool) $this->refund->is_simulated;
        $transaction = $this->refund->transaction;
        $words = $transaction ? GuardianPayment::wardWords($transaction, email: true) : ['name' => null, 'label' => __('payments.guardian_paid.a_place')];

        $mail = (new MailMessage)
            ->subject(__('payments.guardian_paid.refunded.subject'))
            ->greeting('Hello '.MailText::inline($notifiable->name).'!')
            ->line(MailText::inline(__($words['name'] ? 'payments.guardian_paid.refunded.intro' : 'payments.guardian_paid.refunded.intro_unnamed', [
                ...$words,
                'amount' => Money::format($this->refund->amount, $this->refund->currency),
            ])));

        if ($simulated) {
            $mail->line(SimulatedPayments::REFUND_NOTICE);
        }

        return SimulatedPayments::labelMail($mail
            ->line(__('payments.guardian_paid.refunded.access'))
            ->action(__('payments.guardian_paid.action'), route('payments'))
            ->line('Thank you for choosing to "TalkTherapy".'), $simulated);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'refundId' => $this->refund->id,
            'transactionId' => $this->refund->transaction_id,
            ...($this->refund->is_simulated ? ['simulated' => true] : []),
        ];
    }

    // In the notification center -- built now from the saved id (GuardianPayment), never a saved name.
    public static function present(array $data): NotificationEntry
    {
        $transaction = GuardianPayment::find($data['transactionId'] ?? null);
        $label = $transaction ? GuardianPayment::wardWords($transaction, email: false)['label'] : __('payments.guardian_paid.a_place');
        $body = __('payments.guardian_paid.refunded.center_body', ['label' => $label]);

        if (! empty($data['simulated'])) {
            $body .= ' '.SimulatedPayments::CENTER_NOTE;
        }

        return new NotificationEntry(__('payments.guardian_paid.refunded.center_title'), $body, NotificationEntry::link('payments', []));
    }
}
