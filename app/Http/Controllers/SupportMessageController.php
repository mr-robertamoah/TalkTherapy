<?php

namespace App\Http\Controllers;

use App\Actions\Contact\CreateContactAction;
use App\Actions\Contact\NotifyContactMessageReceivedAction;
use App\Http\Requests\CreateContactRequest;
use App\Http\Resources\ContactResource;
use App\Models\Contact;
use App\Support\ClientAddress;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

// SCRUM-580 (SCRUM-560 M2): sending a "Contact us" message -- for guests and signed-in people alike (a web route, so the
// session says who is signed in and CSRF applies). Throttled by the `contact-messages` limiter (RouteServiceProvider).
class SupportMessageController extends Controller
{
    private const DECOY_KEY = 'contact-messages:decoy-id';

    public function store(CreateContactRequest $request)
    {
        // The honeypot was filled: answered like a message that was sent, so a bot learns nothing, and nothing is kept.
        // Logged (never the words), so a person caught by it -- an autofilling browser -- can be spotted. SCRUM-588: the
        // address as a keyed hash (ClientAddress, like the registration limiter), never the raw IP.
        if ($request->isBot()) {
            Log::info('Contact us honeypot filled; message not stored.', ['address' => ClientAddress::key($request->ip()), 'type' => $request->validated('type'), 'signed_in' => (bool) $request->user()]);

            return $this->successResponse($request, ['contact' => new ContactResource($this->decoy($request->validated('type')))]);
        }

        $contact = CreateContactAction::new()->execute($request->user(), $request->values(), $request->about());
        // SCRUM-581: a confirmation to the sender and an alert to the administrators (best effort, never for the honeypot).
        NotifyContactMessageReceivedAction::new()->execute($contact, $request->user());

        return $this->successResponse($request, ['contact' => new ContactResource($contact)]);
    }

    // Looks like a real message: an id a little above the newest one, moving on with each bot post (never the same
    // twice in a row). The newest id is read once an hour, not on every bot post.
    private function decoy(string $type): Contact
    {
        Cache::add(self::DECOY_KEY, (int) Contact::query()->max('id') + random_int(1, 5), 3600);

        $contact = new Contact(['type' => $type]);
        $contact->id = (int) Cache::increment(self::DECOY_KEY, random_int(1, 3));
        $contact->created_at = now();

        return $contact;
    }
}
