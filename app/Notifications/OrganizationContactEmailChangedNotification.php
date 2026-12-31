<?php

namespace App\Notifications;

use App\Contracts\ShownInNotificationCenter;
use App\Models\Organization;
use App\Support\NotificationEntry;
use App\Support\SupportEmail;
use App\Support\SupportPage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

// SCRUM-553 (security review M3): to every owner, and the PREVIOUS contact address, when an organisation's contact email
// changes (RecordOrganizationContactEmailChangeAction). Always sent: the contact address receives security notices, so a
// change nobody expected must be noticed. Names both addresses (the organisation's own, not a person's). Snapshotted.
class OrganizationContactEmailChangedNotification extends Notification implements ShouldQueue, ShownInNotificationCenter
{
    use Queueable;

    private const TITLE = "An organisation's contact email was changed";

    private int $organizationId;

    private ?string $organizationName;

    private ?string $to;

    public function __construct(Organization $organization, private ?string $from)
    {
        $this->organizationId = $organization->id;
        $this->organizationName = $organization->name;
        $this->to = $organization->email;
        $this->afterCommit();
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        if ($notifiable instanceof AnonymousNotifiable) {
            return ['mail'];
        }

        return $notifiable->email_verified_at ? ['database', 'mail'] : ['database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(self::TITLE)
            ->greeting($notifiable instanceof AnonymousNotifiable ? 'Hello!' : "Hello {$notifiable->name}!")
            ->line(self::message($this->toArray($notifiable)))
            ->line('For the next 30 days the previous address still gets the organisation\'s security notices.')
            ->line('If you did not expect this change, contact TalkTherapy support straight away at '.SupportEmail::address().'.')
            ->line(SupportPage::mailLine())
            ->action('Open the organisation dashboard', route('organizations.dashboard', ['organizationId' => $this->organizationId]));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'organizationId' => $this->organizationId,
            'organizationName' => $this->organizationName,
            'from' => $this->from,
            'to' => $this->to,
        ];
    }

    public static function present(array $data): NotificationEntry
    {
        return new NotificationEntry(
            self::TITLE,
            self::message($data),
            NotificationEntry::link('organizations.dashboard', ['organizationId' => $data['organizationId'] ?? null]),
        );
    }

    private static function message(array $data): string
    {
        return sprintf(
            'The contact email of %s was changed from "%s" to "%s".',
            NotificationEntry::text($data, 'organizationName', 'your organisation'),
            NotificationEntry::text($data, 'from', 'none'),
            NotificationEntry::text($data, 'to', 'none'),
        );
    }
}
