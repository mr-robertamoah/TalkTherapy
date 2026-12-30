<?php

namespace App\Http\Controllers;

use App\Actions\Contact\CreateContactAction;
use App\Http\Requests\CreateContactRequest;
use App\Http\Resources\ContactResource;
use App\Models\Contact;

// SCRUM-580 (SCRUM-560 M2): sending a "Contact us" message -- for guests and signed-in people alike (a web route, so the
// session says who is signed in and CSRF applies). Throttled by the `contact-messages` limiter (RouteServiceProvider).
class SupportMessageController extends Controller
{
    public function store(CreateContactRequest $request)
    {
        // The honeypot was filled: answered like a message that was sent, so a bot learns nothing, and nothing is kept.
        if ($request->isBot()) {
            return $this->successResponse($request, ['contact' => new ContactResource($this->decoy($request->validated('type')))]);
        }

        $contact = CreateContactAction::new()->execute($request->user(), $request->values(), $request->about());

        return $this->successResponse($request, ['contact' => new ContactResource($contact)]);
    }

    // Looks like the next message would.
    private function decoy(string $type): Contact
    {
        $contact = new Contact(['type' => $type]);
        $contact->id = (int) Contact::query()->max('id') + 1;
        $contact->created_at = now();

        return $contact;
    }
}
