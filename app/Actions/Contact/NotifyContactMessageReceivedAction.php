<?php

namespace App\Actions\Contact;

use App\Actions\Action;
use App\Actions\Admin\NotifyUninvolvedAdminsAction;
use App\Models\Contact;
use App\Models\User;
use App\Notifications\ContactMessageConfirmationNotification;
use App\Notifications\ContactMessageReceivedAdminNotification;
use App\Support\SupportEmail;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

// SCRUM-581 (SCRUM-560 M3): after a support message is stored (never for a honeypot hit) -- a confirmation to its sender
// and an alert to the administrators. Both queued and best effort: the message is already stored, so a failure here is
// logged (its id and the error's class, never its words or the sender) and never fails the request.
class NotifyContactMessageReceivedAction extends Action
{
    private const GLOBAL_KEY = 'support-confirmation:global';

    public function execute(Contact $contact, ?User $sender): void
    {
        $this->confirm($contact, $sender);
        $this->alertAdmins($contact, $sender);
    }

    // To a signed-in sender's account address, else the guest's. An address nobody has proven is theirs -- a guest's, or
    // an account's not yet verified -- gets a few a day at most (config support.guest_confirmations_per_day), and all
    // such addresses together a few hundred (support.guest_confirmations_global_per_day): anyone can type someone else's
    // address, and this mustn't be a way to flood it, or to spend the mail provider's quota. Over a cap the message is
    // still kept. The cap is checked inside the try too: a cache failure mustn't fail a message already stored.
    private function confirm(Contact $contact, ?User $sender): void
    {
        $address = $sender ? $sender->email : $contact->email;
        if (! is_string($address) || trim($address) === '') {
            return;
        }

        try {
            if (! ($sender?->email_verified_at) && ! $this->withinUnprovenCaps($contact, $address)) {
                return;
            }

            $notification = new ContactMessageConfirmationNotification($contact->id, (string) $contact->type);
            $sender ? $sender->notify($notification) : Notification::route('mail', $address)->notify($notification);
        } catch (Throwable $exception) {
            Log::warning('Could not send a support message confirmation.', ['contact_id' => $contact->id, 'error' => class_basename($exception)]);
        }
    }

    // Both caps are checked before either is counted, so a refused email uses up neither.
    private function withinUnprovenCaps(Contact $contact, string $address): bool
    {
        // Hashed: the cache never holds the address (RequestEmailChangeAction's limiter is the precedent).
        $key = 'support-confirmation:'.hash('sha256', self::capAddress($address));

        if (RateLimiter::tooManyAttempts($key, max(0, (int) config('support.guest_confirmations_per_day')))) {
            Log::info('Support message confirmation not sent: the daily limit for the address was reached.', ['contact_id' => $contact->id]);

            return false;
        }

        if (RateLimiter::tooManyAttempts(self::GLOBAL_KEY, max(0, (int) config('support.guest_confirmations_global_per_day')))) {
            Log::warning('Support message confirmation not sent: the daily limit for unverified addresses was reached.', ['contact_id' => $contact->id]);

            return false;
        }

        RateLimiter::hit($key, 86400);
        RateLimiter::hit(self::GLOBAL_KEY, 86400);

        return true;
    }

    // The address as the cap counts it (security review), so one inbox can't be reached under many spellings:
    // lower-cased and trimmed, quotes round the local part dropped, a +tag dropped, and for Gmail (googlemail.com is the
    // same) the dots in the local part dropped. Only the cap's key: the email still goes to the address as typed.
    private static function capAddress(string $address): string
    {
        $address = mb_strtolower(trim($address));
        $at = mb_strrpos($address, '@');
        if ($at === false) {
            return $address;
        }

        $local = trim(mb_substr($address, 0, $at), '"');
        $domain = mb_substr($address, $at + 1);

        $local = explode('+', $local, 2)[0];
        if ($domain === 'googlemail.com') {
            $domain = 'gmail.com';
        }
        if ($domain === 'gmail.com') {
            $local = str_replace('.', '', $local);
        }

        return "{$local}@{$domain}";
    }

    // Every administrator but the sender (an administrator who wrote it needn't be told). A HELP message is emailed too;
    // when no administrator can be emailed it goes to the support address instead (NotifyUninvolvedAdminsAction's
    // fallback when there are none; here when none has a verified address).
    private function alertAdmins(Contact $contact, ?User $sender): void
    {
        $notification = new ContactMessageReceivedAdminNotification($contact->id, (string) $contact->type);
        // SCRUM-587 (M3): nor one it involves -- a ward's, their care counsellor's, or about care they're in.
        $involves = fn (User $admin) => ($sender !== null && $admin->is($sender)) || $contact->involvesAdmin($admin);
        $fallback = $notification->isHelp() ? SupportEmail::address() : '';

        $result = NotifyUninvolvedAdminsAction::new()->execute($involves, $notification, about: 'a support message', fallbackMailbox: $fallback ?: null);

        if ($result->told === 0 || $fallback === '') {
            return;
        }

        try {
            if (NotifyUninvolvedAdminsAction::recipients($involves)->every(fn (User $admin) => ! $admin->email_verified_at)) {
                Notification::route('mail', $fallback)->notify($notification);
            }
        } catch (Throwable $exception) {
            Log::warning('Could not email the support address about a support message.', ['contact_id' => $contact->id, 'error' => class_basename($exception)]);
        }
    }
}
