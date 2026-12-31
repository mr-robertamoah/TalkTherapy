<?php

namespace App\Actions\Contact;

use App\Actions\Action;
use App\Exceptions\AdminInvolvedException;
use App\Exceptions\ContactException;
use App\Models\Contact;
use App\Models\ContactEvent;
use App\Models\User;
use App\Notifications\ContactReplyNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Throwable;

// SCRUM-582 (SCRUM-560 M4): an administrator replies to a support message -- as often as needed, open or handled (a
// reply never changes the status: administrators mark it handled themselves). The reply is kept in the message's
// history (contact_events, `replied`, with who wrote it) and emailed to the sender (ContactReplyNotification): a guest
// at the address they gave; someone with an account at their account's address, with an in-app notice too (not once
// the account is closed). A sender with no address left (an erased account) can't be replied to.
class ReplyToContactAction extends Action
{
    public const NO_ADDRESS = 'There is no email address left to reply to: the sender\'s account was closed and erased.';

    public function execute(User $admin, ?Contact $contact, string $body): ContactEvent
    {
        if (! $admin->isAdmin()) {
            throw new ContactException('Only administrators can reply to a support message.', 403);
        }

        if (! $contact) {
            throw new ContactException('This support message no longer exists.', 404);
        }

        // SCRUM-587 (M3): not a message from them, a ward or a counsellor caring for them, nor about care they're in.
        if ($contact->involvesAdmin($admin)) {
            throw AdminInvolvedException::supportMessage();
        }

        $recipient = self::recipient($contact);
        if (! $recipient) {
            throw new ContactException(self::NO_ADDRESS, 422);
        }

        // SCRUM-584 (review): the message is locked while the reply is stored, so one deleted meanwhile (the retention
        // prune, an account's erasure) gets the same "no longer exists" as a status change, never a database error.
        $reply = DB::transaction(function () use ($admin, $contact, $body) {
            if (! Contact::query()->lockForUpdate()->find($contact->id)) {
                throw new ContactException('This support message no longer exists.', 404);
            }

            return ContactEvent::create([
                'contact_id' => $contact->id,
                'user_id' => $admin->id,
                'event' => ContactEvent::REPLIED,
                'body' => $body,
            ]);
        })->setRelation('contact', $contact);

        // The reply is saved: a failure from here on (the queue unreachable, the in-app write) is reported, never shown
        // to the administrator as an error -- they would send it again. An email that couldn't be queued marks the reply
        // as not delivered, as its own failure does (ContactReplyNotification::failed()).
        $mail = $recipient instanceof User ? $recipient : Notification::route('mail', $recipient);
        self::attempt(fn () => $mail->notify(new ContactReplyNotification($reply)), $reply);

        if ($recipient instanceof User && ! $recipient->trashed()) {
            self::attempt(fn () => $recipient->notifyNow(new ContactReplyNotification($reply), [ContactReplyNotification::IN_APP]));
        }

        return $reply;
    }

    private static function attempt(callable $send, ?ContactEvent $markIfFailed = null): void
    {
        try {
            $send();
        } catch (Throwable $e) {
            report($e);
            if ($markIfFailed) {
                rescue(fn () => ContactEvent::query()->whereKey($markIfFailed->id)->whereNull('mail_failed_at')->update(['mail_failed_at' => now()]));
            }
        }
    }

    // Who the reply goes to: the sender's account (closed but not yet erased too -- it still has its address), or a
    // guest's email. Null when there is no address.
    public static function recipient(Contact $contact): User|string|null
    {
        if (! $contact->addedby_type) {
            return filled($contact->email) ? $contact->email : null;
        }

        $user = $contact->senderUser();

        return $user && ! $user->anonymised_at && filled($user->email) ? $user : null;
    }
}
