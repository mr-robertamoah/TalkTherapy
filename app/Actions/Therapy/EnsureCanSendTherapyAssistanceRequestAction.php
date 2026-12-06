<?php

namespace App\Actions\Therapy;

use App\Actions\Action;
use App\DTOs\AssistTherapyDTO;
use App\Exceptions\TherapyException;

// SCRUM-344: the authorization for POST /therapies/{therapyId}/assist, run before any check that
// could reveal anything about the therapy (it used to name the assigned counsellor to anyone).
// Allowed: the therapy's own client (inviting counsellors), or a counsellor the therapy accepts an offer from.
// SCRUM-500 (TT-4.43b): that is Therapy::acceptsOffersFrom() -- a public therapy, or a private one its client opened to
// offers; no counsellor yet, not ended, not a help chat; the counsellor not its client nor a guardian of theirs, and able
// to take on clients; a minor client with an active guardian. Every refusal is the same "not allowed", as for a missing
// therapy. Refused as before: a counsellor who can view a private therapy only through a discussion request about it,
// and an admin acting as a counsellor -- inviting counsellors onto a private therapy is its client's call.
class EnsureCanSendTherapyAssistanceRequestAction extends Action
{
    public function execute(AssistTherapyDTO $assistTherapyDTO): void
    {
        $therapy = $assistTherapyDTO->therapy;
        $user = $assistTherapyDTO->user;

        $isClient = $therapy->isUser($user);
        $isCounsellorWhoMayOffer = $user->counsellor && $therapy->acceptsOffersFrom($user->counsellor);

        if ($isClient || $isCounsellorWhoMayOffer) {
            return;
        }

        throw TherapyException::notAllowed();
    }
}
