<?php

namespace App\Actions\Therapy;

use App\Actions\Action;
use App\DTOs\CreateTherapyDTO;
use App\DTOs\GroupTherapyDTO;
use App\Exceptions\TherapyCreationDataIsNotValidException;
use App\Support\TherapyPrice;

// SCRUM-592: an update may not change a therapy's or group's price -- its payment type, per, amount, currency or
// in-person amount -- once anyone has paid or a session has been held (TherapyPrice::isLocked). The edit forms hide
// those fields then too; this is the server's own refusal. Only asked when the update would change the price, so
// resending the stored values alongside another change is never refused. Who may change it is unchanged: whoever may
// update the therapy (EnsureCanUpdateTherapyAction -- its creator, or an administrator overseeing it).
class EnsureTherapyPriceCanChangeAction extends Action
{
    public function execute(CreateTherapyDTO|GroupTherapyDTO $dto): void
    {
        $therapy = $dto instanceof GroupTherapyDTO ? $dto->groupTherapy : $dto->therapy;

        if (! $therapy) {
            return;
        }

        $changes = [];
        foreach (TherapyPrice::FIELDS as $field) {
            $changes[$field] = $dto->$field;
        }

        if (TherapyPrice::wouldChange($therapy, $dto->paymentType, $changes) && TherapyPrice::isLocked($therapy)) {
            throw new TherapyCreationDataIsNotValidException(__('therapy.price.locked'), 422);
        }
    }
}
