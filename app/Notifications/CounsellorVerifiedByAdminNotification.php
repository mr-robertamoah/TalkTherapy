<?php

namespace App\Notifications;

use App\Contracts\ShownInNotificationCenter;
use App\Support\NotificationEntry;
use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

// SCRUM-576 (SCRUM-573 M3): to the person a super administrator made a verified counsellor ("Add counsellor") or
// verified directly ("Verify now"). Sent to their account rather than the counsellor profile: a profile made this way
// has no contact email of its own yet, so its owner's (once verified) is the one that reaches them; in-app it shows in
// the same list either way. Never the administrator's reason (admin-only) nor who they are.
class CounsellorVerifiedByAdminNotification extends Notification implements ShouldQueue, ShownInNotificationCenter
{
    use Queueable;

    public function __construct(private CarbonInterface $expiresAt, private bool $newProfile)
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
            ->subject('You are now a verified counsellor on TalkTherapy')
            ->greeting("Hello {$notifiable->name},")
            ->line($this->newProfile
                ? 'The TalkTherapy team has set up a counsellor profile for you and verified it.'
                : 'The TalkTherapy team has verified your counsellor profile.')
            ->line('Your verification lasts until '.$this->expiresAt->toFormattedDateString().'. You can now take on new clients.')
            ->action('Open your counsellor dashboard', route('counsellor.dashboard'));
    }

    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'counsellor_verification.verified_by_admin',
            'expiresAt' => $this->expiresAt->toJSON(),
            'newProfile' => $this->newProfile,
        ];
    }

    // SCRUM-39: in the notification center.
    public static function present(array $data): NotificationEntry
    {
        $message = ($data['newProfile'] ?? false)
            ? 'The TalkTherapy team set up a counsellor profile for you and verified it.'
            : 'The TalkTherapy team verified your counsellor profile.';

        return new NotificationEntry('You are a verified counsellor', $message, NotificationEntry::link('counsellor.dashboard', []));
    }
}
