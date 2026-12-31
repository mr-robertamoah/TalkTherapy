<?php

namespace App\Actions\Contact;

use App\Actions\Action;
use App\Exceptions\ContactException;
use App\Models\Contact;
use App\Models\ContactEvent;
use App\Models\User;
use App\Notifications\ContactReplyNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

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

        $recipient = self::recipient($contact);
        if (! $recipient) {
            throw new ContactException(self::NO_ADDRESS, 422);
        }

        return DB::transaction(function () use ($admin, $contact, $body, $recipient) {
            $reply = ContactEvent::create([
                'contact_id' => $contact->id,
                'user_id' => $admin->id,
                'event' => ContactEvent::REPLIED,
                'body' => $body,
            ])->setRelation('contact', $contact);

            // Both wait for the commit (afterCommit): the email is queued, the in-app notice written then.
            if ($recipient instanceof User) {
                $recipient->notify(new ContactReplyNotification($reply));
                if (! $recipient->trashed()) {
                    DB::afterCommit(fn () => $recipient->notifyNow(new ContactReplyNotification($reply), [ContactReplyNotification::IN_APP]));
                }
            } else {
                Notification::route('mail', $recipient)->notify(new ContactReplyNotification($reply));
            }

            return $reply;
        });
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
