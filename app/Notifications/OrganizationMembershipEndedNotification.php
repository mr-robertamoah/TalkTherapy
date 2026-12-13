<?php

namespace App\Notifications;

use App\Contracts\ShownInNotificationCenter;
use App\Models\Organization;
use App\Support\MailText;
use App\Support\NotificationEntry;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

// SCRUM-519: to a member when an owner or admin of the organisation ends their membership
// (EndOrganizationMembershipAction), with the admin's reason when one was given. Always sent: it changes who pays for
// their therapy.
class OrganizationMembershipEndedNotification extends Notification implements ShouldQueue, ShownInNotificationCenter
{
    use Queueable;

    public function __construct(private Organization $organization, private ?string $reason = null)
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
        $mail = (new MailMessage)
            ->subject('Your Organization Membership Has Ended')
            ->greeting("Hello {$notifiable->name}!")
            ->line("Your membership of {$this->organization->name} has been ended by the organization.");

        if ($this->reason) {
            $mail->line('Their reason: '.MailText::inline($this->reason));
        }

        return $mail
            ->line('From now on, the organization no longer pays for your therapy. Your therapies carry on; you can pay for sessions yourself.')
            ->action('My Organizations', route('organizations.mine.dashboard'))
            ->line("Thank you for choosing to 'TalkTherapy'.");
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'organization_id' => $this->organization->id,
            'organization_name' => $this->organization->name,
            'reason' => $this->reason,
        ];
    }

    public static function present(array $data): NotificationEntry
    {
        $reason = NotificationEntry::text($data, 'reason', '');

        return new NotificationEntry(
            'Your organization membership ended',
            NotificationEntry::text($data, 'organization_name', 'An organization').' no longer pays for your therapy.'.($reason !== '' ? " Reason: {$reason}" : ''),
            NotificationEntry::link('organizations.mine.dashboard', []),
        );
    }
}
