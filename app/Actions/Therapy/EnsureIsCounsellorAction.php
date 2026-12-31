<?php

namespace App\Actions\Therapy;

use App\Actions\Action;
use App\DTOs\AssistTherapyDTO;
use App\DTOs\CreateDiscussionDTO;
use App\Exceptions\MustBeCounsellorException;

class EnsureIsCounsellorAction extends Action
{
    public function execute(AssistTherapyDTO|CreateDiscussionDTO $assistTherapyDTO)
    {
        // SCRUM-587 (M3): a counsellor profile, administrator or not -- offering help or starting a discussion is done as a
        // counsellor (an administrator without one used to pass here, then fail further on).
        if ($assistTherapyDTO->user->counsellor) {
            return;
        }

        throw new MustBeCounsellorException('You have to be a counsellor to perform this action.', 422);
    }
}
