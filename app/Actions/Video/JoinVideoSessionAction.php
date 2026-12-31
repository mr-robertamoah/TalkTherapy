<?php

namespace App\Actions\Video;

use App\Actions\Action;
use App\Actions\Guardianship\EnsureMinorHasActiveGuardianAction;
use App\Actions\Message\EnsureUserCanAccessTherapyContentAction;
use App\Actions\Recording\GetSessionRecordingStateAction;
use App\Actions\Session\EnsureConfirmedByAnotherPersonAction;
use App\Actions\Therapy\EnsureTherapyCanProceedAction;
use App\Contracts\VideoProviderInterface;
use App\DTOs\CreateSessionDTO;
use App\Enums\ConstantsEnum;
use App\Enums\SessionStatusEnum;
use App\Events\VideoSessionStatusChangedEvent;
use App\Exceptions\AppException;
use App\Exceptions\VideoException;
use App\Exceptions\VideoRejoinRefusedException;
use App\Models\GroupTherapy;
use App\Models\Session;
use App\Models\User;
use App\Models\VideoSession;
use App\Models\VideoSessionParticipant;
use App\Models\VideoSessionSpeakingGrant;
use App\Services\SessionService;
use App\Support\SpeakingGrantCarry;
use App\Support\VideoJoinLock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

// TT-3.1a/SCRUM-274: the one entry point for joining a Session's video call -- finds or creates
// the current "epoch" (VideoSession row), creates the provider room on first join, then mints
// this specific user's own join credentials.
class JoinVideoSessionAction extends Action
{
    // Returns the provider-specific, JSON-serializable join credentials -- passed straight
    // through to the frontend's active provider SDK, never inspected or reshaped here -- plus one
    // `participant` key of our own (TT-3.2f-j/SCRUM-327) describing what this joiner may do. Neither
    // provider's credentials use that key, and both client SDK wrappers read only their own.
    //
    // TT-3.3b/SCRUM-459: $rejoinVideoSessionId is set only for a browser's AUTOMATIC rejoin after its
    // connection dropped -- the VideoSession it was in (the `videoSessionId` of its earlier join
    // response). See ensureRejoinAllowed(). A person's own join passes null and is unaffected.
    public function execute(Session $session, User $user, ?int $rejoinVideoSessionId = null): array
    {
        // SCRUM-359, SCRUM-288: first, so a paused minor is told their therapy is paused (and how it
        // starts again) rather than that video needs a guardian's consent. Nothing in it depends on
        // the session being one they may join: it is about the caller and the therapy.
        // SCRUM-33: a help chat's audio call is joined here too.
        EnsureTherapyCanProceedAction::new()->execute($user, $session->for, allowHelpChat: true);

        EnsureVideoIsAvailableForSessionAction::new()->execute($session, $user);

        // TT-3.1b/SCRUM-275: the SAME shared strict-payment-gate check message creation already
        // reuses (EnsureCanSendMessageToForAction) -- deliberately not a second, independent
        // payment check, so PER_THERAPY/PER_SESSION, retainer-org bypass, and billing-suspension
        // all stay in exactly one place. A no-op for anyone but the therapy's own paying client
        // (counsellor, or a co-client with an existing grant, always pass through unaffected) --
        // see that action's own comment for why only `addedby` is ever gated here (TT-3.1 is 1:1
        // Therapy only, already enforced above by EnsureVideoIsAvailableForSessionAction).
        if (! EnsureUserCanAccessTherapyContentAction::new()->execute($session->for, $user, $session)) {
            throw new VideoException('Payment is required to access video for this session.', 402);
        }

        // SCRUM-557 (the user's decision): a person's own join confirms a start waiting on them -- never an automatic
        // rejoin, which nobody chose. After the authorization, consent and payment checks above, so none of those
        // refusals confirms anything. The join can still fail after it (the guardian and consent re-checks under the
        // join lock, a refused rejoin, a busy lock's 409, the provider's 502), leaving the session started with no call:
        // the same as pressing Confirm and then not joining. Accepted -- joining again works, and a mistaken start is
        // what the dispute and refund routes are for.
        if ($rejoinVideoSessionId === null) {
            $session = $this->confirmStartIfAsked($session, $user);
        }

        // Resolved from the container (config('video.provider')-driven binding, see
        // VideoServiceProvider), not a `new` provider class -- keeps this action ignorant of
        // which concrete provider is active, matching this codebase's own Action convention of
        // never taking constructor dependencies.
        $provider = app(VideoProviderInterface::class);

        // SCRUM-378: held from opening the join row through minting the token, so the removal retry
        // (RetryVideoParticipantRemovalJob) can't eject this person between its "rejoined?" check and
        // its provider call.
        try {
            return VideoJoinLock::run($session->id, $user->id, fn () => $this->join($session, $user, $provider, $rejoinVideoSessionId));
        } catch (LockTimeoutException) {
            throw new VideoException('Still joining you to the video call. Please try again in a moment.', 409);
        }
    }

