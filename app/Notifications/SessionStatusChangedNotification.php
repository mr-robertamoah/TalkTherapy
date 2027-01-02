<?php

namespace App\Notifications;

use App\Enums\SessionStatusEnum;
use App\Models\Counsellor;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\User;
use App\Notifications\Concerns\RemembersSessionNotice;
use App\Support\AdminAuthority;
use App\Support\SessionNotice;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class SessionStatusChangedNotification extends Notification implements ShouldQueue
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
        $via = ['broadcast'];

        if ($notifiable->email_verified_at) {
            $via[] = 'mail';
        }

        return $via;
    }

    public function toBroadcast(object $notifiable): BroadcastMessage
    {
        $item = $this->session->for_type == Therapy::class ? 'Therapy' : 'Group Therapy';
        $hidden = $this->hidesSessionNameFrom($notifiable);

        return new BroadcastMessage([
            'forId' => $this->session->for_id,
            'forType' => $item,
            'sessionId' => $this->session->id,
            'status' => $this->session->status,
            'message' => __('sessions.notice.status_popup', ['therapy' => $this->session->for->name, 'text' => $this->getSessionText()]),
            // Session-join fixes: where the pop-up goes (actionFor).
            'url' => $this->actionFor($hidden)[1],
        ]);
    }

    public function broadcastType(): string
    {
        return 'session.status';
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $name = $notifiable::class == Counsellor::class ? $notifiable->getName() : $notifiable->name;

        // SCRUM-604: no session name for a member who may not read this gated paid session.
        $hidden = $this->hidesSessionNameFrom($notifiable);

        return (new MailMessage)
            ->success()
            ->subject($hidden ? __('sessions.notice.subject') : "'{$this->session->name}' Session")
            ->greeting("Hello {$name}!")
            ->line($hidden
                ? __('sessions.notice.status_changed', ['time' => SessionNotice::time($this->session)])
                : "The status for the session with name: '{$this->session->name}' changed.")
            ->line("This session {$this->getSessionText()}")
            ->action(...$this->actionFor($hidden))
            ->line("Thank you for choosing to 'TalkTherapy'.");
    }

    private function getSessionText()
    {
        return match ($this->session->status) {
            SessionStatusEnum::abandoned->value => $this->closedByAnAdministrator()
                ? 'has been closed by an administrator. It is marked abandoned and is not billed.'
                : 'has been abandoned. A counsellor or user has ended the session before its end time.',
            SessionStatusEnum::in_session->value => 'has started.',
            SessionStatusEnum::held->value => 'has ended.',
            SessionStatusEnum::failed->value => 'has been failed. Meaning it did not take place.',
            // SCRUM-558: and when the platform confirms it if nobody does.
            SessionStatusEnum::held_confirmation->value => __('sessions.notice.confirm_end')
                .(($deadline = $this->session->endDeadline()) ? ' '.__('sessions.end_outcome.deadline', ['deadline' => $deadline->toDayDateTimeString().' UTC']) : ''),
            SessionStatusEnum::in_session_confirmation->value => __('sessions.notice.confirm_start'),
            default => 'is currently pending.',
        };
    }

    // Session-join fixes: [label, url] -- a session that has started or waits for its start or end to be confirmed opens
    // in its chat page when it is online (the call and the session bar are there); anything else, an in-person session,
    // and a member who may not see this paid session yet (paying is done there) get the therapy page.
    private function actionFor(bool $hidden): array
    {
        return $this->session->notificationAction(join: ! $hidden && in_array($this->session->status, [
            SessionStatusEnum::in_session->value,
            SessionStatusEnum::in_session_confirmation->value,
            SessionStatusEnum::held_confirmation->value,
        ], true));
    }

    // SCRUM-556 (security L2): an administrator who isn't taking part can abandon a session at any time (closing one
    // nobody else can end) -- the participants are told so, not that one of them ended it early.
    private function closedByAnAdministrator(): bool
    {
        $by = $this->session->updatedby;

        // SCRUM-587: AdminAuthority::over -- an administrator who is involved (a participant, or a guardian of one) closes
        // it as who they are there.
        return $by instanceof User && AdminAuthority::over($by, $this->session);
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
        ];
    }
}
