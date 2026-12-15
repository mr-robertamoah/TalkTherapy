<?php

namespace App\Notifications;

use App\Enums\CounsellorEarningStatusEnum;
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

    // $earnings: snapshotted when flagged -- only what reconciling a payout needs (no client
    // identity, therapy/session names or refund reason).
    /**
     * @param  array<int, array{id: int, status: string, payoutReference: ?string, counsellorName: ?string}>  $earnings
     */
    public function __construct(private Transaction $transaction, private array $earnings)
    {
        $this->afterCommit();
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->error()
            ->subject('A Refunded Payment Needs Manual Review')
            ->greeting("Hello {$notifiable->name}!")
            ->line("Transaction \"{$this->transaction->reference}\" was refunded, but a counsellor's earning for it had already been paid out, or a payout for it is already in progress, so it could not be reversed automatically.");

        foreach ($this->earnings as $earning) {
            $mail->line(sprintf(
                'Earning #%d -- %s, payout %s, counsellor %s.',
                $earning['id'],
                $earning['status'] === CounsellorEarningStatusEnum::processing->value ? 'payout in progress' : 'paid out',
                $earning['payoutReference'] ?? '(none)',
                $earning['counsellorName'] ?? '(unknown)',
            ));
        }

        if (collect($this->earnings)->contains('status', CounsellorEarningStatusEnum::processing->value)) {
            $mail->line('If a payout in progress fails or has not been sent yet, its refunded earning is reversed automatically.');
        }

        return $mail
            ->line('Please decide how to recover any amount that has already been paid out.')
            ->line('Thank you for choosing to "TalkTherapy".');
    }

    public function toArray(object $notifiable): array
    {
        return [
            'transactionId' => $this->transaction->id,
            'counsellorEarningIds' => array_column($this->earnings, 'id'),
        ];
    }
}