    private function join(Session $session, User $user, VideoProviderInterface $provider, ?int $rejoinVideoSessionId): array
    {
        // SCRUM-288: re-read under the join lock. HandleGuardianLossAction removes a minor from the
        // call under the same lock, so a join can't slip in between a guardian's removal and that.
        EnsureMinorHasActiveGuardianAction::new()->execute($user, $session->for, fresh: true);

        // SCRUM-313: and a minor's group consent, which a guardian withdrawing removes them under the same lock.
        if ($session->for instanceof GroupTherapy) {
            EnsureVideoIsAvailableForSessionAction::new()->ensureGroupTherapyVideoIsAllowed($session, $user);
        }

        [$videoSession, $participantRow, $openRowIds] = $this->currentOrNewVideoSessionAndJoin($session, $user, $provider, $rejoinVideoSessionId);

        // SCRUM-331/380: no one is ever a provider-side owner -- a Daily owner's browser can change
        // ANY participant's permissions client-side (bypassing the server-enforced minor/anonymity
        // speaking rules, SCRUM-324), and Daily's token permissions don't bind an owner (live
        // streaming, transcription). SCRUM-331 ended it for groups; the user decided the same for
        // the 1:1 counsellor (SCRUM-380). Every moderation action (remove, end, grant/revoke) goes
        // through our server with the API key, and the call UI uses no owner powers.
        $receiveOnly = $this->isReceiveOnly($session, $user);
        // SCRUM-332/379: the camera rule lives on the therapy (GroupTherapy::allowsCameraFor()).
        $withholdsCamera = ! $session->for->allowsCameraFor($user);

        // SCRUM-335: guarded like createRoom() below -- an HTTP client error's code is the upstream
        // status and its message the provider's response body, neither of which may reach the user.
        // The participant row opened above is closed again: this person never joined, so they must
        // not count toward the call's capacity or look "in the call" to moderation.
        try {
            $credentials = $provider->createParticipantCredentials(
                $videoSession,
                $user,
                $session->for->displayNameOf($user),
                // SCRUM-497 (the user's decision D5): receive-only even when an automatic rejoin carries the floor -- a
                // send-capable token could be copied and reused against the provider after a revoke. The floor comes
                // back through ResumeCarriedSpeakingGrantAction once their browser has connected.
                receiveOnly: $receiveOnly,
                canSendVideo: ! $withholdsCamera,
            );
        } catch (Throwable $exception) {
            $participantRow->update(['left_at' => now()]);

            if ($exception instanceof AppException) {
                throw $exception;
            }

            Log::warning('Video provider failed to create participant credentials for a session.', [
                'session_id' => $session->id,
                'exception' => $exception->getMessage(),
            ]);

            throw new VideoException('Unable to start the video call right now. Please try again shortly.', 502);
        }

        $carry = $rejoinVideoSessionId !== null
            ? $this->replaceDroppedJoin($session, $videoSession, $user, $participantRow, $openRowIds)
            : new SpeakingGrantCarry;

        return [
            ...$credentials,
            'participant' => $this->participantStateFor($session, $user, $videoSession, $receiveOnly, $withholdsCamera, $carry->carried),
            // TT-3.3b/SCRUM-459: the call epoch just joined -- an automatic rejoin names it.
            'videoSessionId' => $videoSession->id,
            // SCRUM-491 (TT-3.4d): the recording status, whether the joiner may ask, and a request awaiting their answer.
            'recording' => GetSessionRecordingStateAction::new()->execute($session, $user, $videoSession),
        ];
    }

