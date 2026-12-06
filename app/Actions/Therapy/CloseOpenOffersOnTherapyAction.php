<?php

namespace App\Actions\Therapy;

use App\Actions\Action;
use App\Enums\RequestStatusEnum;
use App\Models\Request;
use App\Models\Therapy;

// SCRUM-500 (TT-4.43b): when a therapy stops accepting offers -- open to offers turned off (by its client, an admin, its
// guardian, or because a minor lost their last active guardian), a public therapy made private while not open, or the
// therapy ended -- counsellors' pending offers on it are closed: INCONSEQUENCIAL, as when another counsellor is accepted
// (RespondToTherapyAssistanceRequestAction). The client's own invitations to counsellors are their choice and stay
// pending. Nobody is notified: the counsellor sees the row's status, and the daily offer cap still counts the closed
// offer (EnsureCounsellorOfferCapAction counts every status). Run under the therapy's row lock, the lock a new offer
// re-checks under (TherapyService), so none is left pending. The offer ids are read first and updated by key (review
// nit 6), so the update locks only those rows. Returns how many were closed.
class CloseOpenOffersOnTherapyAction extends Action
{
    public const REASON = 'This therapy is no longer open to offers.';

    public function execute(Therapy $therapy): int
    {
        $ids = Request::query()
            ->whereFor($therapy)
            ->wherePending()
            ->whereAssistanceOffer()
            ->pluck('id');

        if ($ids->isEmpty()) {
            return 0;
        }

        return Request::query()
            ->whereKey($ids)
            ->wherePending()
            ->update([
                'status' => RequestStatusEnum::inconsequencial->value,
                'responded_at' => now(),
                'data' => ['reason' => self::REASON],
            ]);
    }

    // $acceptedOffers: Therapy::acceptsOffers() before the change, read under the same lock. Closes only when the change
    // took it from accepting offers to not.
    public function ifNoLongerAccepted(Therapy $therapy, bool $acceptedOffers): int
    {
        return $acceptedOffers && ! $therapy->acceptsOffers() ? $this->execute($therapy) : 0;
    }
}
