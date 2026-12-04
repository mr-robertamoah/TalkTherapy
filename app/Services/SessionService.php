<?php

namespace App\Services;

use App\Actions\Admin\RecordAdminContentReadAction;
use App\Actions\Message\EnsureUserCanAccessTherapyContentAction;
use App\Actions\Recording\EndSessionRecordingsAction;
use App\Actions\Session\AfterSessionCreatedAction;
use App\Actions\Session\ChangeSessionStatusAction;
use App\Actions\Session\CreateSessionAction;
use App\Actions\Session\DeleteSessionAction;
use App\Actions\Session\EnsureCanChangeSessionTopicAction;
use App\Actions\Session\EnsureCanCreateSessionAction;
use App\Actions\Session\EnsureCanDeleteSessionAction;
use App\Actions\Session\EnsureCanEndSessionAction;
use App\Actions\Session\EnsureCanUpdateSessionAction;
use App\Actions\Session\EnsureCanUpdateSessionStatusAction;
use App\Actions\Session\EnsureCanViewCounsellorCalendarAction;
use App\Actions\Session\EnsureConfirmedByAnotherPersonAction;
use App\Actions\Session\EnsureSessionDataIsValidAction;
use App\Actions\Session\EnsureSessionExistsAction;
use App\Actions\Session\EnsureTherapyExistsAction;
use App\Actions\Session\GetCounsellorCalendarSessionsAction;
use App\Actions\Session\SetCurrentTopicOfSessionAction;
use App\Actions\Session\UnsetCurrentTopicOfSessionAction;
use App\Actions\Session\UpdateSessionAction;
use App\Actions\SessionAttendance\EnsureCanViewSessionAttendanceAction;
use App\Actions\Therapy\EnsureTherapyCanProceedAction;
use App\Actions\TherapyTopic\EnsureTherapyTopicExistsAction;
use App\DTOs\CreateSessionDTO;
use App\DTOs\GetCounsellorCalendarSessionsDTO;
use App\DTOs\GetSessionsDTO;
use App\Enums\PaginationEnum;
use App\Enums\SessionStatusEnum;
use App\Enums\SessionTypeEnum;
use App\Events\SessionTopicSetEvent;
use App\Events\SessionTopicUnsetEvent;
use App\Events\SessionUpdatedEvent;
use App\Exceptions\SessionException;
use App\Http\Resources\SessionResource;
use App\Models\AdminContentAccess;
use App\Models\Session;
use App\Models\User;
use App\Notifications\SessionDeletedNotification;
use App\Notifications\SessionStatusChangedNotification;
use App\Notifications\SessionUpdatedNotification;
use App\Support\InPerson;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

class SessionService extends Service
{
    public const CANNOT_FAIL = 'Only a session that never started can be marked as failed.';

    // SCRUM-471 (the user's decision): a held session is final -- only an administrator can reopen or abandon it.
    public const HELD_IS_FINAL = 'This session has been held, so it can no longer be changed.';

    public function getSessions(GetSessionsDTO $getSessionsDTO)
    {
        $user = $getSessionsDTO->user;
        $therapy = $getSessionsDTO->therapy;

        if (! $therapy) {
            return [];
        }

        // SCRUM-74: the previous `$user?->isNotAdmin() && ...` form silently skipped this
        // restriction entirely for an unauthenticated (null $user) request instead of denying
        // it -- this route is intentionally reachable by guests for PUBLIC therapies (mirroring
        // this endpoint's existing design), so a null $user must still see public sessions, but
        // must never fall through to the private/non-participant branch below.
        $isAdmin = $user?->isNotAdmin() === false;

        if (! $isAdmin && ! $therapy->public && (! $user || $therapy->isNotParticipant($user))) {
            return [];
        }

        $query = $therapy->sessions()->with('latestTransaction')->when($getSessionsDTO->name, function ($query) use ($getSessionsDTO) {
            $query->whereNameLike($getSessionsDTO->name);
        });

        $sessions = $query->latest()->paginate(PaginationEnum::preferencesPagination->value);
        // SCRUM-368: SessionResource asks each session's `for` who may see its payment status.
        $sessions->getCollection()->each->setRelation('for', $therapy);

        return SessionResource::collection($sessions);
    }

