<?php

namespace App\Notifications;

use App\Contracts\ShownInNotificationCenter;
use App\Models\Counsellor;
use App\Models\Organization;
use App\Support\MailText;
use App\Support\NotificationEntry;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

// SCRUM-519: to a counsellor when an owner or admin of the organisation ends their affiliation
// (EndOrganizationCounsellorAffiliationAction), with the admin's reason when one was given. Always sent: it ends what the
// organisation pays them, and any terms still being negotiated.
class OrganizationCounsellorAffiliationEndedNotification extends Notification implements ShouldQueue, ShownInNotificationCenter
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
        $name = $notifiable instanceof Counsellor ? $notifiable->getName() : $notifiable->name;

        $mail = (new MailMessage)
            ->subject('Your Organization Affiliation Has Ended')
            ->greeting("Hello {$name}!")
            ->line("Your affiliation with {$this->organization->name} has been ended by the organization.");

        if ($this->reason) {
            $mail->line('Their reason: '.MailText::inline($this->reason));
        }

        return $mail
            ->line('The organization no longer pays for sessions you hold from now on, and any compensation terms still being negotiated are closed. What you have already earned is unaffected.')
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
            'Your organization affiliation ended',
            NotificationEntry::text($data, 'organization_name', 'An organization').' ended your affiliation. What you have already earned is unaffected.'.($reason !== '' ? " Reason: {$reason}" : ''),
            NotificationEntry::link('organizations.mine.dashboard', []),
        );
    }
}
