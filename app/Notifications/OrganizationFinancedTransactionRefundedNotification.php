<?php

namespace App\Notifications;

use App\Contracts\ShownInNotificationCenter;
use App\Models\Transaction;
use App\Support\NotificationEntry;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

// TT-7.3b-g/SCRUM-239: sent to every admin of the org that financed $transaction, once
// ReconcileOrgFinancedRefundAction has reconciled its earning(s) -- mirrors
// NotifyCompensationRequestRecipientAction's precedent of notifying every admin of an Organization
// recipient, not a single one.
class OrganizationFinancedTransactionRefundedNotification extends Notification implements ShouldQueue, ShownInNotificationCenter
{
    use Queueable;

    // $needsManualReview: true when at least one of the transaction's earnings was already
    // PAID_OUT, or already claimed by an in-flight payout (PROCESSING), by the time this
    // reconciliation ran -- neither can be safely auto-reversed (reviewer/security-engineer
    // finding: PROCESSING is claimed by a specific CounsellorPayout whose amount is fixed and whose
    // transfer may already be in flight), so the org needs to know manual follow-up is required,
    // distinct from the ordinary case where reversal fully covered it.
    public function __construct(private Transaction $transaction, private bool $needsManualReview)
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
        // SCRUM-568 (SCRUM-561 M6): a simulated charge's refund is said to be one -- no money moved either way, so a
        // paid-out earning needs no recovery.
        $simulated = (bool) $this->transaction->is_simulated;

        $mail = (new MailMessage)
            ->subject($simulated ? 'Simulated Financed Payment Refunded' : 'Financed Payment Refunded')
            ->greeting("Hello {$notifiable->name}!")
            ->line("A session, therapy or group place your organization financed (reference {$this->transaction->reference}) has been refunded.");

        if ($simulated) {
            $mail->line('Payments are simulated on this server, so this charge and its refund were simulated: no money was taken from your organisation or sent back.');
        }

        if ($simulated && $this->needsManualReview) {
            $mail->line('A counsellor\'s simulated earning for this had already been "paid out" (simulated: not sent), so it was left as it is. Nothing needs following up.');
        } elseif ($this->needsManualReview) {
            $mail->error()->line('A counsellor\'s earning for this has already been paid out, or a payout is already in progress for it, and could not be automatically reversed -- this needs manual follow-up.');
        } else {
            $mail->line('The pending counsellor earnings for this have been reversed.');
        }

        return $mail->action('Go Home', url(''))->line("Thank you for choosing to 'TalkTherapy'.");
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'transactionId' => $this->transaction->id,
            'needsManualReview' => $this->needsManualReview,
            // SCRUM-568: only on a simulated one, so a real one's stored data is unchanged.
            ...($this->transaction->is_simulated ? ['simulated' => true] : []),
        ];
    }

    // SCRUM-39 (TT-5.4b): in the notification center -- from the saved ids only, never more than the email.
    public static function present(array $data): NotificationEntry
    {
        if (! empty($data['simulated'])) {
            return new NotificationEntry(
                'A simulated session, therapy or group place your organization financed was refunded',
                'Payments are simulated on this server: no money moved.',
                NotificationEntry::link('organizations.mine.dashboard', []),
            );
        }

        return new NotificationEntry(
            'A session, therapy or group place your organization financed was refunded',
            ! empty($data['needsManualReview']) ? "A counsellor's earning couldn't be reversed automatically and needs manual follow-up." : 'The pending counsellor earnings were reversed.',
            NotificationEntry::link('organizations.mine.dashboard', []),
        );
    }
}
