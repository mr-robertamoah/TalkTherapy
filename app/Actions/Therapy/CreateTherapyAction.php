<?php

namespace App\Actions\Therapy;

use App\Actions\Action;
use App\DTOs\CreateTherapyDTO;
use App\Enums\TherapyStatusEnum;

class CreateTherapyAction extends Action
{
    public function execute(CreateTherapyDTO $createTherapyDTO)
    {
        $therapy = $createTherapyDTO->user->addedTherapies()->create([
            'status' => TherapyStatusEnum::pending->value,
            'public' => $createTherapyDTO->public,
            'payment_type' => $createTherapyDTO->paymentType,
            'session_type' => $createTherapyDTO->sessionType,
            'allow_in_person' => $createTherapyDTO->allowInPerson,
            'name' => $createTherapyDTO->name,
            'anonymous' => $createTherapyDTO->anonymous,
            'max_sessions' => $createTherapyDTO->maxSessions,
            'background_story' => $createTherapyDTO->backgroundStory,
            // SCRUM-500: off unless asked for (EnsureCanOpenTherapyToOffersAction has checked it may be).
            'open_to_offers' => (bool) $createTherapyDTO->openToOffers,
            'offers_show_story' => (bool) $createTherapyDTO->offersShowStory,
            // TT-4.10a/SCRUM-290: captured once, here, from the client's OWN live isAdult() at
            // this exact moment -- see the column's own migration for why this must stay stable
            // regardless of a later dob edit.
            'client_was_minor_at_creation' => ! $createTherapyDTO->user->isAdult(),
            'payment_data' => [
                'per' => $createTherapyDTO->per,
                'amount' => $createTherapyDTO->amount,
                'currency' => $createTherapyDTO->currency,
                'inPersonAmount' => $createTherapyDTO->inPersonAmount ?: '',
                // SCRUM-217/TT-7.5a: defaults to trust-based (false) when not provided.
                'strictPaymentGate' => (bool) ($createTherapyDTO->strictPaymentGate ?? false),
            ],
        ]);

        if ($createTherapyDTO->cases && count($createTherapyDTO->cases)) {
            $therapy->cases()->attach($createTherapyDTO->cases);
        }

        return $therapy->refresh();
    }
}
