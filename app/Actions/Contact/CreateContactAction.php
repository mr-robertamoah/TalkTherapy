<?php

namespace App\Actions\Contact;

use App\Actions\Action;
use App\Actions\Admin\GetAdminToDoCountsAction;
use App\Models\Contact;
use App\Models\GroupTherapy;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\User;
use Illuminate\Support\Facades\DB;

// SCRUM-580 (SCRUM-560 M2): stores a "Contact us" message (CreateContactRequest has validated it). The sender is
// $sender's own account, or a guest's name and email. What it is about is kept only when the sender takes part in it
// right now -- a session, else a group, else a therapy, the first asked for that they are in -- and never an urgent
// help chat; anything else is dropped without a word (an error would confirm the id exists). A guest's never is.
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

            if ($context = $this->context($sender, $about)) {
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

    private function context(User $sender, array $about): Session|GroupTherapy|Therapy|null
    {
        if ($id = $about['session'] ?? null) {
            $session = Session::query()->with('for')->find($id);
            $parent = $session?->for;
            if ($session && ! ($parent instanceof Therapy && $parent->isHelpChat()) && $session->isParticipant($sender)) {
                return $session;
            }
        }

        if ($id = $about['group'] ?? null) {
            $group = GroupTherapy::query()->find($id);
            if ($group?->isParticipant($sender)) {
                return $group;
            }
        }

        if ($id = $about['therapy'] ?? null) {
            $therapy = Therapy::query()->find($id);
            if ($therapy && ! $therapy->isHelpChat() && $therapy->isParticipant($sender)) {
                return $therapy;
            }
        }

        return null;
    }
}
