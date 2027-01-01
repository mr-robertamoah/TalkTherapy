<?php

namespace App\Notifications;

use App\Contracts\ShownInNotificationCenter;
use App\Models\Counsellor;
use App\Models\Session;
use App\Notifications\Concerns\RemembersSessionNotice;
use App\Support\NotificationEntry;
use App\Support\SessionNotice;
use App\Support\TherapyLink;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class SessionUpdatedNotification extends Notification implements ShouldQueue, ShownInNotificationCenter
{
    use Queueable, RemembersSessionNotice;

    /**
     * Create a new notification instance.
     */
    public function __construct(public Session $session)
    {
        $this->afterCommit();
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
        $start = new Carbon($this->session->start_time);
        $startTime = $start->toDayDateTimeString();
        $duration = $start->diffInMinutes(new Carbon($this->session->end_time));
        [$type, $url] = $this->session->getNotificationActionData();
        $name = $notifiable::class == Counsellor::class ? $notifiable->getName() : $notifiable->name;

        // SCRUM-604: no session name for a member who may not read this gated paid session.
        $hidden = $this->hidesSessionNameFrom($notifiable);

        return (new MailMessage)
            ->success()
            ->subject($hidden ? __('sessions.notice.subject') : "'{$this->session->name}' Session")
            ->greeting("Hello {$name}!")
            ->line($hidden
                ? __('sessions.notice.updated', ['time' => SessionNotice::time($this->session), 'therapy' => $this->session->for?->name])
                : "The session with name: '{$this->session->name}' has been updated.")
            ->line("This session will start on {$startTime}. The session will last {$duration} minutes. Please take notice.")
            ->action("Visit {$type} Page", $url)
            ->line('You may receive other reminders before the starting time.')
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
            'session_id' => $this->session->id,
            // SCRUM-39: the therapy or group, so the notification center can link it (old rows have none).
            ...($this->session->for ? TherapyLink::ids($this->session->for) : []),
        ];
    }

    public function toBroadcast(object $notifiable): BroadcastMessage
    {
        // SCRUM-367: the id only, like the session events -- nothing reads more, and this channel
        // also reaches a participant who has since been suspended or not paid.
        return new BroadcastMessage([
            'sessionId' => $this->session->id,
        ]);
    }

    public function broadcastType(): string
    {
        return 'session.updated';
    }

    // SCRUM-39 (TT-5.4b): in the notification center -- from the saved ids only, never more than the email.
    public static function present(array $data): NotificationEntry
    {
        return new NotificationEntry('A session was updated', 'Its time or details changed.', TherapyLink::fromIds($data));
    }
}
