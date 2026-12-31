<?php

namespace App\Notifications;

use App\Contracts\ShownInNotificationCenter;
use App\Models\Organization;
use App\Support\MailText;
use App\Support\NotificationEntry;
use App\Support\SupportPage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

// SCRUM-526: to each owner and admin of an organisation whose verification request an administrator rejected, with
// the reason they gave (never the administrator's name). Always sent, like the other verification notices.
class OrganizationVerificationRequestRejectedNotification extends Notification implements ShouldQueue, ShownInNotificationCenter
{
    use Queueable;

    public function __construct(private Organization $organization, private string $reason)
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
            ->subject('Your organisation\'s verification was not approved')
            ->greeting('Hello '.MailText::inline($notifiable->name).',')
            ->line('An administrator has reviewed the verification request of '.MailText::inline($this->organization->name).' and could not approve it. The reason given:')
            ->line(MailText::inline($this->reason))
            ->line('Please check the organisation\'s legal name and registration number, and contact us if you need it reviewed again.')
            ->line(SupportPage::mailLine())
            ->action('My organisations', route('organizations.mine.dashboard'));
    }

    public function toArray(object $notifiable): array
    {
        return [
            'organization_id' => $this->organization->id,
            'organization_name' => $this->organization->name,
            'reason' => $this->reason,
        ];
    }

    // In the notification center.
    public static function present(array $data): NotificationEntry
    {
        $reason = NotificationEntry::text($data, 'reason', '');

        return new NotificationEntry(
            'Your organisation\'s verification was not approved',
            NotificationEntry::text($data, 'organization_name', 'Your organisation').' was not verified.'.($reason !== '' ? " Reason: {$reason}" : ''),
            NotificationEntry::link('organizations.mine.dashboard', []),
        );
    }
}