    // Aggregates a counsellor's own sessions across every Therapy/GroupTherapy they're currently
    // assigned to (SCRUM-212/TT-2.6a) -- distinct from getSessions() above, which is always
    // scoped to one Therapy/GroupTherapy at a time.
    public function getCounsellorCalendarSessions(GetCounsellorCalendarSessionsDTO $dto)
    {
        EnsureCanViewCounsellorCalendarAction::new()->execute($dto);

        $sessions = GetCounsellorCalendarSessionsAction::new()->execute($dto);

        return SessionResource::collection($sessions);
    }

    public function createSession(CreateSessionDTO $createSessionDTO)
    {
        EnsureTherapyExistsAction::new()->execute($createSessionDTO);

        EnsureCanCreateSessionAction::new()->execute($createSessionDTO);

        EnsureTherapyCanProceedAction::new()->execute($createSessionDTO->user, $createSessionDTO->for);

        EnsureSessionDataIsValidAction::new()->execute($createSessionDTO);

        $session = CreateSessionAction::new()->execute($createSessionDTO);

        AfterSessionCreatedAction::new()->execute($session, $createSessionDTO->user);

        return $session;
    }

    public function updateSession(CreateSessionDTO $createSessionDTO)
    {
        EnsureSessionExistsAction::new()->execute($createSessionDTO);

        EnsureCanUpdateSessionAction::new()->execute($createSessionDTO);

        EnsureTherapyCanProceedAction::new()->execute($createSessionDTO->user, $createSessionDTO->session->for);

        EnsureSessionDataIsValidAction::new()->execute($createSessionDTO);

        $session = UpdateSessionAction::new()->execute($createSessionDTO);

        Notification::send(
            $session->otherParticipants($createSessionDTO->user),
            new SessionUpdatedNotification($session)
        );

        return $session;
    }

    // SCRUM-367: session broadcasts only announce a session (its id); each open page fetches it
    // here, so the same rules as its messages apply -- participants (or anyone, for a public
    // therapy), the strict payment gate, suspension (middleware). Null means "not yours to see".
    public function getSession(?Session $session, ?User $user): ?SessionResource
    {
        if (! $session || ! $user || ! EnsureUserCanAccessTherapyContentAction::new()->execute($session->for, $user, $session, $session->start_time)) {
            return null;
        }

        // SCRUM-360: once per admin per session per ten minutes -- an open page refetches on every
        // live update.
        $inPerson = $session->type === SessionTypeEnum::in_person->value;

        if (Cache::add("admin-session-read:{$user->id}:{$session->id}", 1, 600)) {
            RecordAdminContentReadAction::new()->execute($user, AdminContentAccess::SESSION, $session, $session->for);

            // SCRUM-445: SessionResource gives an administrator an in-person session's attendance register too -- never
            // public, so logged without the therapy as context.
            if ($inPerson && EnsureCanViewSessionAttendanceAction::readsAsAdministrator($session, $user)) {
                RecordAdminContentReadAction::new()->execute($user, AdminContentAccess::SESSION_ATTENDANCE, $session);
            }
        }

        // Every open page fetches here on each live update: load what SessionResource reads at once (attendance only
        // for an in-person session, SCRUM-445).
        $session->loadMissing(['topics', 'cases', 'addedby', 'updatedby', 'latestTransaction', ...($inPerson ? ['attendances'] : [])]);

        return new SessionResource($session);
    }

