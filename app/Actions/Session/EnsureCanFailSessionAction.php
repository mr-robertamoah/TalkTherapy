<?php

namespace App\Actions\Session;

use App\Actions\Action;
use App\DTOs\CreateSessionDTO;
use App\Exceptions\SessionException;
use App\Support\AdminAuthority;

// Marking a session failed (SessionService::failSession) is for the client, a group's creator, its counsellors and
// administrators -- not a group's plain members -- and only once its end time has passed. SCRUM-539: this was
// EnsureCanEndSessionAction; ending a session now takes any participant (EnsureCanUpdateSessionStatusAction), since in a
// group run by a counsellor the members are the only other side to confirm the counsellor's end.
class EnsureCanFailSessionAction extends Action
{
    public function execute(CreateSessionDTO $createSessionDTO): void
    {
        $user = $createSessionDTO->user;

        // SCRUM-339: participation first, with the same refusal as every other session action --
        // only then the end-time rule, which is safe to explain to a participant.
        $isAdmin = AdminAuthority::over($user, $createSessionDTO->session ?? $createSessionDTO->for);
        $isParticipant = $isAdmin
            || $createSessionDTO->for->isUser($user)
            || ($user->counsellor && $createSessionDTO->for->isCounsellor($user->counsellor));

        // SCRUM-605: and, as every status change, only someone who can see it (a creator the payment gate keeps out of a
        // paid session can't mark it failed either).
        if (! $isParticipant || (! $isAdmin && ! EnsureCanUpdateSessionStatusAction::maySee($createSessionDTO->session, $user))) {
            throw new SessionException(EnsureCanUpdateSessionStatusAction::NOT_ALLOWED, 422);
        }

        EnsureSessionIsPastItsEndAction::new()->execute($createSessionDTO);
    }
}
