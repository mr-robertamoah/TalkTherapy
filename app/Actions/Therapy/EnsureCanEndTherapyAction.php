<?php

namespace App\Actions\Therapy;

use App\Actions\Action;
use App\DTOs\CreateTherapyDTO;
use App\DTOs\GroupTherapyDTO;
use App\Enums\TherapySessionTypeEnum;
use App\Exceptions\TherapyException;
use App\Support\AdminAuthority;

class EnsureCanEndTherapyAction extends Action
{
    public function execute(CreateTherapyDTO|GroupTherapyDTO $dto)
    {
        $therapy = $dto::class == GroupTherapyDTO::class ? $dto->groupTherapy : $dto->therapy;
        $sessionsHeld = $therapy->sessionsHeld;

        if (
            AdminAuthority::over($dto->user, $therapy) ||
            ($sessionsHeld && $therapy->session_type == TherapySessionTypeEnum::periodic->value)
        ) {
            return;
        }

        // Security review (SCRUM-343): was `: $dto->therapy`, which put the whole Therapy model
        // (as JSON) into this message.
        $type = $dto::class == GroupTherapyDTO::class ? 'group therapy' : 'therapy';
        throw new TherapyException("You are not allowed to end {$type} with name: {$therapy->name}. You are either not authorized or there are less than the required held sessions.", 422);
    }
}
