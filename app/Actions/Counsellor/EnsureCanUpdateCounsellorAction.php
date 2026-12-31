<?php

namespace App\Actions\Counsellor;

use App\Actions\Action;
use App\DTOs\UpdateCounsellorDTO;
use App\DTOs\VerifyCounsellorDTO;
use App\Exceptions\CannotUpdateCounsellorException;
use App\Support\AdminAuthority;

class EnsureCanUpdateCounsellorAction extends Action
{
    public function execute(UpdateCounsellorDTO|VerifyCounsellorDTO $updateCounsellorDTO)
    {
        if (
            // SCRUM-587: an administrator, never on a counsellor caring for them or a ward.
            AdminAuthority::mayActOnCounsellor($updateCounsellorDTO->user, $updateCounsellorDTO->counsellor) ||
            $updateCounsellorDTO->user?->is($updateCounsellorDTO->counsellor?->user)
        ) {
            return;
        }

        throw new CannotUpdateCounsellorException('You are not authorized to update this counsellor.', 422);
    }
}
