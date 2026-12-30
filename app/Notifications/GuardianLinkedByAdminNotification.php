<?php

namespace App\Notifications;

use App\Contracts\ShownInNotificationCenter;
use App\Models\User;
use App\Support\NotificationEntry;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

// SCRUM-577 (SCRUM-573 M4): TalkTherapy's administration linked a guardian to a child directly
// (LinkGuardianDirectlyAction) -- to that guardian (YOU), and to each of the child's other guardians who count
// (ANOTHER). Always sent (guardianship). Never the administrator's name or their reason for the link.
class GuardianLinkedByAdminNotification extends Notification implements ShouldQueue, ShownInNotificationCenter
{
    use Queueable;

    public const YOU = 'you';

    public const ANOTHER = 'another';

    public function __construct(private User $ward, private User $guardian, private string $kind)
    {
        $this->afterCommit();
    }

    public function via(object $notifiable): array
    {
        return $notifiable->email_verified_at ? ['database', 'mail'] : ['database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $entry = self::present($this->toArray($notifiable));

        return (new MailMessage)
            ->subject($entry->title)
            ->greeting("Hello {$notifiable->name},")
            ->line($entry->message)
            ->line('You can see the people in your care on your profile.')
            ->action('Visit Profile', url('profile'));
    }

    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'guardianship.linked_by_admin',
            'kind' => $this->kind,
            'wardId' => $this->ward->id,
            'wardName' => $this->ward->name,
            'guardianName' => $this->guardian->name,
        ];
    }

    // SCRUM-39: in the notification center -- from the saved data only.
    public static function present(array $data): NotificationEntry
    {
        $ward = NotificationEntry::personName($data, 'wardName', 'a child');

        if (($data['kind'] ?? null) === self::ANOTHER) {
            $guardian = NotificationEntry::personName($data, 'guardianName', 'Another person');

            return new NotificationEntry('A guardian was added', "TalkTherapy's administration added {$guardian} as a guardian of {$ward}.", NotificationEntry::link('profile.show', []));
        }

        return new NotificationEntry('You are now a guardian', "TalkTherapy's administration made you a guardian of {$ward}.", NotificationEntry::link('profile.show', []));
    }
}