    // SCRUM-557: video is open while a session's start waits to be confirmed (IN_SESSION_CONFIRMATION), so whoever asked
    // can open the call and wait. When someone who may confirm that start joins (the other side of whoever asked --
    // EnsureConfirmedByAnotherPersonAction::mayConfirm, the rule the Confirm button follows), joining confirms it first,
    // through the same path as the button (SessionService::getInSession's checks, under the session lock): otherwise a
    // whole call could take place on a session that can then never be ended, billed or starred. A refusal there is the
    // join's refusal. Someone else (whoever asked, a second member) just joins. Two people joining at once confirm it
    // once: the second finds it started and just joins. An administrator never confirms by joining on anyone's behalf --
    // only a participant can join a call at all (EnsureVideoIsAvailableForSessionAction). A help chat's audio call never
    // gets here: its session is created IN_SESSION (CreateHelpChatAction), never waiting for a start.
    private function confirmStartIfAsked(Session $session, User $user): Session
    {
        if ($session->status !== SessionStatusEnum::in_session_confirmation->value || ! EnsureConfirmedByAnotherPersonAction::mayConfirm($session, $user)) {
            return $session;
        }

        $confirmed = SessionService::new()->confirmStartByJoiningVideo(CreateSessionDTO::new()->fromArray([
            'user' => $user,
            'for' => $session->for,
            'session' => $session,
        ]));

        if ($confirmed) {
            return $confirmed;
        }

        // Nothing confirmed: someone else changed the session since it was read (started it, or closed it). Joined as
        // it is now -- a plain re-fetch (keeping its therapy), and only while it is still in progress.
        $current = $session->fresh();
        if (! $current || ! in_array($current->status, [SessionStatusEnum::in_session->value, SessionStatusEnum::in_session_confirmation->value], true)) {
            throw new VideoException(EnsureVideoIsAvailableForSessionAction::NOT_IN_PROGRESS, 422);
        }

        return $current->setRelation('for', $session->for);
    }

