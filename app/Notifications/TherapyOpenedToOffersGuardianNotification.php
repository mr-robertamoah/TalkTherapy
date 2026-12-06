<?php

namespace App\Notifications;

use App\Contracts\ShownInNotificationCenter;
use App\Models\Therapy;
use App\Support\NotificationEntry;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

// SCRUM-500 (TT-4.43b, the user's decision): a minor's active guardians are told when the minor opens one of their
// therapies to offers from counsellors -- and that they can turn it off from the therapy's page. Neutral wording, and
// neither the ward's name nor the therapy's (the ward's own free text): only the therapy id is stored, so there is
// nothing for account closure to anonymise.
class TherapyOpenedToOffersGuardianNotification extends Notification implements ShouldQueue, ShownInNotificationCenter
{
    use Queueable;

    public function __construct(private Therapy $therapy)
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
        return (new MailMessage)
            ->subject('A therapy is open to offers from counsellors')
            ->greeting("Hello {$notifiable->name}!")
            ->line('Your ward has opened one of their therapies to offers from verified counsellors. Counsellors can now offer to help with it; your ward decides whether to accept an offer.')
            ->line('If you would rather they did not receive offers, you can turn this off from the therapy\'s page.')
            ->action('Visit Therapy Page', url("therapies/{$this->therapy->id}"))
            ->line("Thank you for choosing to 'TalkTherapy'.");
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'therapy_id' => $this->therapy->id,
        ];
    }

    // SCRUM-39: in the notification center -- from the saved id only, never more than the email.
    public static function present(array $data): NotificationEntry
    {
        return new NotificationEntry("Your ward's therapy is open to offers", 'Counsellors can offer to help. You can turn this off from the therapy.', NotificationEntry::link('therapies.get', ['therapyId' => $data['therapy_id'] ?? null]));
    }
}
