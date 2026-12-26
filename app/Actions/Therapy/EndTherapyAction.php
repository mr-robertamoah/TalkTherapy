<?php

namespace App\Actions\Therapy;

use App\Actions\Action;
use App\DTOs\CreateTherapyDTO;
use App\DTOs\GroupTherapyDTO;
use App\Enums\TherapyStatusEnum;
use App\Models\Therapy;
use Illuminate\Support\Facades\DB;

class EndTherapyAction extends Action
{
    public function execute(CreateTherapyDTO|GroupTherapyDTO $dto)
    {
        $therapy = $dto::class == GroupTherapyDTO::class ? $dto->groupTherapy : $dto->therapy;

        // SCRUM-500 (review nit 7): an ended therapy accepts no offers -- pending ones are closed, under the therapy's row
        // lock (the lock a new offer re-checks under). SCRUM-556 (security M1): the therapy row first, then its unfinished
        // sessions (EnsureNoSessionAwaitsItsEndAction), all in one transaction -- a session waiting for its end, or running
        // past it, refuses the end for anyone but an administrator, and nothing has changed.
        DB::transaction(function () use ($therapy, $dto) {
            $therapy::query()->lockForUpdate()->findOrFail($therapy->id, ['id']);
            $therapy->refresh();

            EnsureNoSessionAwaitsItsEndAction::new()->execute($dto->user, $therapy);

            if ($therapy instanceof Therapy) {
                $acceptedOffers = $therapy->acceptsOffers();
                $therapy->update(['status' => TherapyStatusEnum::ended->value]);
                CloseOpenOffersOnTherapyAction::new()->ifNoLongerAccepted($therapy, $acceptedOffers);
            } else {
                $therapy->update(['status' => TherapyStatusEnum::ended->value]);
            }

            $therapy->endSessions();
        });

        // TODO dispatch update event
        return $therapy->refresh();
    }
}
