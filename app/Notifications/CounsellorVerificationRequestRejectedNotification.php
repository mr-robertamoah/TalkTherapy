<?php

namespace App\Notifications;

use App\Contracts\ShownInNotificationCenter;
use App\Support\MailText;
use App\Support\NotificationEntry;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

// SCRUM-526: to a counsellor whose verification request an administrator rejected, with the reason they gave (never
// the administrator's name). Always sent, like the other verification notices.
class CounsellorVerificationRequestRejectedNotification extends Notification implements ShouldQueue, ShownInNotificationCenter
{
    use Queueable;

    public function __construct(private string $reason)
    {
        $this->afterCommit();
    }

    public function via(object $notifiable): array
    {
        return $notifiable->email_verified_at ? ['database', 'mail'] : ['database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Your TalkTherapy verification request was not approved')
            ->greeting('Hello '.MailText::inline($notifiable->getName()).',')
            ->line('An administrator has reviewed your counsellor verification request and could not approve it. The reason given:')
            ->line(MailText::inline($this->reason))
            ->line('You can fix what was asked and send a new verification request from your counsellor settings.')
            ->action('Request verification', route('counsellor.settings', ['counsellorId' => $notifiable->id, 'verify' => 1]).'#verification');
    }

    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'counsellor_verification.request_rejected',
            'reason' => $this->reason,
        ];
    }

    // In the notification center.
    public static function present(array $data): NotificationEntry
    {
        $reason = NotificationEntry::text($data, 'reason', '');

        return new NotificationEntry(
            'Your verification request was not approved',
            'An administrator could not approve your counsellor verification request.'.($reason !== '' ? " Reason: {$reason}" : ''),
            NotificationEntry::link('counsellor.dashboard', []),
        );
    }
}
