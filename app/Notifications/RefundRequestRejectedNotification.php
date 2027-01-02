<?php

namespace App\Notifications;

use App\Contracts\ShownInNotificationCenter;
use App\Models\Request;
use App\Models\Transaction;
use App\Support\GuardianPayment;
use App\Support\NotificationEntry;
use App\Support\SimulatedPayments;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

// TT-7.7c/SCRUM-251: sent to the client immediately on reject -- a reject is this request's own
// final word (no further "outcome" step is coming later the way accept has, via TT-7.7d/e), so
// unlike accept it can't wait for a later notification to explain what happened.
class RefundRequestRejectedNotification extends Notification implements ShouldQueue, ShownInNotificationCenter
{
    use Queueable;

    public function __construct(private Request $request)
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
        $transaction = $this->request->for;
        $reason = $this->request->data['rejectionReason'] ?? null;

        // SCRUM-568 (SCRUM-561 M6): a simulated payment's request is said to be one.
        $simulated = (bool) $transaction->is_simulated;

        $mail = (new MailMessage)
            ->error()
            ->subject('Your Refund Request Was Declined')
            ->greeting("Hello {$notifiable->name}!")
            ->line("Your refund request for transaction \"{$transaction->reference}\" has been declined.");

        if ($reason) {
            // SCRUM-254: escaped app-wide (Markdown::withSecuredEncoding in AppServiceProvider).
            $mail->line('Reason given: '.$reason);
        }

        // SCRUM-569 (M7): the shared label (subject prefix, first line) says the payment was simulated.
        return SimulatedPayments::labelMail($mail
            // SCRUM-621 (SCRUM-593): a guardian asked about a payment for their ward's place -- the access is the ward's.
            ->line($transaction instanceof Transaction && GuardianPayment::applies($transaction)
                ? __('payments.guardian_paid.payer_declined_access')
                : 'Your access to the platform and your therapy is completely unaffected by this decision.')
            ->action('Go Home', url(''))
            ->line('Thank you for choosing to "TalkTherapy".'), $simulated);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'requestId' => $this->request->id,
            'transactionId' => $this->request->for_id,
            // SCRUM-568: only on a simulated one, so a real one's stored data is unchanged.
            ...($this->request->for?->is_simulated ? ['simulated' => true] : []),
            // SCRUM-621: paid for someone else (a ward) -- the centre's entry speaks of their access, not the payer's.
            ...($this->request->for instanceof Transaction && GuardianPayment::applies($this->request->for) ? ['forSomeoneElse' => true] : []),
        ];
    }

    // SCRUM-39 (TT-5.4b): in the notification center -- from the saved ids only, never more than the email.
    public static function present(array $data): NotificationEntry
    {
        return new NotificationEntry(
            ! empty($data['simulated']) ? 'Your simulated refund request was declined' : 'Your refund request was declined',
            ! empty($data['forSomeoneElse']) ? __('payments.guardian_paid.payer_access_short') : 'Your access to the platform and your therapy is unaffected.',
        );
    }
}