    // TT-3.2f-j/SCRUM-327: display-only -- the provider token minted above is what actually
    // enforces the send capabilities, and every moderation endpoint re-authorizes on its own. Lets
    // the call UI start in the right state (receive-only member, audio-only anonymous creator) and
    // lets a counsellor who joins mid-call see the hands and speakers that already exist, since the
    // broadcasts that built them were sent before they subscribed.
    //
    // SCRUM-497: a floor an automatic rejoin carried isn't usable yet (the token is receive-only): `speakingGrantCarried`
    // tells the browser to ask for it back once connected (ResumeCarriedSpeakingGrantAction), and no hand is offered.
    private function participantStateFor(Session $session, User $user, VideoSession $videoSession, bool $receiveOnly, bool $withholdsCamera, ?VideoSessionSpeakingGrant $carriedGrant): array
    {
        $isGroup = $session->for instanceof GroupTherapy;
        $canModerate = $isGroup && $session->for->isCounsellorUser($user);
        // SCRUM-329: why a receive-only participant can't ask to speak (an under-18 without consent to speak, or
        // anonymous) -- for the call panel's copy; only about the joiner themselves.
        $speakingNote = $receiveOnly ? $this->speakingNote($session, $user) : null;

        return [
            'receiveOnly' => $receiveOnly,
            'canSendAudio' => ! $receiveOnly,
            'canSendVideo' => ! $receiveOnly && ! $withholdsCamera,
            'isAnonymous' => $withholdsCamera,
            // Mirrors RaiseHandAction's own refusal (SCRUM-324/329) -- a hand that couldn't be granted
            // is never offered; speakingNote says why. Nor while they hold the floor.
            'canRaiseHand' => $receiveOnly && ! $speakingNote && ! $carriedGrant,
            'speakingNote' => $speakingNote,
            'canModerate' => $canModerate,
            'speakingGrantIdleTimeout' => (int) config('video.speaking_grant_idle_timeout'),
            'speakingGrantCarried' => $carriedGrant !== null,
            // SCRUM-497: seconds left before the idle sweep takes a carried floor away -- measured from its carried
            // last activity, so the client's countdown resumes rather than restarts. Null when nothing was carried.
            'speakingGrantIdleRemaining' => $carriedGrant?->secondsUntilIdle(),
            // SCRUM-357: participant keys, never user ids -- the same identity the provider and the
            // broadcasts use. `key` is the joiner's own, so their browser can recognise itself.
            'key' => $videoSession->participantKeyFor($user->id),
            'raisedHandKeys' => $canModerate ? $this->liveKeysWith($videoSession, 'handRaises', 'lowered_at') : [],
            'speakerKeys' => $canModerate ? $this->liveKeysWith($videoSession, 'speakingGrants', 'revoked_at') : [],
        ];
    }

    // Users whose LIVE join row in this call holds an open hand-raise/speaking grant -- the latest
    // open row per user, the same row VideoSession::activeParticipantFor() treats as current, so a
    // stale row left open by a reconnect (SCRUM-330) never lists someone who can't actually speak.
    private function liveKeysWith(VideoSession $videoSession, string $relation, string $closedColumn): array
    {
        return $videoSession->participants()
            ->where('participant_type', User::class)
            ->whereNull('left_at')
            ->withExists([$relation.' as has_open' => fn ($query) => $query->whereNull($closedColumn)])
            ->orderByDesc('joined_at')
            ->orderByDesc('id')
            ->get()
            ->unique('participant_id')
            ->filter(fn ($row) => $row->has_open)
            ->map(fn ($row) => $videoSession->participantKeyFor((int) $row->participant_id))
            ->values()
            ->all();
    }

    // TT-3.2f-d/SCRUM-321: an ordinary GroupTherapy member (not a counsellor, not the creator) is
    // admitted to video but only ever receive-only -- EnsureVideoIsAvailableForSessionAction's own
    // allow-list no longer excludes them entirely, so this is where the distinction actually gets
    // decided, computed independently of that action rather than returned from it. Always false
    // for 1:1 Therapy (no receive-only concept there) and false for a GroupTherapy's own
    // counsellor/creator (full access, unchanged from TT-3.2's own v1 shape).
    // EnsureMemberMayBeGrantedSpeakingAction::reason(), asked once per join (a creator's join asks it twice otherwise).
    private array $speakingNotes = [];

    private function speakingNote(Session $session, User $user): ?string
    {
        $key = $session->id.':'.$user->id;

        if (! array_key_exists($key, $this->speakingNotes)) {
            $this->speakingNotes[$key] = EnsureMemberMayBeGrantedSpeakingAction::new()->reason($session, $user);
        }

        return $this->speakingNotes[$key];
    }

    private function isReceiveOnly(Session $session, User $user): bool
    {
        if (! $session->for instanceof GroupTherapy) {
            return false;
        }

        // SCRUM-313/329: a minor creator, let in by their guardians' consent, takes part (microphone, and camera unless
        // anonymous) only with consent to speak; with consent to watch only -- or anonymous -- they watch and listen.
        return $session->for->isReceiveOnlyVideoParticipant($user)
            || ($session->for->isUser($user) && $this->speakingNote($session, $user) !== null);
    }