    public function endSession(CreateSessionDTO $createSessionDTO)
    {
        EnsureSessionExistsAction::new()->execute($createSessionDTO);

        EnsureCanEndSessionAction::new()->execute($createSessionDTO);

        $session = $this->underSessionLock($createSessionDTO, function () use ($createSessionDTO) {
            EnsureConfirmedByAnotherPersonAction::new()->execute($createSessionDTO, SessionStatusEnum::held->value);

            return ChangeSessionStatusAction::new()->execute($createSessionDTO, SessionStatusEnum::held->value);
        });

        // SCRUM-491 (review H1/M1): a recording can't outlive its session -- stopped from the queue (kept, not deleted).
        EndSessionRecordingsAction::queue($session->id);

        broadcast(new SessionUpdatedEvent($session))->toOthers();

        Notification::send(
            $createSessionDTO->session->otherParticipants($createSessionDTO->user),
            new SessionStatusChangedNotification($session)
        );

        return $session;
    }

    public function getInSession(CreateSessionDTO $createSessionDTO)
    {
        EnsureSessionExistsAction::new()->execute($createSessionDTO);

        EnsureCanUpdateSessionStatusAction::new()->execute($createSessionDTO);

        EnsureTherapyCanProceedAction::new()->execute($createSessionDTO->user, $createSessionDTO->session->for);

        $session = $this->underSessionLock($createSessionDTO, function () use ($createSessionDTO) {
            $this->ensureNotHeldUnlessAdmin($createSessionDTO);

            EnsureConfirmedByAnotherPersonAction::new()->execute($createSessionDTO, SessionStatusEnum::in_session->value);

            // SCRUM-443: an in-person session doesn't start while someone under 18 is taking part (one booked before the rule).
            if ($createSessionDTO->session->type === SessionTypeEnum::in_person->value && InPerson::hasMinorClient($createSessionDTO->session->for)) {
                throw new SessionException(InPerson::refusalFor($createSessionDTO->user, $createSessionDTO->session->for), 422);
            }

            return ChangeSessionStatusAction::new()->execute($createSessionDTO, SessionStatusEnum::in_session->value);
        });

        broadcast(new SessionUpdatedEvent($session))->toOthers();

        Notification::send(
            $createSessionDTO->session->otherParticipants($createSessionDTO->user),
            new SessionStatusChangedNotification($session)
        );

        return $session;
    }

    public function abandonSession(CreateSessionDTO $createSessionDTO)
    {
        EnsureSessionExistsAction::new()->execute($createSessionDTO);

        EnsureCanUpdateSessionStatusAction::new()->execute($createSessionDTO);

        // SCRUM-471: under the session lock, as the other status changes, so the held check reads the status as it is.
        $session = $this->underSessionLock($createSessionDTO, function () use ($createSessionDTO) {
            $this->ensureNotHeldUnlessAdmin($createSessionDTO);

            return ChangeSessionStatusAction::new()->execute($createSessionDTO, SessionStatusEnum::abandoned->value);
        });

        // SCRUM-491 (review H1/M1): a recording can't outlive its session -- stopped from the queue (kept, not deleted).
        EndSessionRecordingsAction::queue($session->id);

        broadcast(new SessionUpdatedEvent($session))->toOthers();

        Notification::send(
            $createSessionDTO->session->otherParticipants($createSessionDTO->user),
            new SessionStatusChangedNotification($session)
        );

        return $session;
    }

    public function failSession(CreateSessionDTO $createSessionDTO)
    {
        EnsureSessionExistsAction::new()->execute($createSessionDTO);

        EnsureCanEndSessionAction::new()->execute($createSessionDTO);

        $session = $this->underSessionLock($createSessionDTO, function () use ($createSessionDTO) {
            // SCRUM-450: only a session that never started can be marked failed -- never one that was held (and
            // perhaps billed), abandoned or under way. Checked under the lock, against the status as it is now.
            if (! in_array($createSessionDTO->session->status, [
                SessionStatusEnum::pending->value,
                SessionStatusEnum::in_session_confirmation->value,
            ], true)) {
                throw new SessionException(self::CANNOT_FAIL, 422);
            }

            return ChangeSessionStatusAction::new()->execute($createSessionDTO, SessionStatusEnum::failed->value);
        });

        // SCRUM-491 (review H1/M1): a recording can't outlive its session -- stopped from the queue (kept, not deleted).
        EndSessionRecordingsAction::queue($session->id);

        Notification::send(
            $createSessionDTO->session->otherParticipants($createSessionDTO->user),
            new SessionStatusChangedNotification($session)
        );

        return $session;
    }

