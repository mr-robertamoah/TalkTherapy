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

// SCRUM-621 (SCRUM-593 M3; the product owner's decision): the ward is told whenever someone else pays for their place --
// "Your guardian <name> paid for <what>", with the amount (the ward sees it, as in their payment history). Sent by
// NotifyOfPaymentForWardAction once the payment has succeeded. Not named *Guardian*: it is to the ward, and a payments
// notice they can switch off (NotificationCategories).
//
// Only ids are saved (security review): the words are built from the live records (GuardianPayment), so an erased
// guardian leaves no name behind. The email uses the receipt's nameless label (it leaves the platform); the centre's
// entry the ward's own label (the counsellor's name on a 1:1 therapy, a group's start date).
class PaymentMadeForYouNotification extends Notification implements ShouldQueue, ShownInNotificationCenter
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
        $words = GuardianPayment::wardWords($this->transaction, email: true);

        return SimulatedPayments::labelMail((new MailMessage)
            ->subject(__('payments.guardian_paid.ward.subject'))
            ->greeting('Hello '.MailText::inline($notifiable->name).'!')
            ->line(MailText::inline(__($words['name'] ? 'payments.guardian_paid.ward.intro' : 'payments.guardian_paid.ward.intro_unnamed', [
                'name' => $words['name'],
                'amount' => Money::format($this->transaction->amount, $this->transaction->currency),
                'label' => $words['label'],
            ])))
            ->line(__('payments.guardian_paid.ward.no_action'))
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
        $words = $transaction ? GuardianPayment::wardWords($transaction, email: false) : ['name' => null, 'label' => __('payments.guardian_paid.a_place')];
        $body = __('payments.guardian_paid.ward.center_body');

        if (! empty($data['simulated'])) {
            $body .= ' '.SimulatedPayments::CENTER_NOTE;
        }

        return new NotificationEntry(
            __($words['name'] ? 'payments.guardian_paid.ward.center_title' : 'payments.guardian_paid.ward.center_title_unnamed', $words),
            $body,
            NotificationEntry::link('payments', []),
        );
    }
}
