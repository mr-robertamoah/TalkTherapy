<?php

namespace App\Notifications;

use App\Contracts\ShownInNotificationCenter;
use App\Models\Transaction;
use App\Support\NotificationEntry;
use App\Support\SimulatedPayments;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

// SCRUM-612 (security review L2): sent to every admin of the organisation whose card charge was refused because the price
// changed (PRICE_CHANGED) when its automatic refund FAILS -- the money is the organisation's, so it is told, not only the
// platform administrators (RefundExecutionFailedNotification). The counterpart of
// OrganizationFinancedTransactionRefundedNotification (a completed refund), sent the same way by RecordRefundStatusAction.
// Always sent, and sent even while organisations are off (OrganizationsFeature::SENT_EVEN_WHILE_OFF): money already moved.
//
// SCRUM-595: $reason says why the charge was refused -- 'price_changed', or 'already_paid' (the member's group place was
// already paid for) -- as PaymentRefundedAfterPriceChangeNotification does; kept on the saved data for the centre.
class OrganizationFinancedRefundFailedNotification extends Notification implements ShouldQueue, ShownInNotificationCenter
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
        $mail = (new MailMessage)
            ->error()
            ->subject(__('payments.organisation_refund_failed.subject'))
            ->greeting("Hello {$notifiable->name}!")
            ->line(__($this->reason === 'already_paid' ? 'payments.organisation_refund_failed.intro_already_paid' : 'payments.organisation_refund_failed.intro', ['reference' => $this->transaction->reference]))
            ->line(__('payments.organisation_refund_failed.follow_up'));

        return SimulatedPayments::labelMail($mail->action('Go Home', url(''))->line('Thank you for choosing to "TalkTherapy".'), (bool) $this->transaction->is_simulated);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'transactionId' => $this->transaction->id,
            ...($this->reason === 'already_paid' ? ['reason' => 'already_paid'] : []),
            ...($this->transaction->is_simulated ? ['simulated' => true] : []),
        ];
    }

    // In the notification center -- from the saved data only, never more than the email.
    public static function present(array $data): NotificationEntry
    {
        $message = __(($data['reason'] ?? null) === 'already_paid' ? 'payments.organisation_refund_failed.center_body_already_paid' : 'payments.organisation_refund_failed.center_body');

        if (! empty($data['simulated'])) {
            $message .= ' Payments are simulated on this server: no money moved.';
        }

        return new NotificationEntry(__('payments.organisation_refund_failed.center_title'), $message, NotificationEntry::link('organizations.mine.dashboard', []));
    }
}
