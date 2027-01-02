<?php

namespace App\Notifications;

use App\Contracts\ShownInNotificationCenter;
use App\Models\Discussion;
use App\Support\NotificationEntry;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class DiscussionDueNotification extends Notification implements ShouldQueue, ShownInNotificationCenter
{
    use Queueable;

    private array $notificationActionData = [];

    /**
     * Create a new notification instance.
     */
    public function __construct(private Discussion $discussion)
    {
        $this->afterCommit();
        $this->notificationActionData = $this->discussion->getNotificationActionData();
    }

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        $via = ['database', 'broadcast'];

        if ($notifiable->email_verified_at) {
            $via[] = 'mail';
        }

        return $via;
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $name = $notifiable->getName();

        return (new MailMessage)
            ->success()
            ->subject("'{$this->discussion->name}' Discussion")
            ->greeting("Hello {$name}!")
            ->line("The discussion with name: '{$this->discussion->name}' which was created for "."'{$this->discussion->for->name}' ".$this->notificationActionData[0].' is about to start.')
            ->line(__('sessions.notice.starts_soon'))
            ->action(__($this->notificationActionData[0] === 'Therapy' ? 'sessions.notice.open_therapy' : 'sessions.notice.open_group_therapy'), $this->notificationActionData[1])
            ->line("Thank you for choosing to 'TalkTherapy'.");
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'discussion_id' => $this->discussion->id,
        ];
    }

    public function toBroadcast(object $notifiable): BroadcastMessage
    {
        return new BroadcastMessage([
            'forName' => $this->discussion->for->name,
            'forId' => $this->discussion->for_id,
            'forType' => $this->notificationActionData[0],
            'discussion' => [
                'id' => $this->discussion->id,
                'name' => $this->discussion->name,
            ],
        ]);
    }

    public function broadcastType(): string
    {
        return 'discussion.due';
    }

    // SCRUM-39 (TT-5.4b): in the notification center -- from the saved ids only, never more than the email.
    public static function present(array $data): NotificationEntry
    {
        return new NotificationEntry('A discussion starts soon', 'It starts in less than 30 minutes.', NotificationEntry::link('discussions.chat', ['discussionId' => $data['discussion_id'] ?? null]));
    }
}
