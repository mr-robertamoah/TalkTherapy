<?php

namespace App\Actions\User;

use App\Actions\Action;
use App\Exceptions\UserException;
use App\Models\User;

class EnsureUserMeetsTherapyRequirementsAction extends Action
{
    // SCRUM-587: an administrator asking for therapy for themselves (a therapy, or a group they start as a client) gives
    // a date of birth and verifies their email like any client -- age rules and guardian cover hang on that date. The
    // old exemption stays only for an administrator starting a group as its counsellor ($asCounsellor).
    public function execute(User $user, bool $throwException = true, bool $asCounsellor = false): bool
    {
        if (($asCounsellor && $user->isAdmin()) || ((bool) $user->dob && (bool) $user->email_verified_at)) {
            return true;
        }

        if (! $throwException) {
            return false;
        }

        throw new UserException(
            'User cannot partake in a therapy because of any or a combination of the following: you do not have a verified email, you have not set date of birth.',
            422
        );
    }
}
