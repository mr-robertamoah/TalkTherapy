<?php

namespace App\Notifications;

use App\Contracts\ShownInNotificationCenter;
use App\Models\Refund;
use App\Support\GuardianPayment;
use App\Support\NotificationEntry;
use App\Support\SimulatedPayments;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

// TT-7.7e/SCRUM-253: the client-facing counterpart to RefundExecutionFailedNotification (which is
// admin-only, and stays that way). Deliberately generic -- no gateway-response text is
// interpolated here, since that's internal/operational detail for admins to investigate, not
// something a client needs (or should have to parse) to understand what happened next. Must
// explicitly state platform/therapy access is unaffected, mirroring
// RefundRequestRejectedNotification/RefundSucceededNotification's own identical line.
class RefundFailedNotification extends Notification implements ShouldQueue, ShownInNotificationCenter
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
        $transaction = $this->refund->transaction;
        // SCRUM-568 (SCRUM-561 M6): a simulated refund moved no money, and no administrator is told of its failure.
        $simulated = (bool) $this->refund->is_simulated;

        $mail = (new MailMessage)
            ->error()
            ->subject('We Could Not Process Your Refund')
            ->greeting("Hello {$notifiable->name}!");

        if ($simulated) {
            $mail->line("Your simulated refund for transaction \"{$transaction->reference}\" could not be completed.")
                ->line(SimulatedPayments::REFUND_NOTICE);
        } else {
            $mail->line("We were unable to complete your refund for transaction \"{$transaction->reference}\". Our team has been notified and will follow up with you directly.");
        }

        // SCRUM-612: a payment refused because the price changed unlocked nothing, so "access unaffected" would mislead.
        // SCRUM-621 (SCRUM-593): a guardian's refund of a payment for their ward's place -- the access is the ward's.
        if (! $transaction?->wasRefusedForPriceChange()) {
            $mail->line(GuardianPayment::applies($transaction)
                ? __('payments.guardian_paid.payer_access_short')
                : 'Your access to the platform and your therapy is completely unaffected.');
        }

        // SCRUM-569 (M7): the shared label (subject prefix, first line).
        return SimulatedPayments::labelMail($mail
            ->action('Go Home', url(''))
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
            // SCRUM-568: only on a simulated one, so a real one's stored data is unchanged.
            ...($this->refund->is_simulated ? ['simulated' => true] : []),
            // SCRUM-621: paid for someone else (a ward) -- the centre's entry speaks of their access, not the payer's.
            ...(GuardianPayment::applies($this->refund->transaction) ? ['forSomeoneElse' => true] : []),
        ];
    }

    // SCRUM-39 (TT-5.4b): in the notification center -- from the saved ids only, never more than the email.
    public static function present(array $data): NotificationEntry
    {
        $access = ! empty($data['forSomeoneElse']) ? __('payments.guardian_paid.payer_access_short') : 'Your access is unaffected.';

        return ! empty($data['simulated'])
            ? new NotificationEntry('Your simulated refund could not be processed', SimulatedPayments::CENTER_NOTE.' '.$access)
            : new NotificationEntry('We could not process your refund', 'Our team will follow up with you. '.$access);
    }
}
