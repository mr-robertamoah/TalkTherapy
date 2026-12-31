<?php

namespace App\Notifications;

use App\Contracts\SentOnlyToAdministrators;
use App\Contracts\ShownInNotificationCenter;
use App\Enums\ContactTypeEnum;
use App\Models\Contact;
use App\Support\NotificationEntry;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

// SCRUM-581 (SCRUM-560 M3): to every administrator not involved (NotifyContactMessageReceivedAction) -- a support message
// arrived. In the app for every type; by email only for HELP ("Problem using TalkTherapy"), to the support address when no
// administrator can be emailed. Its type and reference only: never its words, nor who sent it (the inbox shows those,
// and records each read).
class ContactMessageReceivedAdminNotification extends Notification implements SentOnlyToAdministrators, ShouldQueue, ShownInNotificationCenter
{
    use Queueable;

    public function __construct(private int $contactId, private string $type)
    {
        $this->afterCommit();
    }

    public function isHelp(): bool
    {
        return $this->type === ContactTypeEnum::help->value;
    }

    // Queued: nothing about a message that is no longer there.
    public function shouldSend(object $notifiable, string $channel): bool
    {
        return Contact::query()->whereKey($this->contactId)->exists();
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        // The support address (the fallback) is an address, not an account.
        if ($notifiable instanceof AnonymousNotifiable) {
            return $this->isHelp() ? ['mail'] : [];
        }

        return $this->isHelp() && $notifiable->email_verified_at ? ['database', 'mail'] : ['database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $data = $this->toArray($notifiable);

        return (new MailMessage)
            ->subject('New support message: '.self::typeLabel($data).' ('.self::reference($data).')')
            ->greeting($notifiable instanceof AnonymousNotifiable ? 'Hello,' : "Hello {$notifiable->name},")
            ->line(self::message($data))
            ->line('Someone may be stuck using TalkTherapy. Open the support inbox to read it and reply.')
            ->action('Open the message', route('administrator.support_messages.show', ['contact' => $this->contactId]));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'contactId' => $this->contactId,
            'type' => $this->type,
        ];
    }

    // In the notification center.
    public static function present(array $data): NotificationEntry
    {
        $id = is_numeric($data['contactId'] ?? null) ? (int) $data['contactId'] : null;

        return new NotificationEntry('New support message', self::message($data), NotificationEntry::link('administrator.support_messages.show', ['contact' => $id]));
    }

    private static function message(array $data): string
    {
        return 'A support message ('.self::typeLabel($data).') arrived: '.self::reference($data).'.';
    }

    private static function typeLabel(array $data): string
    {
        $type = NotificationEntry::text($data, 'type', '');

        return ContactTypeEnum::tryFrom($type)?->label() ?? 'other';
    }

    private static function reference(array $data): string
    {
        return is_numeric($data['contactId'] ?? null) ? Contact::formatReference((int) $data['contactId']) : 'no reference';
    }
}
