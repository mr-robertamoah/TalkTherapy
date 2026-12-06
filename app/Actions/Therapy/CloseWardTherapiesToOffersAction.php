<?php

namespace App\Actions\Therapy;

use App\Actions\Action;
use App\Models\Therapy;
use App\Models\User;
use Illuminate\Support\Facades\DB;

// SCRUM-500 (review M1): a minor who has just lost their last active guardian (HandleGuardianLossAction -- a guardian
// removed, suspended or deleted, a safeguarding exception ending, or a date-of-birth change making them a minor without
// one) has "open to offers" and "show the story" switched off on every therapy of theirs, and counsellors' pending
// offers closed (CloseOpenOffersOnTherapyAction), each under that therapy's row lock. They stay off when a guardian
// comes back (restored or newly linked): the minor turns them on again, and that tells the guardian then
// (TherapyService), so a new guardian is never left unaware. Not the guardian's block (offers_closed_by_guardian_at):
// nobody chose to block it. Returns how many therapies were switched off.
class CloseWardTherapiesToOffersAction extends Action
{
    public function execute(User $ward): int
    {
        $ids = Therapy::query()
            ->whereAddedby($ward)
            ->where(fn ($query) => $query->where('open_to_offers', true)->orWhere('offers_show_story', true))
            ->pluck('id');

        foreach ($ids as $id) {
            DB::transaction(function () use ($id) {
                $therapy = Therapy::query()->lockForUpdate()->find($id);

                if (! $therapy) {
                    return;
                }

                $acceptedOffers = $therapy->acceptsOffers();
                $therapy->update(['open_to_offers' => false, 'offers_show_story' => false]);
                CloseOpenOffersOnTherapyAction::new()->ifNoLongerAccepted($therapy, $acceptedOffers);
            });
        }

        return $ids->count();
    }
}
