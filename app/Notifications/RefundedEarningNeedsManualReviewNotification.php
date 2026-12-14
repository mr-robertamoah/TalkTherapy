<?php

namespace App\Notifications;

use App\Models\Transaction;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

// Bugfix (2026-12-14): sent to 2 random platform admins (mirrors RefundExecutionFailedNotification)
// when ReconcileRefundedTransactionEarningsAction finds a refunded transaction's earning already
// claimed by a payout (PROCESSING) or paid out (PAID_OUT) -- neither is changed automatically, so a
// person has to decide how to recover it. Platform admins, not just the org's (when org-financed):
// payouts are theirs to handle, and a client-paid refund has no org to tell at all.
class RefundedEarningNeedsManualReviewNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  array<int, int>  $earningIds
     */
    public function __construct(private Transaction $transaction, private array $earningIds)
    {
        $this->afterCommit();
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->error()
            ->subject('A Refunded Payment Needs Manual Review')
            ->greeting("Hello {$notifiable->name}!")
            ->line("Transaction \"{$this->transaction->reference}\" was refunded, but a counsellor's earning for it had already been paid out, or a payout for it is already in progress, so it could not be reversed automatically.")
            ->line('Counsellor earning(s): '.implode(', ', $this->earningIds).'.')
            ->line('If that payout fails, the earning is reversed automatically. Otherwise, please decide how to recover it.')
            ->line('Thank you for choosing to "TalkTherapy".');
    }

    public function toArray(object $notifiable): array
    {
        return [
            'transactionId' => $this->transaction->id,
            'counsellorEarningIds' => $this->earningIds,
        ];
    }
}
