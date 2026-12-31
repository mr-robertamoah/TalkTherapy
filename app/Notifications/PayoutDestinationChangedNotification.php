<?php

namespace App\Notifications;

use App\Support\SimulatedPayments;
use App\Support\SupportPage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

// TT-7.6a/SCRUM-225: account-takeover mitigation -- sent whenever an EXISTING payout destination
// is replaced (not on first-time onboarding, since there's nothing suspicious about a counsellor
// setting up payout for the first time). Deliberately never includes the new account details
// themselves, so this email can't leak them if it's ever intercepted/misdelivered.
class PayoutDestinationChangedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    // SCRUM-569 (SCRUM-561 M7): the new destination was added while payments were simulated -- the email carries the
    // shared label. A property with a default (not promoted), so a copy queued before this change still reads false.
    private bool $simulated = false;

    public function __construct(bool $simulated = false)
    {
        $this->simulated = $simulated;
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        // SCRUM-569 (security review L3): a takeover alert -- the warning comes first, and a simulated destination's label
        // comes after it, saying the change is real (labelMail's security notice), never that the email can be ignored.
        $mail = (new MailMessage)
            ->subject('Your Payout Destination Was Changed')
            ->greeting("Hello {$notifiable->getName()}!")
            ->line('The bank account or mobile money number your TalkTherapy payouts are sent to was just changed.')
            ->line('If you did NOT make this change, please contact support immediately -- someone else may have access to your account.')
            ->line(SupportPage::mailLine())
            ->line('If you made this change, no further action is needed.');

        SimulatedPayments::labelMail($mail, $this->simulated, securityNotice: true);

        return $mail->line('Thank you for choosing to "TalkTherapy".');
    }

    public function toArray(object $notifiable): array
    {
        return [
            //
        ];
    }
}
