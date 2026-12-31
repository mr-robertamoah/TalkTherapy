<?php

namespace App\Actions\Contact;

use App\Actions\Action;
use App\Actions\Admin\GetAdminToDoCountsAction;
use App\Enums\ContactStatusEnum;
use App\Exceptions\AdminInvolvedException;
use App\Exceptions\ContactException;
use App\Models\Contact;
use App\Models\ContactEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;

// SCRUM-580 (SCRUM-560 M2): an administrator marks a support message handled, or reopens a handled one. Each change is
// recorded (contact_events, with who did it). The message is locked while it changes, so two administrators pressing
// at once can't both record it; asking for the status it already has is refused.
class TransitionContactStatusAction extends Action
{
    public function execute(User $admin, ?Contact $contact, ContactStatusEnum $to): Contact
    {
        if (! $admin->isAdmin()) {
            throw new ContactException('Only administrators can change a support message.', 403);
        }

        if (! $contact) {
            throw new ContactException('This support message no longer exists.', 404);
        }

        // SCRUM-587 (M3): not a message from them, a ward or a counsellor caring for them, nor about care they're in.
        if ($contact->involvesAdmin($admin)) {
            throw AdminInvolvedException::supportMessage();
        }

        return DB::transaction(function () use ($admin, $contact, $to) {
            $contact = Contact::query()->lockForUpdate()->findOrFail($contact->id);

            if ($contact->status === $to) {
                throw new ContactException($to === ContactStatusEnum::handled
                    ? 'This message has already been marked handled.'
                    : 'This message is already open.', 422);
            }

            $handled = $to === ContactStatusEnum::handled;

            $contact->forceFill([
                'status' => $to,
                'handled_at' => $handled ? now() : null,
                'handled_by' => $handled ? $admin->id : null,
            ])->save();

            ContactEvent::create([
                'contact_id' => $contact->id,
                'user_id' => $admin->id,
                'event' => $handled ? ContactEvent::HANDLED : ContactEvent::REOPENED,
            ]);

            GetAdminToDoCountsAction::forgetAfterCommit(['contact' => $contact->id]);

            return $contact;
        });
    }
}