    // A VideoSession that hasn't ended yet is the current epoch to join -- there is at most one
    // such row per Session at a time.
    //
    // Reviewer finding (2026-09-11): the original find-then-create here had no locking, so two
    // participants joining at nearly the same instant (the normal case for a 1:1 call -- both
    // sides typically click "join" around session start) could both read "no open epoch" before
    // either insert committed, each creating its own VideoSession/provider room -- the two
    // participants would then hold credentials for two different rooms and never see each other,
    // with no error surfaced anywhere. Fixed the same way JoinGroupTherapyAction's own identical
    // concurrent-find-or-create race is fixed: lock before deciding whether to create. There's no
    // VideoSession row guaranteed to exist yet to lock directly, so this locks the one row that
    // always does (the parent Session) to serialize concurrent joins to it.
    //
    // The lock is held through the provider's own createRoom() HTTP/API call, not just the DB
    // write -- deliberately: the whole point is serializing "did anyone else already start
    // creating a room for this epoch", and a two-phase "claim a placeholder row, release the
    // lock, then call the provider" would just move the race to "what if a second caller sees an
    // unready placeholder". A human clicking "join video" is not a high-throughput path, so
    // holding the lock for one external API call's duration is an acceptable, deliberate trade-off
    // here -- do not use this as a pattern for anything actually high-concurrency.
    //
    // TT-3.2f-d/SCRUM-321: this method now ALSO performs the Chime-specific participant-cap check
    // and creates this user's own VideoSessionParticipant row, both inside the SAME lock -- Chime
    // has no native provider-level room-size cap (unlike Daily's own max_participants), so it's
    // enforced here in application code instead. Moving the participant-row creation into this
    // same transaction (it used to happen after this method returned) is what actually closes the
    // race: two near-simultaneous joins against an already-full room could otherwise both read
    // "N active, room for one more" before either's insert committed.
    // Returns the video session, the participant row opened for this join, and -- for an automatic rejoin -- the ids of
    // the person's rows that were still open when it arrived (SCRUM-497: the join it replaces; closed once it succeeds).
    private function currentOrNewVideoSessionAndJoin(Session $session, User $user, VideoProviderInterface $provider, ?int $rejoinVideoSessionId): array
    {
        // wasNewlyCreated tracked outside the transaction closure deliberately -- this app's
        // queue connections all have after_commit=false (config/queue.php), so a ShouldBroadcast
        // event dispatched FROM INSIDE the transaction below could be picked up by a queue worker
        // before the transaction actually commits. Dispatching only after DB::transaction()
        // returns guarantees the row is visible to whatever reads it back when the job runs.
        $wasNewlyCreated = false;

        $participantRow = null;
        $openRowIds = [];

        $videoSession = DB::transaction(function () use ($session, $user, $provider, $rejoinVideoSessionId, &$wasNewlyCreated, &$participantRow, &$openRowIds) {
            VideoJoinLock::lockSessionRows($session);

            // SCRUM-334: re-read the therapy under the lock. Making a group anonymous takes the same
            // lock (GroupTherapyService::updateGroupTherapy), so the masking decided after this
            // matches what that change saw: it refuses while this join's row exists, or this join
            // sees the group as anonymous.
            // A plain re-fetch: refresh() would also reload every relation already loaded on it (a
            // group's whole member list) while holding the lock.
            $session->setRelation('for', $session->for->fresh());

            $videoSession = VideoSession::query()
                ->where('session_id', $session->id)
                ->whereNull('ended_at')
                ->first();

            // TT-3.3b/SCRUM-459: decided under the same lock as the row it would open, and before
            // anything is created -- a rejoin never starts a new call.
            if ($rejoinVideoSessionId !== null) {
                $this->ensureRejoinAllowed($videoSession, $user, $rejoinVideoSessionId);
            }

            if (! $videoSession) {
                // Created (and persisted) BEFORE calling the provider -- both DailyVideoProvider
                // and ChimeVideoProvider derive their own room/meeting id from $videoSession->id,
                // so it must already exist.
                $videoSession = VideoSession::query()->create([
                    'session_id' => $session->id,
                    'provider' => config('video.provider'),
                    'started_at' => now(),
                ]);

                // TT-3.1c/SCRUM-276 QA finding: this call was unguarded, so a provider HTTP
                // failure (e.g. a real 4xx from Daily's own API) propagated as a raw
                // Illuminate\Http\Client\RequestException all the way to the frontend -- its
                // getCode() equals the upstream HTTP status (not 500), so
                // ResolvesExceptionResponse::messageFor()'s 500-only masking never applied,
                // leaking the provider's own raw response body (e.g. Daily's literal
                // {"error":"authorization-header-error",...}) straight to the end user. Caught
                // and rethrown as our own controlled, generic VideoException instead.
                try {
                    $room = $provider->createRoom($videoSession);
                } catch (Throwable $exception) {
                    Log::warning('Video provider failed to create a room for a session.', [
                        'session_id' => $session->id,
                        'exception' => $exception->getMessage(),
                    ]);

                    throw new VideoException('Unable to start the video call right now. Please try again shortly.', 502);
                }

                $videoSession->update([
                    'provider_room_id' => $room['room_id'],
                    'provider_meta' => $room['meta'],
                ]);

                $wasNewlyCreated = true;
            }

            $this->ensureChimeGroupTherapyCapacity($session, $videoSession, $user);

            // TT-3.3b/SCRUM-459 (security re-review): a rejoin replaces the join it dropped out of, so
            // that one's row (left open by the drop, SCRUM-330) is closed rather than lingering as "in the
            // call" -- SCRUM-497 (review M1): once the new token is minted (replaceDroppedJoin()), so a
            // failed rejoin leaves things as they were and the next one can still carry the floor.
            if ($rejoinVideoSessionId !== null) {
                $openRowIds = $videoSession->participantRowsFor($user->id)->whereNull('left_at')->pluck('id')->all();
            }

            $participantRow = VideoSessionParticipant::query()->create([
                'video_session_id' => $videoSession->id,
                'participant_type' => User::class,
                'participant_id' => $user->id,
                'joined_at' => now(),
            ]);

            return $videoSession;
        });

        if ($wasNewlyCreated) {
            VideoSessionStatusChangedEvent::dispatch($videoSession, 'started');
        }

        return [$videoSession, $participantRow, $openRowIds];
    }

