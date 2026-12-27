<?php

namespace App\Actions\Therapy;

use App\Actions\Action;
use App\DTOs\CreateTherapyDTO;
use App\Enums\TherapyStatusEnum;
use App\Support\SimulatedPayments;

class CreateTherapyAction extends Action
{
    public function execute(CreateTherapyDTO $createTherapyDTO)
    {
        $therapy = $createTherapyDTO->user->addedTherapies()->make([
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

        // SCRUM-564 (SCRUM-561): started while payments are simulated -- its payments stay simulated (free) for good,
        // after the switch goes off too (SimulatedPayments::appliesTo()). Every therapy, paid or not: a free one can be
        // made paid later. Not fillable, so never from request data -- set here, once.
        $therapy->payments_simulated_at = SimulatedPayments::isOn() ? now() : null;
        $therapy->save();

        if ($createTherapyDTO->cases && count($createTherapyDTO->cases)) {
            $therapy->cases()->attach($createTherapyDTO->cases);
        }

        return $therapy->refresh();
    }
}
