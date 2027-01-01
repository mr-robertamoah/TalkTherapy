<?php

namespace App\Actions\Session;

use App\Actions\Action;
use App\Actions\Message\EnsureUserCanAccessTherapyContentAction;
use App\DTOs\CreateSessionDTO;
use App\Exceptions\SessionException;
use App\Models\Session;
use App\Models\User;
use App\Support\AdminAuthority;

class EnsureCanUpdateSessionStatusAction extends Action
{
    public const NOT_ALLOWED = 'You are not allowed to do that with this session.';

    public function execute(CreateSessionDTO $createSessionDTO, string $type = 'start')
    {
        $session = $createSessionDTO->session;
        $user = $createSessionDTO->user;

        if (AdminAuthority::over($user, $session)) {
            return;
        }

        // SCRUM-605 (the user's decision, 2027-01-01): only those who can see a paid session change its status -- its
        // counsellors, and members who paid for it or are covered (their organisation's retainer, a grant, a FREE session,
        // a late joiner's earlier session). A member the payment gate keeps out of it gets the refusal they get for any
        // session they can't see, so starting, ending (confirming either, SCRUM-539) or abandoning it is never theirs.
        if ($session->isParticipant($user) && self::maySee($session, $user)) {
            return;
        }

        // SCRUM-339: never names the session, and matches EnsureSessionExistsAction -- this refusal
        // also reaches people with no access to it.
        throw new SessionException(self::NOT_ALLOWED, 422);
    }

    // SCRUM-605: whether $user may see $session -- the rule opening it follows (SessionService::getSession: the strict
    // payment gate, with the session's start time for a group's late joiners). True where no gate applies.
    public static function maySee(Session $session, User $user): bool
    {
        return (bool) $session->for
            && EnsureUserCanAccessTherapyContentAction::new()->execute($session->for, $user, $session, $session->start_time);
    }
}
