<?php

namespace App\Notifications;

use App\Actions\AccountSetup\SendAccountInviteAction;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

// SCRUM-574 (SCRUM-573): to an account a super administrator created -- a link to set its own password (AcceptInvite
// Controller), which also verifies the address. Queued once the account is saved; encrypted on the queue, since the
// token in it sets the account's password. Worded from lang/{locale}/mail.php, in the recipient's language, like the
// other account emails. Never names the administrator.
class AccountInviteNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public function __construct(public string $token)
    {
        $this->afterCommit();
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $url = url(route('invite.show', ['token' => $this->token, 'email' => $notifiable->getEmailForPasswordReset()], false));
        $days = SendAccountInviteAction::expiryDays();

        return (new MailMessage)
            ->subject(__('mail.account_invite.subject'))
            ->line(__('mail.account_invite.intro'))
            ->line(__('mail.account_invite.username', ['username' => $notifiable->username]))
            ->action(__('mail.account_invite.action'), $url)
            ->line($days >= 1
                ? trans_choice('mail.account_invite.expiry_days', $days, ['count' => $days])
                : __('mail.account_invite.expiry_hours', ['count' => intdiv(SendAccountInviteAction::expiryMinutes(), 60)]))
            ->line(__('mail.account_invite.not_you'));
    }
}
