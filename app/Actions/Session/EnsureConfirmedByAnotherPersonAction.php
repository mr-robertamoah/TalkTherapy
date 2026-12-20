<?php

namespace App\Actions\Session;

use App\Actions\Action;
use App\DTOs\CreateSessionDTO;
use App\Enums\SessionStatusEnum;
use App\Exceptions\SessionException;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\User;

// SCRUM-443: starting and ending a session take two people -- one asks (IN_SESSION_CONFIRMATION / HELD_CONFIRMATION,
// recorded as its updatedby), someone else confirms. Only the page hid the confirm button from whoever asked; the
// server let the same person confirm their own request, so one person could mark a session held (and bill an
// organisation for it) alone. The confirmer is on the other side: a client or member confirms a counsellor's request,
// a counsellor (or an administrator) a client's or member's.
class EnsureConfirmedByAnotherPersonAction extends Action
{
    public const SAME_PERSON = 'The other side of the session needs to confirm this: the client (or a member) for a counsellor, the counsellor for a client.';

    public function execute(CreateSessionDTO $createSessionDTO, string $requested): void
    {
        $session = $createSessionDTO->session;

        $confirming = ($requested === SessionStatusEnum::in_session->value && $session->status === SessionStatusEnum::in_session_confirmation->value)
            || ($requested === SessionStatusEnum::held->value && $session->status === SessionStatusEnum::held_confirmation->value);

        if (! $confirming) {
            return;
        }

        if (! self::askerOf($session)) {
            // SCRUM-539 (security L1): whoever asked no longer resolves (their account is gone) -- fail closed: only an
            // administrator can confirm it.
            if (! $createSessionDTO->user->isAdmin()) {
                throw new SessionException(__('sessions.errors.asker_gone'), 422);
            }

            return;
        }

        if (! self::mayConfirm($session, $createSessionDTO->user)) {
            throw new SessionException(self::SAME_PERSON, 422);
        }
    }

    // SCRUM-539: whether $viewer may confirm the start or end waiting on $session -- the rule above, as a yes/no.
    // SessionResource sends it to each viewer as viewerConfirms (about the viewer only, never who asked), so the page
    // offers the confirm actions by the server's own rule. Says nothing about the session's status: callers check it.
    public static function mayConfirm(Session $session, ?User $viewer): bool
    {
        // Security N1: only someone taking part (or an administrator) -- never someone reading a public group's sessions.
        if (! $viewer || (! $viewer->isAdmin() && ! $session->isParticipant($viewer))) {
            return false;
        }

        $askerUser = self::askerOf($session);

        // Whoever asked is gone (security L1): only an administrator.
        if (! $askerUser) {
            return $viewer->isAdmin();
        }

        // The other side (security review): in a group, two members -- or a counsellor's second account among them --
        // could otherwise start and end a session (and bill it) without its counsellor.
        return ! $askerUser->is($viewer)
            && self::counsellorSide($askerUser, $session->for) !== self::counsellorSide($viewer, $session->for);
    }

    private static function askerOf(Session $session): ?User
    {
        $asker = $session->updatedby;

        return $asker instanceof Counsellor ? $asker->user : ($asker instanceof User ? $asker : null);
    }

    // The counsellors' side: a counsellor of the therapy or group (its creator included -- isCounsellor matches on
    // addedby), or an administrator who isn't taking part as its client or one of its members. SCRUM-539 (security L4):
    // an administrator who is a member of a group (perhaps anonymously) stands with the members, so confirming -- and
    // what the page shows -- never singles them out as staff.
    private static function counsellorSide(User $user, Therapy|GroupTherapy|null $therapy): bool
    {
        if (! $therapy) {
            return $user->isAdmin();
        }

        if ($user->counsellor && $therapy->isCounsellor($user->counsellor)) {
            return true;
        }

        if (! $user->isAdmin()) {
            return false;
        }

        $takesPartAsClient = $therapy instanceof GroupTherapy
            ? ($therapy->isUser($user) || $therapy->membershipOf($user) !== null)
            : (bool) $therapy->isUser($user);

        return ! $takesPartAsClient;
    }
}
