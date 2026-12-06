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
// therapies to offers from counsellors -- or (review L5) turns on showing its background story to offering counsellors
// while it is open -- and that they can turn it off from the therapy's page. Neutral wording, and neither the ward's
// name nor the therapy's (the ward's own free text): only the therapy id and whether the story is shown are stored, so
// there is nothing for account closure to anonymise.
class TherapyOpenedToOffersGuardianNotification extends Notification implements ShouldQueue, ShownInNotificationCenter
{
    use Queueable;

    private bool $showsStory;

    public function __construct(private Therapy $therapy)
    {
        $this->showsStory = (bool) $therapy->offers_show_story;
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
        $mail = (new MailMessage)
            ->subject('A therapy is open to offers from counsellors')
            ->greeting("Hello {$notifiable->name}!")
            ->line('Your ward has opened one of their therapies to offers from verified counsellors. Counsellors can now offer to help with it; your ward decides whether to accept an offer.');

        if ($this->showsStory) {
            $mail->line('Counsellors who offer can read the background story your ward wrote for this therapy.');
        }

        return $mail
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
            'shows_story' => $this->showsStory,
        ];
    }

    // SCRUM-39: in the notification center -- from the saved data only, never more than the email.
    public static function present(array $data): NotificationEntry
    {
        $body = ($data['shows_story'] ?? false)
            ? 'Counsellors can offer to help, and read its background story. You can turn this off from the therapy.'
            : 'Counsellors can offer to help. You can turn this off from the therapy.';

        return new NotificationEntry("Your ward's therapy is open to offers", $body, NotificationEntry::link('therapies.get', ['therapyId' => $data['therapy_id'] ?? null]));
    }
}
