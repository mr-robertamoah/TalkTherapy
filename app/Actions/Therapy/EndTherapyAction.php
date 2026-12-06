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

        if ($therapy instanceof Therapy) {
            // SCRUM-500 (review nit 7): an ended therapy accepts no offers -- pending ones are closed, under the therapy's
            // row lock (the lock a new offer re-checks under).
            DB::transaction(function () use ($therapy) {
                Therapy::query()->lockForUpdate()->findOrFail($therapy->id, ['id']);
                $therapy->refresh();

                $acceptedOffers = $therapy->acceptsOffers();
                $therapy->update(['status' => TherapyStatusEnum::ended->value]);
                CloseOpenOffersOnTherapyAction::new()->ifNoLongerAccepted($therapy, $acceptedOffers);
            });
        } else {
            $therapy->update([
                'status' => TherapyStatusEnum::ended->value,
            ]);
        }

        $therapy->endSessions();

        // TODO dispatch update event
        return $therapy->refresh();
    }
}
