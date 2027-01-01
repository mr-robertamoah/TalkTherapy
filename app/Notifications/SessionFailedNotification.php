<?php

namespace App\Notifications;

use App\Models\Session;
use App\Notifications\Concerns\RemembersSessionNotice;
use App\Support\SessionNotice;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class SessionFailedNotification extends Notification implements ShouldQueue
{
    use Queueable, RemembersSessionNotice;

    /**
     * Create a new notification instance.
     */
    public function __construct(private Session $session)
    {
        //
    }

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        // SCRUM-449 (security review): now sent to a group's members too -- only to a verified address, as
        // SessionDueNotification, since a mistyped one may be someone else's.
        return $notifiable->email_verified_at ? ['mail'] : [];
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        [$type, $url] = $this->session->getNotificationActionData();

        return (new MailMessage)
            ->error()
            ->subject('Session Failed.')
            // SCRUM-604: no session name for a member who may not read this gated paid session.
            ->line($this->hidesSessionNameFrom($notifiable)
                ? __('sessions.notice.failed', ['time' => SessionNotice::time($this->session), 'therapy' => $this->session->for->name])
                : "For some reason the session with name: '{$this->session->name}' for {$type} with name: {$this->session->for->name} failed to happen.")
            ->action("Visit {$type} Page", $url)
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
            //
        ];
    }
}
