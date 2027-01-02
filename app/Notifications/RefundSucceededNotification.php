<?php

namespace App\Notifications;

use App\Contracts\ShownInNotificationCenter;
use App\Models\Refund;
use App\Support\GuardianPayment;
use App\Support\Money;
use App\Support\NotificationEntry;
use App\Support\SimulatedPayments;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

// TT-7.7e/SCRUM-253: sent to the client once RecordRefundStatusAction records the refund as
// SUCCESS -- the "outcome" step TT-7.7d's own approve-time notification (accept has none) and
// TT-7.7c's reject-time RefundRequestRejectedNotification were both deliberately left for. Must
// explicitly state platform/therapy access is unaffected (product-owner-mandated, mental-health
// trust requirement -- a client must never wonder if a refund means they've lost access to their
// counsellor), mirroring RefundRequestRejectedNotification's own identical line.
class RefundSucceededNotification extends Notification implements ShouldQueue, ShownInNotificationCenter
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
        $amount = Money::format($this->refund->amount, $this->refund->currency);
        $transaction = $this->refund->transaction;

        // SCRUM-568 (SCRUM-561 M6): a simulated refund is said to be one -- never described as money sent back.
        $simulated = (bool) $this->refund->is_simulated;

        $mail = (new MailMessage)
            ->subject('Your Refund Has Been Processed')
            ->greeting("Hello {$notifiable->name}!")
            ->line("Your refund of {$amount} for transaction \"{$transaction->reference}\" has been processed.");

        if ($simulated) {
            $mail->line(SimulatedPayments::REFUND_NOTICE);
        }

        // SCRUM-612: a payment refused because the price changed unlocked nothing, so "access unaffected" would mislead.
        // SCRUM-621 (SCRUM-593): a guardian's refund of a payment for their ward's place -- the access is the ward's.
        if (! $transaction?->wasRefusedForPriceChange()) {
            $mail->line(GuardianPayment::applies($transaction)
                ? __('payments.guardian_paid.payer_refund_access')
                : 'Your access to the platform and your therapy is completely unaffected by this refund.');
        }

        // SCRUM-569 (M7): the shared label (subject prefix, first line).
        return SimulatedPayments::labelMail($mail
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
            // SCRUM-568: whether the refund was simulated (no money moved) -- only on a simulated one, so a real one's
            // stored data is unchanged.
            ...($this->refund->is_simulated ? ['simulated' => true] : []),
        ];
    }

    // SCRUM-39 (TT-5.4b): in the notification center -- from the saved ids only, never more than the email.
    public static function present(array $data): NotificationEntry
    {
        return ! empty($data['simulated'])
            ? new NotificationEntry('Your simulated refund has been processed', SimulatedPayments::CENTER_NOTE)
            : new NotificationEntry('Your refund has been processed');
    }
}
