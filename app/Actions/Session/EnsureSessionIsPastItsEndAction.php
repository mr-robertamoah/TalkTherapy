<?php

namespace App\Actions\Session;

use App\Actions\Action;
use App\DTOs\CreateSessionDTO;
use App\Exceptions\SessionException;

// A session ends (SessionService::endSession) or is marked failed (failSession) only once its end time has passed --
// except by an administrator. Run after the caller's participation check (SCRUM-339): this refusal is safe to explain to
// a participant. SCRUM-539: moved out of the old EnsureCanEndSessionAction, which ending no longer uses.
class EnsureSessionIsPastItsEndAction extends Action
{
    public function execute(CreateSessionDTO $createSessionDTO): void
    {
        if (! $createSessionDTO->user->isAdmin() && ! now()->greaterThan($createSessionDTO->session->end_time)) {
            throw new SessionException('You can only end this session once its end time has passed.', 422);
        }
    }
}