    public function deleteSession(CreateSessionDTO $createSessionDTO)
    {
        EnsureSessionExistsAction::new()->execute($createSessionDTO);

        EnsureCanDeleteSessionAction::new()->execute($createSessionDTO);

        $session = DeleteSessionAction::new()->execute($createSessionDTO);

        Notification::send(
            $createSessionDTO->session->otherParticipants($createSessionDTO->user),
            new SessionDeletedNotification($session)
        );

        return $session;
    }

    public function setCurrentTopic(CreateSessionDTO $createSessionDTO)
    {
        EnsureSessionExistsAction::new()->execute($createSessionDTO);

        // SCRUM-339: authorize before the topic lookup, so a refused caller can't probe topic ids.
        EnsureCanChangeSessionTopicAction::new()->execute($createSessionDTO);

        // SCRUM-363: running a session's topics is counsellor work.
        EnsureTherapyCanProceedAction::new()->execute($createSessionDTO->user, $createSessionDTO->session->for, includeTarget: false);

        EnsureTherapyTopicExistsAction::new()->execute($createSessionDTO);

        $session = SetCurrentTopicOfSessionAction::new()->execute($createSessionDTO);

        broadcast(new SessionTopicSetEvent($session))->toOthers();

        return $session;
    }

    public function unsetCurrentTopic(CreateSessionDTO $createSessionDTO)
    {
        EnsureSessionExistsAction::new()->execute($createSessionDTO);

        // SCRUM-339: authorize before the topic lookup, so a refused caller can't probe topic ids.
        EnsureCanChangeSessionTopicAction::new()->execute($createSessionDTO);

        EnsureTherapyCanProceedAction::new()->execute($createSessionDTO->user, $createSessionDTO->session->for, includeTarget: false);

        EnsureTherapyTopicExistsAction::new()->execute($createSessionDTO);

        $session = UnsetCurrentTopicOfSessionAction::new()->execute($createSessionDTO);

        broadcast(new SessionTopicUnsetEvent($session))->toOthers();

        return $session;
    }

    // SCRUM-445: a status change runs on the session as it is now, under its row lock -- so starting, ending or failing
    // it can't interleave with closing it as a no-show (CloseSessionAsNoShowAction takes the same lock). The checks that
    // read its status run inside $change too. Billing stays where it is (ChangeSessionStatusAction, after the write).
    // SCRUM-471: a held session is final (its star and its billing stand on it) -- reopening or abandoning one is for an
    // administrator only. Failing one is refused for everyone (CANNOT_FAIL). Run under the session lock.
    private function ensureNotHeldUnlessAdmin(CreateSessionDTO $createSessionDTO): void
    {
        if ($createSessionDTO->session->status === SessionStatusEnum::held->value && ! $createSessionDTO->user->isAdmin()) {
            throw new SessionException(self::HELD_IS_FINAL, 422);
        }
    }

    private function underSessionLock(CreateSessionDTO $createSessionDTO, callable $change)
    {
        return DB::transaction(function () use ($createSessionDTO, $change) {
            $for = $createSessionDTO->session->for;
            $createSessionDTO->session = Session::query()->whereKey($createSessionDTO->session->id)->lockForUpdate()->first() ?? $createSessionDTO->session;
            $createSessionDTO->session->setRelation('for', $for);

            return $change();
        });
    }
}
