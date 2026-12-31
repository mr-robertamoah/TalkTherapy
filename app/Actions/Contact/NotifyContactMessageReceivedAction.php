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
    public function execute(Contact $contact, ?User $sender): void
    {
        $this->confirm($contact, $sender);
        $this->alertAdmins($contact, $sender);
    }

    // To a signed-in sender's account address, else the guest's. An address nobody has proven is theirs -- a guest's, or
    // an account's not yet verified -- gets a few a day at most (config support.guest_confirmations_per_day): anyone
    // can type someone else's address, and this mustn't be a way to flood it. Over the cap the message is still kept.
    private function confirm(Contact $contact, ?User $sender): void
    {
        $address = $sender ? $sender->email : $contact->email;
        if (! is_string($address) || trim($address) === '') {
            return;
        }

        if (! ($sender?->email_verified_at) && ! $this->withinGuestCap($address)) {
            Log::info('Support message confirmation not sent: the daily limit for the address was reached.', ['contact_id' => $contact->id]);

            return;
        }

        try {
            $notification = new ContactMessageConfirmationNotification($contact->id, (string) $contact->type);
            $sender ? $sender->notify($notification) : Notification::route('mail', $address)->notify($notification);
        } catch (Throwable $exception) {
            Log::warning('Could not send a support message confirmation.', ['contact_id' => $contact->id, 'error' => class_basename($exception)]);
        }
    }

    private function withinGuestCap(string $address): bool
    {
        // Hashed: the cache never holds the address (RequestEmailChangeAction's limiter is the precedent).
        $key = 'support-confirmation:'.hash('sha256', mb_strtolower(trim($address)));

        if (RateLimiter::tooManyAttempts($key, max(0, (int) config('support.guest_confirmations_per_day')))) {
            return false;
        }
        RateLimiter::hit($key, 86400);

        return true;
    }

    // Every administrator but the sender (an administrator who wrote it needn't be told). A HELP message is emailed too;
    // when no administrator can be emailed it goes to the support address instead (NotifyUninvolvedAdminsAction's
    // fallback when there are none; here when none has a verified address).
    private function alertAdmins(Contact $contact, ?User $sender): void
    {
        $notification = new ContactMessageReceivedAdminNotification($contact->id, (string) $contact->type);
        $involves = fn (User $admin) => $sender !== null && $admin->is($sender);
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
