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
        // SCRUM-587: the counsellor themselves first; then an administrator, never on a counsellor caring for them or a
        // ward (refused with its own message).
        if ($updateCounsellorDTO->user?->is($updateCounsellorDTO->counsellor?->user)) {
            return;
        }

        AdminAuthority::refuseIfCaredForBy($updateCounsellorDTO->user, $updateCounsellorDTO->counsellor);

        if (AdminAuthority::overCounsellor($updateCounsellorDTO->user, $updateCounsellorDTO->counsellor)) {
            return;
        }

        throw new CannotUpdateCounsellorException('You are not authorized to update this counsellor.', 422);
    }
}
