<?php

namespace App\Actions\User;

use App\Actions\Action;
use App\DTOs\GetGuardianshipDTO;
use App\Exceptions\UserException;
use App\Support\AdminAuthority;

class EnsureCanUpdateGuardianshipAction extends Action
{
    public function execute(GetGuardianshipDTO $getGuardianshipDTO)
    {
        if (
            // SCRUM-587 (M3, F2): an administrator, but never on a guardianship of their own or a ward's.
            AdminAuthority::overGuardianship($getGuardianshipDTO->user, $getGuardianshipDTO->guardianship) ||
            $getGuardianshipDTO->guardianship->guardian_id == $getGuardianshipDTO->user->id
        ) {
            return;
        }

        throw new UserException('You cannot remove this guardianship because you are not the guardian.', 422);
    }
}
