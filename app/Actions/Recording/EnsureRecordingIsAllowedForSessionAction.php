<?php

namespace App\Actions\Recording;

use App\Actions\Action;
use App\Actions\Video\EnsureVideoIsAvailableForSessionAction;
use App\Exceptions\RecordingNotAllowedException;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\User;
use App\Support\SessionRecordingFeature;

// SCRUM-489 (TT-3.4b): the one gate every recording entry point (ask, consent, start) passes through, on the server
// -- the UI hiding the button is never the control. Recording is for 1:1 adult sessions only (the user's decision,
// 2026-12-04): never groups, anonymous therapies, urgent help chats or a minor on either side.
//
// The video gate runs first, so a non-participant gets its generic denial whatever the session is, and only the two
// people in the session ever see why recording was refused. Everything it requires (an online session in progress,
// and a minor's guardian video consent) a recording requires too.
class EnsureRecordingIsAllowedForSessionAction extends Action
{
    public function execute(Session $session, User $user): void
    {
        EnsureVideoIsAvailableForSessionAction::new()->execute($session, $user);

        // The flag, the provider and (outside local) storage and the webhook secret -- see SessionRecordingFeature.
        if (! SessionRecordingFeature::isOn()) {
            throw new RecordingNotAllowedException(RecordingNotAllowedException::UNAVAILABLE);
        }

        // A GroupTherapy session (and anything else that isn't an individual therapy).
        if (! $session->for instanceof Therapy) {
            throw new RecordingNotAllowedException;
        }

        $therapy = $session->for;

        if ($therapy->isHelpChat() || $session->is_help_chat || $therapy->anonymous) {
            throw new RecordingNotAllowedException;
        }

        $client = $therapy->addedby_type === User::class ? $therapy->addedby : null;
        $counsellorUser = $therapy->counsellor?->user;

        // Exactly the client and the counsellor: both there, and two different people.
        if (! $client || ! $counsellorUser || $client->is($counsellorUser)) {
            throw new RecordingNotAllowedException;
        }

        // A minor on either side. The client's creation-time snapshot or their date of birth today: either one saying
        // minor refuses, and no date of birth counts as a minor (User::ageForDob), so this fails closed.
        if ($therapy->clientIsMinor() || ! $client->isAdult() || ! $counsellorUser->isAdult()) {
            throw new RecordingNotAllowedException;
        }
    }
}
