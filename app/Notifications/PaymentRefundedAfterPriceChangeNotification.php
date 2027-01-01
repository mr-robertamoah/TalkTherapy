<?php

namespace App\Notifications;

use App\Contracts\ShownInNotificationCenter;
use App\Models\Transaction;
use App\Support\Money;
use App\Support\NotificationEntry;
use App\Support\SimulatedPayments;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

// SCRUM-612: sent to the payer when a payment came back successful after the price changed under it
// (RefundPaymentAfterPriceChangeAction): it was not accepted, it is being refunded in full, and they should pay the new
// price. Always sent (NotificationCategories): it is about money taken and given back, and about why nothing unlocked.
//
// An organisation's charge for the member says so and never shows its amount (the organisation's terms with the
// counsellors -- SCRUM-530's rule); the money goes back to the organisation, whose admins are told when the refund
// completes (ReconcileOrgFinancedRefundAction).
//
// SCRUM-595: $reason 'already_paid' -- a group place's payment refused because that place was already paid for (by the
// member or their organisation); worded from payments.already_paid_refund.*. Kept on the saved data for the centre.
class PaymentRefundedAfterPriceChangeNotification extends Notification implements ShouldQueue, ShownInNotificationCenter
{
    use Queueable;

    public function __construct(private Transaction $transaction, private string $reason = 'price_changed')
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
        $byOrganisation = ! is_null($this->transaction->organization_id);
        $reference = $this->transaction->reference;

        if ($this->reason === 'already_paid') {
            return SimulatedPayments::labelMail((new MailMessage)
                ->subject(__('payments.already_paid_refund.subject'))
                ->greeting("Hello {$notifiable->name}!")
                ->line($byOrganisation
                    ? __('payments.already_paid_refund.organisation_intro', ['reference' => $reference])
                    : __('payments.already_paid_refund.intro', ['amount' => Money::format($this->transaction->amount, $this->transaction->currency), 'reference' => $reference]))
                ->line($byOrganisation ? __('payments.already_paid_refund.organisation_refunding') : __('payments.price_changed_refund.refunding'))
                ->line(__('payments.already_paid_refund.no_change'))
                ->action(__('payments.price_changed_refund.action'), route('payments'))
                ->line('Thank you for choosing to "TalkTherapy".'), (bool) $this->transaction->is_simulated);
        }

        $mail = (new MailMessage)
            ->subject(__('payments.price_changed_refund.subject'))
            ->greeting("Hello {$notifiable->name}!");

        if ($byOrganisation) {
            $mail->line(__('payments.price_changed_refund.organisation_intro', ['reference' => $reference]))
                ->line(__('payments.price_changed_refund.organisation_refunding'))
                ->line(__('payments.price_changed_refund.organisation_no_access'));
        } else {
            $mail->line(__('payments.price_changed_refund.intro', [
                'amount' => Money::format($this->transaction->amount, $this->transaction->currency),
                'reference' => $reference,
            ]))
                ->line(__('payments.price_changed_refund.refunding'))
                ->line(__('payments.price_changed_refund.no_access'));
        }

        return SimulatedPayments::labelMail($mail
            ->action(__('payments.price_changed_refund.action'), route('payments'))
            ->line('Thank you for choosing to "TalkTherapy".'), (bool) $this->transaction->is_simulated);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'transactionId' => $this->transaction->id,
            ...($this->reason === 'already_paid' ? ['reason' => 'already_paid'] : []),
            ...(! is_null($this->transaction->organization_id) ? ['byOrganisation' => true] : []),
            ...($this->transaction->is_simulated ? ['simulated' => true] : []),
        ];
    }

    // In the notification center -- from the saved data only, never more than the email.
    public static function present(array $data): NotificationEntry
    {
        $alreadyPaid = ($data['reason'] ?? null) === 'already_paid';
        $body = match (true) {
            $alreadyPaid => __('payments.already_paid_refund.center_body'),
            ! empty($data['byOrganisation']) => __('payments.price_changed_refund.center_body_organisation'),
            default => __('payments.price_changed_refund.center_body'),
        };

        if (! empty($data['simulated'])) {
            $body .= ' Payments are simulated on this server: no money moved.';
        }

        return new NotificationEntry(__($alreadyPaid ? 'payments.already_paid_refund.center_title' : 'payments.price_changed_refund.center_title'), $body, NotificationEntry::link('payments', []));
    }
}