    // TT-3.3b/SCRUM-459, SCRUM-497: an automatic rejoin whose token was minted -- still under the person's join lock.
    // Closes the rows the drop left open, and carries their floor onto the new row when they may still have it (the
    // user's decision: automatic rejoins only). When they may not, closes it (review H1): muted at the provider and told
    // to the call, and a minor the provider can't mute is taken out -- the rejoin is then refused as removed, and they may
    // join again to watch.
    private function replaceDroppedJoin(Session $session, VideoSession $videoSession, User $user, VideoSessionParticipant $participantRow, array $openRowIds): SpeakingGrantCarry
    {
        $carryForward = CarryForwardSpeakingGrantAction::new();

        $carry = DB::transaction(function () use ($carryForward, $session, $videoSession, $user, $participantRow, $openRowIds) {
            // left_at only -- a removed row is already closed and keeps its mark.
            VideoSessionParticipant::query()->whereKey($openRowIds)->whereNull('left_at')->update(['left_at' => now()]);

            return $carryForward->execute($session, $videoSession, $user, $participantRow, $openRowIds, fn () => $this->speakingNote($session, $user));
        });

        if ($carry->closeFloorFor) {
            $carryForward->closeFloor($videoSession, $user, $participantRow, $carry->closeFloorFor);

            if ($participantRow->fresh()->removed_at !== null) {
                throw new VideoRejoinRefusedException(VideoRejoinRefusedException::REMOVED);
            }
        }

        return $carry;
    }

