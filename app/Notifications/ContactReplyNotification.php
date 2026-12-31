<?php

namespace App\Notifications;

use App\Contracts\ShownInNotificationCenter;
use App\Enums\ContactTypeEnum;
use App\Models\Contact;
use App\Models\ContactEvent;
use App\Models\User;
use App\Support\NotificationEntry;
use App\Support\SupportEmail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;
use Throwable;

// SCRUM-582 (SCRUM-560 M4): an administrator's reply to a support message, emailed to the sender -- the reply, their
// own message (only to a verified account's address -- see toMail()) and its reference, signed "TalkTherapy support"
// (never the administrator's name), with Reply-To the support address. Queued; the mail is the only queued channel, so
// failed() always means the email didn't go and marks that reply (mail_failed_at) for the inbox. A sender with an
// account also gets an in-app notice (type and reference only, no words): ReplyToContactAction sends that part straight
// away through notifyNow(..., [self::IN_APP]).
// Only ids, the reference and the type are kept on the queue; the words are read when the email is built. A reply
// deleted in the meantime sends nothing. A recipient with no address by then (an account anonymised after closing --
// its email is nulled, so there is nowhere to send it) marks the reply as not delivered too (shouldSend()).
class ContactReplyNotification extends Notification implements ShouldQueue, ShownInNotificationCenter
{
    use Queueable;

    public const IN_APP = 'database';

    public int $replyId;

    public string $reference;

    public string $contactType;

    private ?ContactEvent $loaded = null;

    public function __construct(ContactEvent $reply)
    {
        $this->replyId = (int) $reply->id;
        $this->reference = (string) $reply->contact->reference;
        $this->contactType = (string) $reply->contact->type;
        $this->afterCommit();
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function shouldSend(object $notifiable, string $channel): bool
    {
        if ($channel === self::IN_APP) {
            return true;
        }

        if ($this->reply() === null) {
            return false;
        }

        if (! self::hasAddress($notifiable->routeNotificationFor('mail', $this))) {
            $this->markNotDelivered();

            return false;
        }

        return true;
    }

    public function toMail(object $notifiable): MailMessage
    {
        $reply = $this->reply();
        $contact = $reply->contact;
        // Security review: only a verified account's own address gets their message (and name) back. A guest's address
        // (or an unverified account's) was only typed, so echoing the words -- or the typed name -- would let anyone
        // have text of their choosing sent from our domain to someone else's inbox.
        $verified = self::toVerifiedSender($contact, $notifiable);
        $name = $verified ? $notifiable->name : null;
        $support = SupportEmail::address();

        $mail = (new MailMessage)
            ->subject(__('mail.support_reply.subject', ['reference' => $this->reference]))
            ->greeting($name ? __('mail.support_reply.greeting', ['name' => $name]) : __('mail.layout.hello'))
            ->line(__('mail.support_reply.intro', ['reference' => $this->reference, 'type' => self::typeLabel($this->contactType)]));

        foreach (self::paragraphs((string) $reply->body) as $line) {
            $mail->line($line);
        }

        if ($verified) {
            $mail->line(__('mail.support_reply.your_message'));
            foreach (self::paragraphs((string) $contact->content) as $line) {
                $mail->line($line);
            }
        }

        $mail->action(__('mail.support_reply.action'), self::supportUrl());

        if ($support !== '') {
            $mail->replyTo($support, __('mail.support_reply.signature'))
                ->line(__('mail.support_reply.reply_to'));
        }

        return $mail->salutation(__('mail.support_reply.signature'));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return ['reference' => $this->reference, 'type' => $this->contactType];
    }

    public static function present(array $data): NotificationEntry
    {
        $reference = NotificationEntry::text($data, 'reference', '');
        $type = is_string($data['type'] ?? null) ? self::typeLabel($data['type']) : null;

        return new NotificationEntry(
            'TalkTherapy support replied',
            $reference !== ''
                ? "We replied to your message {$reference}".($type ? " ({$type})" : '').'. The reply is in your email.'
                : 'We replied to your message. The reply is in your email.',
            self::supportUrl(),
        );
    }

    // The email didn't go (after the queue's retries): the inbox shows "Email not delivered" on this reply.
    public function failed(Throwable $e): void
    {
        $this->markNotDelivered();
    }

    // A mail route with at least one address in it: a string, or a list / [address => name] array
    // (User::routeNotificationForMail() gives ['' => name] once the email is gone).
    private static function hasAddress(mixed $route): bool
    {
        if (! is_array($route)) {
            return filled($route);
        }

        return collect($route)->contains(fn ($value, $key) => filled(is_string($key) ? $key : $value));
    }

    private function markNotDelivered(): void
    {
        ContactEvent::query()->whereKey($this->replyId)->whereNull('mail_failed_at')->update(['mail_failed_at' => now()]);
    }

    // The sender's own account, with a verified email -- the one case the email repeats their message.
    public static function toVerifiedSender(Contact $contact, object $notifiable): bool
    {
        return $notifiable instanceof User
            && $notifiable->email_verified_at !== null
            && $contact->senderUser()?->is($notifiable) === true;
    }

    public static function supportUrl(): string
    {
        return url('/support').'#contact';
    }

    private function reply(): ?ContactEvent
    {
        $this->loaded ??= ContactEvent::query()->with('contact')->whereKey($this->replyId)->where('event', ContactEvent::REPLIED)->first();

        return $this->loaded?->contact ? $this->loaded : null;
    }

    private static function typeLabel(string $type): string
    {
        return ContactTypeEnum::tryFrom($type)?->label() ?? $type;
    }

    // Each non-blank line as its own mail line (MailText keeps each one on one line, so this keeps the breaks).
    /** @return list<string> */
    private static function paragraphs(string $text): array
    {
        return collect(preg_split('/\R/u', $text) ?: [])
            ->map(fn (string $line) => Str::of($line)->trim()->value())
            ->filter(fn (string $line) => $line !== '')
            ->values()->all();
    }
}
