<?php

namespace App\Services;

use App\Actions\Admin\RecordAdminContentReadAction;
use App\Actions\Admin\RecordAdminSessionCloseAction;
use App\Actions\Message\EnsureUserCanAccessTherapyContentAction;
use App\Actions\Recording\EndSessionRecordingsAction;
use App\Actions\Session\AfterSessionCreatedAction;
use App\Actions\Session\ChangeSessionStatusAction;
use App\Actions\Session\CreateSessionAction;
use App\Actions\Session\DeleteSessionAction;
use App\Actions\Session\EnsureCanChangeSessionTopicAction;
use App\Actions\Session\EnsureCanCreateSessionAction;
use App\Actions\Session\EnsureCanDeleteSessionAction;
use App\Actions\Session\EnsureCanFailSessionAction;
use App\Actions\Session\EnsureCanUpdateSessionAction;
use App\Actions\Session\EnsureCanUpdateSessionStatusAction;
use App\Actions\Session\EnsureCanViewCounsellorCalendarAction;
use App\Actions\Session\EnsureConfirmedByAnotherPersonAction;
use App\Actions\Session\EnsureSessionDataIsValidAction;
use App\Actions\Session\EnsureSessionExistsAction;
use App\Actions\Session\EnsureSessionIsPastItsEndAction;
use App\Actions\Session\EnsureSessionPaymentTypeCanChangeAction;
use App\Actions\Session\EnsureSessionTypeCanChangeAction;
use App\Actions\Session\EnsureTherapyExistsAction;
use App\Actions\Session\GetCounsellorCalendarSessionsAction;
use App\Actions\Session\GetGatedSessionIdsForViewerAction;
use App\Actions\Session\SetCurrentTopicOfSessionAction;
use App\Actions\Session\UnsetCurrentTopicOfSessionAction;
use App\Actions\Session\UpdateSessionAction;
use App\Actions\SessionAttendance\EnsureCanRecordSessionAttendanceAction;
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
use App\Models\Message;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\User;
use App\Notifications\SessionDeletedNotification;
use App\Notifications\SessionStatusChangedNotification;
use App\Notifications\SessionUpdatedNotification;
use App\Support\AdminAuthority;
use App\Support\InPerson;
use App\Support\TherapyPrice;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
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
        // SCRUM-587: an administrator lists a private therapy's sessions only where they oversee it.
        $isAdmin = $user !== null && AdminAuthority::over($user, $therapy);

        if (! $isAdmin && ! $therapy->public && (! $user || $therapy->isNotParticipant($user))) {
            return [];
        }

        $gate = GetGatedSessionIdsForViewerAction::new();
        // SCRUM-613: whether a session has messages, and listing those first, only for a signed-in viewer -- a guest can
        // list a public therapy's sessions but never read their messages.
        $messagesFirst = $user && $getSessionsDTO->messagesFirst;
        // SCRUM-601 (review M1): a name search never finds a session whose name is hidden from this viewer -- those are
        // left out before paging. SCRUM-613 (review L2): worked out once, for the search and the messages-first order.
        $hidden = $getSessionsDTO->name || $messagesFirst ? $gate->allGatedIds($therapy, $user) : [];

        $query = $therapy->sessions()->with('latestTransaction')
            // SCRUM-613: whether a session has any message -- every row its message list would show this viewer (deleted
            // and other people's confidential ones included: the list shows them as such). SessionResource sends it only
            // for a session the viewer may read.
            ->when($user, fn ($query) => $query->withExists(['messages as has_messages' => fn ($query) => $query->withTrashed()]))
            ->when($getSessionsDTO->name, function ($query) use ($getSessionsDTO, $hidden) {
                $query->whereNameLike($getSessionsDTO->name)->whereKeyNot($hidden);
            })
            ->when($messagesFirst, fn ($query) => $query->orderByDesc($this->readableMessageExists($hidden)));

        $sessions = $query->latest()->paginate(PaginationEnum::preferencesPagination->value);
        // SCRUM-368: SessionResource asks each session's `for` who may see its payment status.
        $sessions->getCollection()->each->setRelation('for', $therapy);

        // SCRUM-601: a session the strict payment gate keeps from this viewer is listed by its time, status and a
        // "Payment needed" label only (SessionResource) -- as "My sessions" does for an unpaid member.
        $gate->mark($therapy, $user, $sessions->getCollection());

        // SCRUM-615: an administrator listing a private therapy's or group's sessions only because they oversee it -- one
        // row per page fetched, about the therapy or group (RecordAdminContentReadAction skips a participant and a
        // public one).
        if ($isAdmin) {
            RecordAdminContentReadAction::new()->execute($user, AdminContentAccess::SESSION_LIST, $therapy, $therapy, page: $sessions->currentPage());
        }

        return SessionResource::collection($sessions);
    }

    // SCRUM-613: for ordering the chat's session picker -- 1 for a session with a message, NULL otherwise. A session in
    // $gated (kept from this viewer by the payment gate) never sorts ahead: its place in the list would say it has messages.
    private function readableMessageExists(array $gated): Builder
    {
        return Message::withTrashed()->toBase()->selectRaw('1')
            ->whereColumn('messages.for_id', 'sessions.id')
            ->where('messages.for_type', Session::class)
            ->whereNotIn('messages.for_id', $gated)
            ->limit(1);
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

        $session = $this->changesPrice($createSessionDTO)
            // SCRUM-605: a session's payment type and its online/in-person type are part of its price -- changed under the
            // rows a payment starting locks (TherapyPrice::lockForPayment: the therapy's or group's row, then the
            // session's), in that order, and re-checked against the locked rows.
            ? DB::transaction(function () use ($createSessionDTO) {
                TherapyPrice::lockForPayment($createSessionDTO->session);

                EnsureSessionPaymentTypeCanChangeAction::new()->execute($createSessionDTO);

                EnsureSessionTypeCanChangeAction::new()->execute($createSessionDTO);

                return UpdateSessionAction::new()->execute($createSessionDTO);
            })
            : UpdateSessionAction::new()->execute($createSessionDTO);

        Notification::send(
            $session->otherParticipants($createSessionDTO->user),
            new SessionUpdatedNotification($session)
        );

        return $session;
    }

    // SCRUM-605: whether an update changes the session's payment type or its online/in-person type (UpdateSessionAction
    // writes only fields that differ).
    private function changesPrice(CreateSessionDTO $createSessionDTO): bool
    {
        $session = $createSessionDTO->session;

        return (! is_null($createSessionDTO->paymentType) && $createSessionDTO->paymentType !== $session->payment_type)
            || (! is_null($createSessionDTO->type) && $createSessionDTO->type !== $session->type);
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

        // SCRUM-539: any participant (a group's members too -- in a group run by a counsellor they are the only other side
        // to confirm the counsellor's end), and the therapy may proceed, as for starting it (security M1: ending is
        // billed; a minor paused for a missing guardian, or anyone while the counsellor is suspended, can't end or confirm
        // one). Its counterparty rule is getInSession's: in a 1:1 paused for its client, the counsellor can't either.
        EnsureCanUpdateSessionStatusAction::new()->execute($createSessionDTO);

        EnsureTherapyCanProceedAction::new()->execute($createSessionDTO->user, $createSessionDTO->session->for);

        EnsureSessionIsPastItsEndAction::new()->execute($createSessionDTO);

        $session = $this->underSessionLock($createSessionDTO, function () use ($createSessionDTO) {
            $this->ensureCanBeEnded($createSessionDTO);

            $this->ensureEndNotInReview($createSessionDTO);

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

    // SCRUM-557 (review): starting a session that is already under way (someone confirmed it a moment ago, by pressing
    // Confirm or by joining its call) changes nothing and tells no one -- the session as it is.
    public function getInSession(CreateSessionDTO $createSessionDTO)
    {
        return $this->start($createSessionDTO) ?? $createSessionDTO->session;
    }

    // SCRUM-557 (the user's decision): joining a session's video confirms its start. Video is open while the start
    // waits to be confirmed (IN_SESSION_CONFIRMATION), so without this a whole call could take place and the session
    // never be ended, billed or starred. JoinVideoSessionAction calls this for someone who may confirm the start
    // (EnsureConfirmedByAnotherPersonAction::mayConfirm) -- getInSession's own path and every one of its checks, under
    // the same session lock. Only while the start still waits for it: a join that read the session before someone else
    // confirmed it does nothing (null), as does one for a session that isn't waiting. A refusal is the join's refusal.
    public function confirmStartByJoiningVideo(CreateSessionDTO $createSessionDTO): ?Session
    {
        return $this->start($createSessionDTO, byJoiningVideo: true);
    }

    // The session started (or its start asked for), or null when nothing changed: it is already under way, or -- joining
    // its call -- its start isn't waiting to be confirmed.
    private function start(CreateSessionDTO $createSessionDTO, bool $byJoiningVideo = false): ?Session
    {
        EnsureSessionExistsAction::new()->execute($createSessionDTO);

        EnsureCanUpdateSessionStatusAction::new()->execute($createSessionDTO);

        EnsureTherapyCanProceedAction::new()->execute($createSessionDTO->user, $createSessionDTO->session->for);

        $session = $this->underSessionLock($createSessionDTO, function () use ($createSessionDTO, $byJoiningVideo) {
            $status = $createSessionDTO->session->status;
            if ($status === SessionStatusEnum::in_session->value
                || ($byJoiningVideo && $status !== SessionStatusEnum::in_session_confirmation->value)) {
                return null;
            }

            $this->ensureNotHeldUnlessAdmin($createSessionDTO);

            $this->ensureEndNotInReview($createSessionDTO);

            $this->ensureNotSteppedBackUnlessAdmin($createSessionDTO);

            EnsureConfirmedByAnotherPersonAction::new()->execute($createSessionDTO, SessionStatusEnum::in_session->value);

            // SCRUM-443: an in-person session doesn't start while someone under 18 is taking part (one booked before the rule).
            if ($createSessionDTO->session->type === SessionTypeEnum::in_person->value && InPerson::hasMinorClient($createSessionDTO->session->for)) {
                throw new SessionException(InPerson::refusalFor($createSessionDTO->user, $createSessionDTO->session->for), 422);
            }

            return ChangeSessionStatusAction::new()->execute($createSessionDTO, SessionStatusEnum::in_session->value);
        });

        if (! $session) {
            return null;
        }

        if ($byJoiningVideo) {
            Log::info('Session start confirmed by joining its video call.', [
                'session_id' => $session->id,
                'user_id' => $createSessionDTO->user->id,
            ]);

            // To everyone, the joiner's own page too: their request is the video join, not a session change their page
            // made, so it hears of the start from the broadcast.
            broadcast(new SessionUpdatedEvent($session));
        } else {
            broadcast(new SessionUpdatedEvent($session))->toOthers();
        }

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

        // SCRUM-556: deliberately no EnsureTherapyCanProceedAction here (unlike endSession). Abandoning bills nothing,
        // and it is how an administrator closes a 1:1 session left running, or waiting for its end to be confirmed, when
        // its counsellor is suspended -- nobody can end one then (that check blocks everyone, administrators included).

        // SCRUM-471: under the session lock, as the other status changes, so the held check reads the status as it is.
        $session = $this->underSessionLock($createSessionDTO, function () use ($createSessionDTO) {
            $this->ensureNotHeldUnlessAdmin($createSessionDTO);

            $this->ensureEndNotInReview($createSessionDTO);

            $this->ensureCanBeAbandoned($createSessionDTO);

            $session = ChangeSessionStatusAction::new()->execute($createSessionDTO, SessionStatusEnum::abandoned->value);

            // SCRUM-559 (L2): an administrator closing someone else's session leaves an audit row, with the close.
            RecordAdminSessionCloseAction::new()->execute($createSessionDTO->user, $session);

            return $session;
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

        EnsureCanFailSessionAction::new()->execute($createSessionDTO);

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

        // SCRUM-558 (M5 security re-check): a session whose end an administrator is deciding can't be deleted -- the
        // person a concern is about could otherwise close it (Session's deleting hook would supersede the review). The
        // hook stays as the backstop for any other delete.
        $session = $this->underSessionLock($createSessionDTO, function () use ($createSessionDTO) {
            $this->ensureEndNotInReview($createSessionDTO);

            return DeleteSessionAction::new()->execute($createSessionDTO);
        });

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
    // administrator only. Failing one is refused for everyone (CANNOT_FAIL). Run under the session lock. SCRUM-587: "an
    // administrator" in these three guards is one the session's therapy or group doesn't involve (AdminAuthority::over);
    // an administrator who is its client, a member or a guardian gets the participants' refusal.
    private function ensureNotHeldUnlessAdmin(CreateSessionDTO $createSessionDTO): void
    {
        if ($createSessionDTO->session->status === SessionStatusEnum::held->value && ! AdminAuthority::over($createSessionDTO->user, $createSessionDTO->session)) {
            throw new SessionException(self::HELD_IS_FINAL, 422);
        }
    }

    // SCRUM-556: a session that really happened can't be undone by its participants. Abandoning it ("ended early")
    // closes it without billing or its star, so it is refused once it waits for its end to be confirmed
    // (HELD_CONFIRMATION), or once it is past its end time while running (IN_SESSION) -- ending it is what's left then.
    // Only an administrator can still abandon one, e.g. a 1:1 session whose counsellor was suspended mid-way, which
    // nobody can end. Not yet started (PENDING, IN_SESSION_CONFIRMATION) stays open to everyone: nothing happened yet. A
    // finished one (FAILED, ABANDONED) can't be abandoned (again) either -- HELD already can't (ensureNotHeldUnlessAdmin).
    // Run under the session lock, against the status as it is now.
    private function ensureCanBeAbandoned(CreateSessionDTO $createSessionDTO): void
    {
        if (AdminAuthority::over($createSessionDTO->user, $createSessionDTO->session)) {
            return;
        }

        $session = $createSessionDTO->session;

        // Code review: a finished one stays as it ended -- FAILED to ABANDONED changes how an organisation is charged
        // for it (ChargeOrganizationForModelAction) and loses its no-show label.
        if (in_array($session->status, EnsureCanRecordSessionAttendanceAction::FINAL_STATUSES, true)) {
            throw new SessionException(__('sessions.errors.abandon_finished'), 422);
        }

        if ($session->status === SessionStatusEnum::held_confirmation->value) {
            throw new SessionException(__('sessions.errors.abandon_waiting_to_end'), 422);
        }

        if ($session->status === SessionStatusEnum::in_session->value && now()->greaterThan($session->end_time)) {
            throw new SessionException(__('sessions.errors.abandon_after_end'), 422);
        }

        // SCRUM-559 (L1, the user's decision 2027-01-01): nor, while running, once half its booked time has passed -- a
        // session abandoned at minute 59 of 60 was never billed. From then on it can only be ended, and is billed as
        // usual. Only a running one (IN_SESSION): one not yet started (PENDING, or its start only asked for --
        // IN_SESSION_CONFIRMATION; joining its call confirms the start, SCRUM-557) stays open to abandon, as SCRUM-556
        // decided: nothing has happened to bill.
        if ($session->status === SessionStatusEnum::in_session->value && self::isPastHalfway($session)) {
            throw new SessionException(__('sessions.errors.abandon_after_halfway'), 422);
        }
    }

    // SCRUM-559: now >= start + (end - start) / 2. False without both times.
    public static function isPastHalfway(Session $session): bool
    {
        if (! $session->start_time || ! $session->end_time) {
            return false;
        }

        $start = $session->start_time->getTimestamp();
        $halfway = $start + intdiv($session->end_time->getTimestamp() - $start, 2);

        return now()->getTimestamp() >= $halfway;
    }

    // SCRUM-556: starting is never a way back. From HELD_CONFIRMATION, /in_session used to move a session back to
    // IN_SESSION_CONFIRMATION -- which can't be ended (ensureCanBeEnded), only failed: a session that was held, undone. A
    // failed or abandoned one is over. Only an administrator can still do it. (There is no "decline the end" action:
    // whoever is asked to confirm an end either confirms it, or leaves it -- a session is never put back to running.)
    // Run under the session lock, against the status as it is now.
    private function ensureNotSteppedBackUnlessAdmin(CreateSessionDTO $createSessionDTO): void
    {
        if (AdminAuthority::over($createSessionDTO->user, $createSessionDTO->session)) {
            return;
        }

        $status = $createSessionDTO->session->status;

        if ($status === SessionStatusEnum::held_confirmation->value) {
            throw new SessionException(__('sessions.errors.start_waiting_to_end'), 422);
        }

        if (in_array($status, [SessionStatusEnum::failed->value, SessionStatusEnum::abandoned->value], true)) {
            throw new SessionException(__('sessions.errors.start_finished'), 422);
        }
    }

    // SCRUM-558 (M5 review): while an administrator decides a session's end (an open review), the end is frozen -- nobody
    // confirms it, abandons it or moves it back, an uninvolved administrator included: they decide it from the queue
    // (DecideSessionEndAction), where the decision and its reason are recorded. Run under the session lock.
    private function ensureEndNotInReview(CreateSessionDTO $createSessionDTO): void
    {
        $session = $createSessionDTO->session;

        if ($session->status !== SessionStatusEnum::held_confirmation->value || ! $session->endReviews()->open()->exists()) {
            return;
        }

        throw new SessionException(AdminAuthority::over($createSessionDTO->user, $session)
            ? __('sessions.errors.end_in_review_admin')
            : __('sessions.errors.end_in_review'), 422);
    }

    // SCRUM-539: ending is for a session under way (IN_SESSION), or confirming the other side's end (HELD_CONFIRMATION),
    // for everyone, administrators included. A session nobody started (PENDING, or only half started) is closed as missed
    // (FailUnheldSessionsAction, or failSession) -- ending it would make it held, which bills it and awards its star. A
    // finished one says so. Run under the session lock, against the status as it is now.
    private function ensureCanBeEnded(CreateSessionDTO $createSessionDTO): void
    {
        $status = $createSessionDTO->session->status;

        if (in_array($status, [SessionStatusEnum::in_session->value, SessionStatusEnum::held_confirmation->value], true)) {
            return;
        }

        throw new SessionException(match ($status) {
            SessionStatusEnum::held->value => self::HELD_IS_FINAL,
            SessionStatusEnum::failed->value, SessionStatusEnum::abandoned->value => __('sessions.errors.already_finished'),
            default => __('sessions.errors.cannot_end'),
        }, 422);
    }

    // SCRUM-558: $change($locked) with the session's row locked (the lock every status change takes), on the session as
    // it is now -- null when it is gone. For work that isn't a person's request (AutoConfirmSessionEndsAction,
    // SendSessionEndToReviewAction), which re-checks what it read before.
    // $orAsRead: a session deleted meanwhile is handed to $change as it was read (a person's request, underSessionLock)
    // rather than giving null.
    public function withSessionLock(Session $session, Closure $change, bool $orAsRead = false): mixed
    {
        // Read before the transaction, so the lock below is its first read (SCRUM-539).
        $for = $session->for;

        return DB::transaction(function () use ($session, $change, $for, $orAsRead) {
            // SCRUM-616 (security M2): a one-to-one therapy's row first, then the session's -- the order a price change and a
            // payment take them (TherapyPrice::lockForPayment, updateSession). Held under it, the session's retainer line
            // (RecordOrganizationInvoiceLineForSessionAction) can't overlap the client turning their organisation's cover
            // down (DeclineTherapyOrganizationCoverAction locks the same therapy row). A group's row isn't taken: a retainer
            // bills no group session.
            if ($session->for_type === Therapy::class) {
                Therapy::query()->whereKey($session->for_id)->lockForUpdate()->first(['id']);
            }

            $locked = Session::query()->whereKey($session->id)->lockForUpdate()->first() ?? ($orAsRead ? $session : null);
            if (! $locked) {
                return null;
            }

            if ($for) {
                $locked->setRelation('for', $for);
            }

            return $change($locked);
        });
    }

    // SCRUM-558: the platform confirms the end waiting on $session because nobody did in time -- the same change as a
    // person confirming it (ChangeSessionStatusAction: held, ended_at, billed and starred only the first time it is held,
    // simulated payments as ever), with end_auto_confirmed_at. Under the session lock, and only while it still waits for
    // its end ($stillDue($locked) re-checks the caller's own conditions under the lock): a confirmation by a person at
    // the same moment lands first and this does nothing. Its recordings stop, and the page hears of it. Null when nothing
    // was confirmed. Who is told is the caller's (AutoConfirmSessionEndsAction).
    public function confirmEndOnBehalfOfPlatform(Session $session, ?Closure $stillDue = null): ?Session
    {
        $confirmed = $this->withSessionLock($session, function (Session $locked) use ($stillDue) {
            if ($locked->status !== SessionStatusEnum::held_confirmation->value
                || $locked->endReviews()->open()->exists()
                || ($stillDue && ! $stillDue($locked))) {
                return null;
            }

            $session = ChangeSessionStatusAction::new()->execute(CreateSessionDTO::new()->fromArray(['session' => $locked]), SessionStatusEnum::held->value);
            $session->update(['end_auto_confirmed_at' => now()]);

            return $session;
        });

        if (! $confirmed) {
            return null;
        }

        // As endSession: a recording can't outlive its session (stopped from the queue, kept).
        EndSessionRecordingsAction::queue($confirmed->id);
        broadcast(new SessionUpdatedEvent($confirmed));

        return $confirmed;
    }

    private function underSessionLock(CreateSessionDTO $createSessionDTO, callable $change)
    {
        return $this->withSessionLock($createSessionDTO->session, function (Session $locked) use ($createSessionDTO, $change) {
            $createSessionDTO->session = $locked;

            return $change();
        }, orAsRead: true);
    }
}