    // TT-3.3b/SCRUM-459: an automatic rejoin may only put someone back into the very call they
    // dropped out of, and only if nothing took them out of it meanwhile -- a browser that was
    // offline missed the "ended"/"removed" broadcasts, and its reconnect must not undo them:
    //  - the call has ended (no open epoch, or a different one than the rejoin names): refused as
    //    ended -- never a new VideoSession on a rejoin;
    //  - the server took them out of it (removed_at, set by EjectVideoParticipantAction) and they
    //    haven't joined it since: refused as removed. "Since" is any row of theirs, not just the
    //    latest -- an eject stamps only the rows still open, so a later row an earlier rejoin opened
    //    and closed again (a failed provider join, then a leave) must not hide the removal
    //    (re-review finding). A join in the same second as the removal doesn't count as later.
    // A person's own "join video" doesn't come through here, so someone taken out may still join
    // again by choice when they're allowed to (e.g. to watch after a consent downgrade) -- and that
    // join's row is what lets a later automatic rejoin through.
    private function ensureRejoinAllowed(?VideoSession $openVideoSession, User $user, int $rejoinVideoSessionId): void
    {
        if (! $openVideoSession || $openVideoSession->id !== $rejoinVideoSessionId) {
            throw new VideoRejoinRefusedException(VideoRejoinRefusedException::ENDED);
        }

        $lastRemovedAt = $openVideoSession->participantRowsFor($user->id)->max('removed_at');

        // A row with no joined_at never counts as a later join (NULL > x is not true in SQL).
        if ($lastRemovedAt !== null && ! $openVideoSession->participantRowsFor($user->id)->where('joined_at', '>', $lastRemovedAt)->exists()) {
            throw new VideoRejoinRefusedException(VideoRejoinRefusedException::REMOVED);
        }
    }

    // TT-3.2f-d/SCRUM-321: Daily gets its own room-size ceiling for free via `max_participants`
    // at createRoom() time (DailyVideoProvider::maxParticipantsFor()) -- Chime has no equivalent
    // provider-level parameter, so the same ConstantsEnum::groupTherapyVideoMaxParticipants ceiling
    // is enforced here in application code instead, against a live count of still-active
    // participants for THIS video session epoch. A no-op for 1:1 Therapy (Daily/Chime alike --
    // the counsellor/client pair is already bounded by EnsureVideoIsAvailableForSessionAction's
    // own allow-list, never reaches a size where this matters) and for Daily (already capped
    // provider-side, checking again here would just duplicate that ceiling).
    //
    // SCRUM-330: counts PEOPLE, not join rows. A disconnect without an explicit leave (refresh, crash,
    // network drop) leaves its row open, and the reconnect opens another (TT-3.1d), so counting rows
    // filled the 25 places with the same few people over a long call. The joiner themselves isn't
    // counted either: someone reconnecting already holds a place and is never turned away from it.
    private function ensureChimeGroupTherapyCapacity(Session $session, VideoSession $videoSession, User $user): void
    {
        if (! $session->for instanceof GroupTherapy || config('video.provider') !== 'chime') {
            return;
        }

        $activeCount = VideoSessionParticipant::query()
            ->where('video_session_id', $videoSession->id)
            ->where('participant_type', User::class)
            ->whereNull('left_at')
            ->where('participant_id', '!=', $user->id)
            ->distinct()
            ->count('participant_id');

        if ($activeCount >= (int) ConstantsEnum::groupTherapyVideoMaxParticipants->value) {
            throw new VideoException('This video call has reached its maximum number of participants.', 422);
        }
    }
}
