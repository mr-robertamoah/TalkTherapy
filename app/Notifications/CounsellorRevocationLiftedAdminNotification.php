<?php

namespace App\Notifications;

use App\Contracts\SentOnlyToAdministrators;
use App\Contracts\ShownInNotificationCenter;
use App\Models\Counsellor;
use App\Support\NotificationEntry;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

// SCRUM-576 (user decision A, 2026-12-30): to the administrator who revoked a counsellor's verification, when a super
// administrator lifts it with "Verify now". Only that it was lifted and where to look (the counsellor in the admin
// counsellors list, whose history shows who and why) -- never the new reason here.
class CounsellorRevocationLiftedAdminNotification extends Notification implements SentOnlyToAdministrators, ShouldQueue, ShownInNotificationCenter
{
    use Queueable;

    public function __construct(private Counsellor $counsellor)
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
            ->subject('A revocation you made was lifted')
            ->greeting("Hello {$notifiable->name},")
            ->line("A super administrator has lifted the revocation you made of {$this->counsellor->getName()}'s verification and verified them again.")
            ->line('Their verification history in the admin area shows who did it and why.')
            ->action('Open the counsellor', self::url($this->counsellor->user?->username));
    }

    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'counsellor_verification.revocation_lifted_admin',
            'counsellorId' => $this->counsellor->id,
            'username' => $this->counsellor->user?->username,
        ];
    }

    // SCRUM-39: in the notification center.
    public static function present(array $data): NotificationEntry
    {
        $username = is_string($data['username'] ?? null) ? $data['username'] : null;

        return new NotificationEntry(
            'A revocation you made was lifted',
            'A super administrator lifted a counsellor verification revocation you made, and verified them again.',
            $username ? NotificationEntry::link('administrator.counsellors', ['search' => $username]) : NotificationEntry::link('administrator.counsellors', []),
        );
    }

    // The admin counsellors list, searched for them.
    private static function url(?string $username): string
    {
        return route('administrator.counsellors', $username ? ['search' => $username] : []);
    }
}
