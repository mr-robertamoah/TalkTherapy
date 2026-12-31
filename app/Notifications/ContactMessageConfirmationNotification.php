<?php

namespace App\Notifications;

use App\Enums\ContactTypeEnum;
use App\Models\Contact;
use App\Support\SupportEmail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

// SCRUM-581 (SCRUM-560 M3): to the sender of a support message -- it arrived, and its reference (SUP-000123). Email only;
// to a signed-in sender's account address, or to the address a guest typed (an AnonymousNotifiable). Never the message's
// words, nor the name a guest typed: anyone can type someone else's address, so this mustn't carry their text to it.
// The type and reference only, for everyone (the same email either way). Worded from lang/{locale}/mail.php.
class ContactMessageConfirmationNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(private int $contactId, private string $type)
    {
        $this->afterCommit();
    }

    // Queued: nothing about a message that is no longer there (as the administrators' alert).
    public function shouldSend(object $notifiable, string $channel): bool
    {
        return Contact::query()->whereKey($this->contactId)->exists();
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $reference = Contact::formatReference($this->contactId);
        $support = SupportEmail::address();
        $guest = $notifiable instanceof AnonymousNotifiable;

        $mail = (new MailMessage)
            ->subject(__('mail.support_confirmation.subject', ['reference' => $reference]))
            ->greeting($guest ? __('mail.layout.hello') : __('mail.support_confirmation.greeting', ['name' => $notifiable->name]))
            ->line(__('mail.support_confirmation.received', [
                'type' => ContactTypeEnum::tryFrom($this->type)?->label() ?? $this->type,
                'reference' => $reference,
            ]))
            ->line(__('mail.support_confirmation.quote'));

        if ($support !== '') {
            $mail->line(__('mail.support_confirmation.address', ['email' => $support]));
        }

        $mail->action(__('mail.support_confirmation.action'), url('/support').'#contact')
            ->line(__('mail.support_confirmation.urgent'));

        return $guest ? $mail->line(__('mail.support_confirmation.not_you')) : $mail;
    }
}
