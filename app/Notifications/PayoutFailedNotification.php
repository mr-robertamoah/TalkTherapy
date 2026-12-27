<?php

namespace App\Notifications;

use App\Models\CounsellorPayout;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

// TT-7.6c/SCRUM-227: sent to both the counsellor and (separately, to 2 random admins, matching
// AppService::alertAdminsOfFailedJob's existing admin-notification convention) whenever a payout
// fails or reverses -- reassures the counsellor their balance was restored, not lost, which
// matters on a platform whose counsellors may already worry about income (product-owner note,
// SCRUM-224 review).
class PayoutFailedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    // $reversedAmount (bugfix 2026-12-14): the part of this payout that came from refunded payments
    // and was reversed rather than returned to the balance (RecordCounsellorPayoutStatusAction) --
    // both the counsellor and the admins are told, so the smaller balance isn't a surprise.
    public function __construct(private CounsellorPayout $payout, private ?string $reason = null, private int $reversedAmount = 0)
    {
        //
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $amount = $this->payout->currency.' '.number_format($this->payout->amount / 100, 2);

        // This notification is sent to BOTH a Counsellor and a plain User (2 random admins).
        // Counsellor::getName() is a real method with its own "fall back to the linked user's
        // name if the counsellor's own name column is unset" logic -- User only has the ->name
        // accessor, no getName() method at all. Calling ->getName() unconditionally would
        // fatal-error rendering the admin copy in production (security review finding;
        // Notification::fake() in this file's own tests never actually calls toMail(), so the
        // bug was invisible to them). Falling back to ->name for a plain User is correct and
        // loses nothing Counsellor::getName()'s own fallback would have added.
        $recipientName = method_exists($notifiable, 'getName') ? $notifiable->getName() : $notifiable->name;

        $simulated = (bool) $this->payout->is_simulated;

        $message = (new MailMessage)
            ->subject($simulated ? 'A Simulated Counsellor Payout Failed' : 'A Counsellor Payout Failed')
            ->greeting("Hello {$recipientName}!")
            ->line("A payout of {$amount} for {$this->payout->counsellor->getName()} could not be completed.");

        // SCRUM-565 (SCRUM-561): a simulated payout was never going to send money -- said plainly.
        if ($simulated) {
            $message->line('Payments are simulated on this server, so this payout was simulated: no real money was involved, and none was ever going to be sent.');
        }

        if ($this->reason) {
            $message->line("Reason: {$this->reason}");
        }

        if ($this->reversedAmount <= 0) {
            $message->line('The affected balance has been restored and is available for another payout attempt.');
        } else {
            $reversed = $this->payout->currency.' '.number_format($this->reversedAmount / 100, 2);

            $message->line("{$reversed} of it came from payments that were refunded, so it has been removed from the balance.")
                ->line($this->reversedAmount >= $this->payout->amount
                    ? 'Nothing else from this payout is waiting to be paid out.'
                    : 'The rest has been restored to the balance -- a new payout can be requested for it.');
        }

        return $message->line('Thank you for choosing to "TalkTherapy".');
    }

    public function toArray(object $notifiable): array
    {
        return [
            // SCRUM-565: whether the payout was simulated (no real money involved).
            'simulated' => (bool) $this->payout->is_simulated,
        ];
    }
}
