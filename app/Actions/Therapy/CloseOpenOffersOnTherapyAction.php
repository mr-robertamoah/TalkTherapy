<?php

namespace App\Actions\Therapy;

use App\Actions\Action;
use App\Enums\RequestStatusEnum;
use App\Models\Request;
use App\Models\Therapy;

// SCRUM-500 (TT-4.43b): when a therapy stops accepting offers (open to offers turned off by its client or guardian, or a
// public therapy made private while not open), counsellors' pending offers on it are closed -- INCONSEQUENCIAL, as when
// another counsellor is accepted (RespondToTherapyAssistanceRequestAction). The client's own invitations to counsellors
// are their choice and stay pending. Nobody is notified: the counsellor sees the row's status, and the daily offer cap
// still counts the closed offer (EnsureCounsellorOfferCapAction counts every status). Run under the therapy's row lock,
// the lock a new offer re-checks under (TherapyService), so none is left pending. Returns how many were closed.
class CloseOpenOffersOnTherapyAction extends Action
{
    public const REASON = 'This therapy is no longer open to offers.';

    public function execute(Therapy $therapy): int
    {
        return Request::query()
            ->whereFor($therapy)
            ->wherePending()
            ->whereAssistanceOffer()
            ->update([
                'status' => RequestStatusEnum::inconsequencial->value,
                'responded_at' => now(),
                'data' => ['reason' => self::REASON],
            ]);
    }
}
