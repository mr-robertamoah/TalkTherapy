<?php

namespace App\Notifications;

use App\Models\Request as ModelsRequest;
use App\Support\Money;
use App\Support\SimulatedPayments;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

// TT-7.7b/SCRUM-250: sent to 2 random platform admins (mirrors
// OrganizationBillingSuspensionMayBeResolvedNotification/PayoutFailedNotification's own
// AppService::alertAdminsOfFailedJob-style convention) when a client asks for a refund -- refund
// requests have no single targeted `to` (any admin may respond), so there is no one specific
// recipient the way a compensation-change proposal has.
class RefundRequestedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(private ModelsRequest $request)
    {
        $this->afterCommit();
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $transaction = $this->request->for;
        $reason = $this->request->data['reason'] ?? '';

        // SCRUM-568 (SCRUM-561 M6): a simulated payment's refund still waits on an administrator (testers see every
        // step), but is said to be simulated: approving it moves no money and sends nothing to Paystack.
        $simulated = (bool) $transaction->is_simulated;

        $mail = (new MailMessage)
            ->subject('A Client Has Requested a Refund')
            ->greeting("Hello {$notifiable->name}!")
            ->line("A client has requested a refund for transaction \"{$transaction->reference}\" (".Money::format($transaction->amount, $transaction->currency).').');

        if ($simulated) {
            // SCRUM-569: only what the shared label (no money moves) doesn't say.
            $mail->line('Approving it still runs every step of the refund, so please answer it as you would a real one.');
        }

        // SCRUM-569 (M7): the shared label (subject prefix, first line).
        return SimulatedPayments::labelMail($mail
            // SCRUM-254: escaped app-wide (Markdown::withSecuredEncoding in AppServiceProvider).
            ->line('Reason given: '.$reason)
            // TT-7.7c/SCRUM-251: the review queue this notification was waiting on now exists.
            ->action('Review Refund Requests', route('administrator.refund_requests'))
            ->line('Thank you for choosing to "TalkTherapy".'), $simulated);
    }

    public function toArray(object $notifiable): array
    {
        return [
            'requestId' => $this->request->id,
            'transactionId' => $this->request->for_id,
            // SCRUM-568: only on a simulated one, so a real one's stored data is unchanged.
            ...($this->request->for?->is_simulated ? ['simulated' => true] : []),
        ];
    }
}
