<?php

namespace App\Actions\Contact;

use App\Actions\Action;
use App\Actions\Admin\GetAdminToDoCountsAction;
use App\Models\Contact;
use App\Models\User;
use Illuminate\Support\Facades\DB;

// SCRUM-580 (SCRUM-560 M2): stores a "Contact us" message (CreateContactRequest has validated it). The sender is
// $sender's own account, or a guest's name and email. What it is about is kept only when the sender takes part in it
// right now and that doesn't hide who they are (ResolveContactAboutAction); anything else is dropped without a word.
// A guest's never is.
class CreateContactAction extends Action
{
    /**
     * @param  array{type: string, content: string, organisation: ?string, name: ?string, email: ?string}  $values
     * @param  array{therapy?: ?int, group?: ?int, session?: ?int}  $about
     */
    public function execute(?User $sender, array $values, array $about = []): Contact
    {
        $contact = new Contact([
            'type' => $values['type'],
            'content' => $values['content'],
            'organisation' => $values['organisation'] ?? null,
            'name' => $sender ? null : $values['name'],
            'email' => $sender ? null : $values['email'],
        ]);

        if ($sender) {
            $contact->addedby()->associate($sender);

            // SCRUM-583: ResolveContactAboutAction is the one rule (the /support page's prefill uses it too).
            if ($context = ResolveContactAboutAction::new()->execute($sender, $about)['about']) {
                $contact->about()->associate($context);
            }
        }

        DB::transaction(function () use ($contact) {
            $contact->save();
            // SCRUM-580: the inbox's badge counts open messages.
            GetAdminToDoCountsAction::forgetAfterCommit(['contact' => $contact->id]);
        });

        return $contact->refresh();
    }
}
