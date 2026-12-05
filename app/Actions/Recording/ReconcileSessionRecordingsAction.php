<?php

namespace App\Actions\Recording;

use App\Actions\Action;
use App\Contracts\RecordingProviderInterface;
use App\DTOs\Recording\ProviderRecording;
use App\DTOs\Recording\RecordingStatusDTO;
use App\Enums\RecordingProviderStateEnum;
use App\Enums\SessionRecordingConsentDecisionEnum;
use App\Enums\SessionRecordingDeletionReasonEnum;
use App\Enums\SessionRecordingStatusEnum;
use App\Enums\SessionStatusEnum;
use App\Jobs\CopyInSessionRecordingJob;
use App\Models\SessionRecording;
use App\Models\Therapy;
use App\Models\VideoSession;
use App\Services\Daily\DailyRecordingProvider;
use App\Services\Recording\RecordingProviders;
use App\Support\RecordingComplaintHold;
use App\Support\SchedulerOnce;
use App\Support\SessionRecordingFeature;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

// SCRUM-490 (TT-3.4c): the source of truth for recordings (the SCRUM-29 design: the reconciler first, Daily's webhook
// later only as a trigger to run it sooner). Every five minutes (routes/console.php; RECORDING_RECONCILE_ENABLED is
// its kill switch), for the configured provider and any other a recording still needs something from, skipping
// providers recording doesn't support:
//
// 1. The provider's recordings since video.recording.reconcile_lookback_hours. Only those in OUR rooms are looked at
//    (review): the room must be one of this database's video sessions on that provider and, on Daily, carry this
//    environment's prefix (video.room_prefix). Anything else -- another environment's, a room we never created -- is
//    never stopped, deleted or adopted, only counted (logged once a day). Each one in our rooms is matched to ours: by
//    the provider's id; by our instance id (from the list, or fetched); or, when the provider reports no instance id,
//    by start time -- the one recording of ours in that room whose start was sent just before it started (start_sent_at
//    - 30 s to + 2 min), and only if no other unmatched provider recording in that room also falls in its window. Any
//    doubt is left for a later run. A match to a deleted, failed or not_recorded recording is stopped while running
//    and its copy deleted. No match is unauthorized -- nobody consented to it -- so it is stopped, then deleted,
//    whether or not recording is on (security re-check N1). A running one is only ever stopped by its instance id,
//    never by a bare room-wide stop (N5).
// 2. Provider copies of deleted and failed recordings not deleted yet (the delete path couldn't) are deleted -- and
//    (SCRUM-493) of available ones, whose copy-in couldn't delete the provider's copy after saving ours.
// 3. With recording switched off, recordings still asked for or running are stopped (review: switching off ends them).
// 4. Recordings that haven't moved for video.recording.reconcile_after_minutes in starting, recording, stopping or
//    processing are checked and moved on: failed (or gone) => failed; ready => processing with provider_ready_at (the
//    copy-in's cue, TT-3.4f); still running => starting becomes recording, stopping (or recording with a stop asked
//    for) is stopped again; a stop asked for while starting => stopped and deleted. One whose provider id isn't known
//    is only judged after a listing that was complete with nothing in doubt, and only failed once it has been missing
//    from MISSES_BEFORE_FAILED such listings (N2).
// 4b. SCRUM-493 (TT-3.4f), while recording is on: processing recordings the provider has finished (provider_ready_at)
//    that still haven't been copied in after video.recording.reconcile_after_minutes get their copy-in queued again
//    (CopyInSessionRecordingJob -- the backstop to the one queued at the stop). Step 4 queues one too when it finds a
//    recording ready. No provider call here.
// 5. While the Daily room setting is in use (video.recording.daily_room_enable_for_start), the rooms of recent
//    recordings past their start are secured again (enable_recording cleared and read back).
//
// At most video.recording.reconcile_max_provider_calls provider calls per run, and a 429 ends the run.
//
// SCRUM-491 (TT-3.4d), first and for every provider:
// a. Requests to record whose window closed are not_recorded (ExpireSessionRecordingRequestsAction -- the backstop to
//    the delayed ExpireSessionRecordingRequestJob). No provider call.
// b. Backstops to the queued jobs, each recording's provider calls counted in the run's budget (devops R2) -- first
//    an administrator's recorded "delete the recordings now" (admin_deleted, whatever any complaint says), then:
//    a recording not yet deleted in a session where someone withdrew is stopped and deleted (consent_withdrawn) --
//    a withdrawal a complaint deferred (withdrawal_pending_at) only once nothing holds the recording; one
//    whose therapy was deleted likewise (therapy_deleted) -- unless an open complaint holds it (RecordingComplaintHold,
//    the user's decision): then it is stopped and kept once (kept_after_therapy_deletion_at, expiry brought forward),
//    and deleted here when that expiry has passed and no complaint holds it; and one still asked for, starting or running whose session
//    is no longer in progress (not in_session / in_session_confirmation), was deleted, or whose therapy was deleted is
//    stopped (security review H1/M1).
class ReconcileSessionRecordingsAction extends Action
{
    private const WORKING = [
        SessionRecordingStatusEnum::starting, SessionRecordingStatusEnum::recording,
        SessionRecordingStatusEnum::stopping, SessionRecordingStatusEnum::processing,
    ];

    private const DEAD = [
        SessionRecordingStatusEnum::deleted, SessionRecordingStatusEnum::failed, SessionRecordingStatusEnum::not_recorded,
    ];

    // A provider recording is taken for ours, by time, if it started this close to when we sent the start.
    private const ADOPT_SECONDS_BEFORE = 30;

    private const ADOPT_SECONDS_AFTER = 120;

    // Complete listings a recording without a provider id must be missing from before it is failed.
    public const MISSES_BEFORE_FAILED = 3;

    // SCRUM-493 (review R5): step 4b re-queues a copy-in at most this many times (each after the queued job's own tries
    // and reconcile_after_minutes of no progress), then fails the recording.
    public const COPY_IN_REQUEUES_BEFORE_FAILED = 6;

    // SCRUM-491 (security re-check L4): the backstop steps (withdrawn, therapy deleted, session over) may use at most
    // this share of the run's provider-call budget, so a backlog there can't starve the rest of the run; and a
    // recording they failed to end this many runs in a row is skipped (logged once a day) until its failure count
    // expires a day after the last failure, then tried again.
    public const BACKSTOP_BUDGET_SHARE = 0.5;

    public const BACKSTOP_FAILURES_BEFORE_SKIP = 5;

    private array $counts = [
        'adopted' => 0, 'unknownDiscarded' => 0, 'unstoppable' => 0, 'foreignIgnored' => 0, 'ambiguous' => 0,
        'providerCopiesDeleted' => 0, 'stoppedSwitchedOff' => 0, 'settled' => 0, 'awaitingProvider' => 0, 'failed' => 0,
        'roomsSecured' => 0, 'expired' => 0, 'adminDeleted' => 0, 'withdrawnDeleted' => 0, 'therapyDeleted' => 0, 'stoppedSessionOver' => 0,
        'backstopSkipped' => 0, 'keptForComplaint' => 0, 'copyInQueued' => 0, 'copyInGaveUp' => 0, 'errors' => 0,
    ];

    /** @var list<int> recordings whose provider copy was found still running this run */
    private array $stillRunning = [];

    /** @var array<string, bool> room ownership, per provider and room, for this run */
    private array $ourRooms = [];

    private int $providerCalls = 0;

    private int $backstopCalls = 0;

    public function execute(): array
    {
        $providers = app(RecordingProviders::class);
        $recordingOn = SessionRecordingFeature::isOn();

        $this->expireRequests();

        try {
            $this->endRecordingsThatMustGo();

            foreach ($this->providersInUse() as $name) {
                if (! $providers->supports($name)) {
                    continue;
                }

                $provider = $providers->named($name);
                $complete = $this->reconcileProviderRecordings($provider, $name);
                $this->deleteLeftoverProviderCopies($provider, $name);

                if (! $recordingOn) {
                    $this->stopWhileSwitchedOff($name);
                }

                $this->settleStuckRecordings($provider, $name, $complete);

                if ($recordingOn) {
                    $this->queueCopyIns($name);
                }

                if (config('video.recording.daily_room_enable_for_start')) {
                    $this->secureRooms($provider, $name);
                }
            }
        } catch (ReconcileRunStopped $stopped) {
            Log::warning('The session recording reconciler stopped early; the next run carries on.', ['reason' => $stopped->getMessage()]);
        }

        if (array_sum($this->counts) > 0) {
            Log::info('Session recordings reconciled.', $this->counts);
        }

        return $this->counts;
    }

    // SCRUM-491, a.
    private function expireRequests(): void
    {
        try {
            $this->counts['expired'] += ExpireSessionRecordingRequestsAction::new()->execute();
        } catch (Throwable $exception) {
            $this->counts['errors']++;
            Log::warning('Could not end expired requests to record.', ['error' => class_basename($exception)]);
        }
    }

    // SCRUM-491, b.
    private function endRecordingsThatMustGo(): void
    {
        $notDeleted = fn () => SessionRecording::query()->where('status', '!=', SessionRecordingStatusEnum::deleted->value);
        $trashedTherapy = fn ($sessions) => $sessions->where('for_type', Therapy::class)
            ->whereIn('for_id', Therapy::onlyTrashed()->select('id'));

        // Security review M2: an administrator's "delete the recordings now", recorded with the therapy's deletion --
        // first, and whatever any complaint says.
        $this->endEach('adminDeleted', fn () => $notDeleted()->whereNotNull('admin_delete_requested_at'), SessionRecordingDeletionReasonEnum::admin_deleted);

        // A withdrawal deferred by a complaint (withdrawal_pending_at, M1) waits until nothing holds the recording.
        $this->endEach('withdrawnDeleted', fn () => $notDeleted()
            ->whereNull('admin_delete_requested_at')
            ->whereExists(fn ($consents) => $consents
                ->from('session_recording_consents')
                ->whereColumn('session_recording_consents.session_id', 'session_recordings.session_id')
                ->where('decision', SessionRecordingConsentDecisionEnum::withdraw->value))
            ->where(fn ($query) => $query
                ->whereNull('withdrawal_pending_at')
                ->orWhere(fn ($query) => RecordingComplaintHold::scopeHolding($query, holding: false))), SessionRecordingDeletionReasonEnum::consent_withdrawn);

        // The user's decision: a deleted therapy's recordings are deleted unless a complaint holds them -- then they are
        // kept (marked) once, and deleted at their brought-forward expiry when no complaint holds them any more (or
        // the hold's cap is reached).
        $this->endEach('therapyDeleted', fn () => $notDeleted()
            ->whereNull('admin_delete_requested_at')
            ->whereHas('session', $trashedTherapy)
            ->where(fn ($query) => $query
                ->whereNull('kept_after_therapy_deletion_at')
                ->orWhere(fn ($query) => RecordingComplaintHold::scopeHolding($query->where('expires_at', '<=', now()), holding: false))), SessionRecordingDeletionReasonEnum::therapy_deleted);

        $this->endEach('stoppedSessionOver', fn () => SessionRecording::query()
            ->whereIn('status', SessionRecordingStatusEnum::valuesOf([
                SessionRecordingStatusEnum::requested, SessionRecordingStatusEnum::consenting,
                SessionRecordingStatusEnum::starting, SessionRecordingStatusEnum::recording,
            ]))
            ->whereDoesntHave('session', fn ($sessions) => $sessions
                ->whereNull('sessions.deleted_at')
                ->whereIn('status', [SessionStatusEnum::in_session->value, SessionStatusEnum::in_session_confirmation->value])
                ->whereHasMorph('for', [Therapy::class])));
    }

    // Each recording the query finds is ended (EndSessionRecordingsAction::endOne), one provider-budgeted step at a time,
    // within the backstop's share of the budget (L4). A failure is counted and retried next run -- up to
    // BACKSTOP_FAILURES_BEFORE_SKIP runs in a row, then skipped for a day (logged once a day). The query itself failing
    // is counted too (review).
    private function endEach(string $count, callable $query, ?SessionRecordingDeletionReasonEnum $deleteWith = null): void
    {
        $budget = (int) floor((int) config('video.recording.reconcile_max_provider_calls') * self::BACKSTOP_BUDGET_SHARE);

        try {
            foreach ($query()->lazyById() as $recording) {
                if ($this->backstopCalls >= $budget) {
                    return;
                }

                if ($this->backstopFailures($recording) >= self::BACKSTOP_FAILURES_BEFORE_SKIP) {
                    $this->counts['backstopSkipped']++;

                    if (SchedulerOnce::key("session-recording-backstop-skipped:{$recording->id}:".now()->toDateString(), now()->addDay())) {
                        Log::error('A session recording that must stop or be deleted keeps failing; the reconciler skips it for a day.', [
                            'session_recording_id' => $recording->id, 'step' => $count,
                        ]);
                    }

                    continue;
                }

                $this->backstopCalls++;
                // M3: going although a complaint is still open -- the hold's cap was reached.
                $capReached = in_array($count, ['withdrawnDeleted', 'therapyDeleted'], true)
                    && ($count === 'therapyDeleted' || $recording->withdrawal_pending_at)
                    && RecordingComplaintHold::capReached($recording) && RecordingComplaintHold::isHeld($recording->session_id);

                try {
                    $ended = $this->call(fn () => EndSessionRecordingsAction::new()->endOne($recording, $deleteWith));
                } catch (ReconcileRunStopped $stopped) {
                    throw $stopped;
                } catch (Throwable $exception) {
                    $ended = false;
                    Log::warning('Could not end a session\'s recordings that must stop or go.', ['step' => $count, 'session_recording_id' => $recording->id, 'error' => class_basename($exception)]);
                }

                if ($ended) {
                    // A deleted therapy's recording kept because a complaint holds it (EndSessionRecordingsAction).
                    $this->counts[$deleteWith && $recording->fresh()?->status !== SessionRecordingStatusEnum::deleted ? 'keptForComplaint' : $count]++;
                    Cache::store(config('cache.scheduler_store'))->forget($this->backstopFailureKey($recording));

                    if ($capReached) {
                        Log::notice('A session recording held by an open complaint was deleted: the hold reached its limit.', [
                            'session_recording_id' => $recording->id, 'session_id' => $recording->session_id,
                            'report_ids' => RecordingComplaintHold::openReportIdsFor($recording->session_id),
                        ]);
                    }
                } else {
                    $this->counts['errors']++;
                    $this->countBackstopFailure($recording);
                }
            }
        } catch (ReconcileRunStopped $stopped) {
            throw $stopped;
        } catch (Throwable $exception) {
            $this->counts['errors']++;
            Log::warning('Could not end a session\'s recordings that must stop or go.', ['step' => $count, 'error' => class_basename($exception)]);
        }
    }

    private function backstopFailureKey(SessionRecording $recording): string
    {
        return "session-recording-backstop-failures:{$recording->id}";
    }

    private function backstopFailures(SessionRecording $recording): int
    {
        return (int) Cache::store(config('cache.scheduler_store'))->get($this->backstopFailureKey($recording), 0);
    }

    // In the scheduler's cache store, as countMiss(): transient bookkeeping, a day after the last failure.
    private function countBackstopFailure(SessionRecording $recording): void
    {
        $store = Cache::store(config('cache.scheduler_store'));
        $store->put($this->backstopFailureKey($recording), $this->backstopFailures($recording) + 1, now()->addDay());
    }

    // The configured provider (for recordings we may not hold at all), plus any other a recording still needs
    // something from (a provider switched since).
    private function providersInUse(): array
    {
        $fromRows = SessionRecording::query()
            ->where(fn ($query) => $query
                ->whereIn('status', SessionRecordingStatusEnum::valuesOf(self::WORKING))
                ->orWhere(fn ($query) => $query
                    ->whereIn('status', SessionRecordingStatusEnum::valuesOf([...self::DEAD, SessionRecordingStatusEnum::available]))
                    ->whereNull('provider_deleted_at')
                    ->where(fn ($query) => $query->whereNotNull('provider_recording_id')->orWhereNotNull('provider_instance_id'))))
            ->distinct()
            ->pluck('provider')
            ->all();

        return array_values(array_unique([(string) config('video.provider'), ...$fromRows]));
    }

    // Step 1. Returns whether the listing can be trusted to say a recording is missing: complete, and nothing in our
    // rooms errored or was in doubt (N2) -- otherwise step 4 doesn't judge recordings without a provider id this run.
    private function reconcileProviderRecordings(RecordingProviderInterface $provider, string $name): bool
    {
        try {
            $list = $this->call(fn () => $provider->listProviderRecordings(now()->subHours((int) config('video.recording.reconcile_lookback_hours'))));
        } catch (ReconcileRunStopped $stopped) {
            throw $stopped;
        } catch (Throwable $exception) {
            $this->counts['errors']++;

            if (SchedulerOnce::key("session-recordings-list-failed:{$name}:".now()->format('Y-m-d-H'), now()->addHour())) {
                Log::warning('Could not list the recording provider\'s recordings.', ['provider' => $name, 'error' => class_basename($exception)]);
            }

            return false;
        }

        $items = collect($list->items)->sortBy(fn (ProviderRecording $item) => $item->startedAt?->getTimestamp() ?? 0)->values();
        $trusted = $list->complete;

        foreach ($items as $item) {
            if (! $this->isOurRoom($name, $item->roomName)) {
                $this->counts['foreignIgnored']++;

                continue;
            }

            try {
                $trusted = $this->reconcileProviderRecording($provider, $name, $item, $items) && $trusted;
            } catch (ReconcileRunStopped $stopped) {
                throw $stopped;
            } catch (Throwable $exception) {
                $trusted = false;
                $this->counts['errors']++;
                Log::warning('Could not reconcile a provider recording.', ['provider' => $name, 'providerRecordingId' => $item->id, 'error' => class_basename($exception)]);
            }
        }

        if ($this->counts['foreignIgnored'] > 0 && SchedulerOnce::key("session-recordings-foreign:{$name}:".now()->toDateString(), now()->addDay())) {
            Log::info('The recording provider lists recordings outside this environment\'s rooms; they were left alone.', ['provider' => $name, 'count' => $this->counts['foreignIgnored']]);
        }

        return $trusted;
    }

    // False when it couldn't be told whether this recording is ours (left for a later run).
    private function reconcileProviderRecording(RecordingProviderInterface $provider, string $name, ProviderRecording $item, Collection $items): bool
    {
        $recording = $this->ours($name)->where('provider_recording_id', $item->id)->first();

        if (! $recording) {
            $item = $this->withDetails($provider, $item);
            $recording = $this->match($name, $item, $items);
        }

        if ($recording === false) {
            return false;
        }

        // In one of our own rooms (prefix and a video session of ours) and none of ours: nobody consented to it, so it
        // is stopped and deleted whether or not recording is on.
        if (! $recording) {
            $this->counts['unknownDiscarded']++;
            Log::warning('A provider recording we do not hold was stopped or deleted.', [
                'provider' => $name, 'providerRecordingId' => $item->id, 'room' => $item->roomName, 'inProgress' => $item->isInProgress(),
            ]);
            $this->discard($provider, $name, $item);

            return true;
        }

        if (! in_array($recording->status, self::DEAD, true) || $recording->provider_deleted_at) {
            return true;
        }

        // Stopped now (by our instance id); its copy is deleted once the provider has finished it (a later run), not
        // by step 2 this run.
        if ($item->isInProgress()) {
            $this->discard($provider, $name, $item->withInstanceId($item->instanceId ?? $recording->provider_instance_id));
            $this->stillRunning[] = $recording->id;

            return true;
        }

        $this->call(fn () => $provider->deleteProviderCopy($recording));
        $recording->forceFill(['provider_deleted_at' => now()])->save();
        $this->counts['providerCopiesDeleted']++;

        return true;
    }

    // A running recording is only stopped by its instance id, never by a bare room-wide stop that could hit another
    // recording in the room (N5). With none known it is left running -- logged once a day -- and deleted once it has
    // finished.
    private function discard(RecordingProviderInterface $provider, string $name, ProviderRecording $item): void
    {
        if ($item->isInProgress() && ! $item->instanceId) {
            $this->counts['unstoppable']++;

            if (SchedulerOnce::key("session-recordings-unstoppable:{$name}:{$item->id}:".now()->toDateString(), now()->addDay())) {
                Log::warning('A running provider recording in our room has no instance id, so it can\'t be stopped safely; it is deleted once it finishes.', [
                    'provider' => $name, 'providerRecordingId' => $item->id, 'room' => $item->roomName,
                ]);
            }

            return;
        }

        $this->call(fn () => $provider->discardProviderRecording($item));
    }

    // The list may leave the instance id (and type) out; the recording itself may have them (UNVERIFIED, SCRUM-317).
    private function withDetails(RecordingProviderInterface $provider, ProviderRecording $item): ProviderRecording
    {
        if ($item->instanceId) {
            return $item;
        }

        $details = $this->call(fn () => $provider->findProviderRecording($item->id));

        return $details ? $item->withInstanceId($details->instanceId, $item->type ?? $details->type) : $item;
    }

    private function ours(string $name)
    {
        return SessionRecording::query()->where('provider', $name);
    }

    // Ours (a SessionRecording), not ours (null), or can't tell yet (false: left for a later run).
    private function match(string $name, ProviderRecording $item, Collection $items): SessionRecording|false|null
    {
        // Ours are only ever audio-only on Daily.
        if ($name === 'daily' && $item->type !== null && $item->type !== DailyRecordingProvider::TYPE) {
            return null;
        }

        if ($item->instanceId) {
            $recording = $this->ours($name)->where('provider_instance_id', $item->instanceId)->first();

            // Our instance id on a second provider recording is not ours.
            return $recording && $this->adopt($recording, $item) ? $recording : null;
        }

        if (! $item->startedAt) {
            return null;
        }

        // Ours whose start was sent just before this one started, in this room, and whose provider id we don't know:
        // live or dead alike (a start that failed may still have started one -- it is then deleted as that row's).
        $candidates = $this->ours($name)
            ->whereNull('provider_recording_id')
            ->whereNotNull('provider_instance_id')
            ->whereBetween('start_sent_at', [
                $item->startedAt->copy()->subSeconds(self::ADOPT_SECONDS_AFTER),
                $item->startedAt->copy()->addSeconds(self::ADOPT_SECONDS_BEFORE),
            ])
            ->whereHas('videoSession', fn ($query) => $query->where('provider_room_id', $item->roomName))
            ->limit(2)
            ->get();

        // Two of ours could have started it, or (N4) another unmatched provider recording in the room also falls in the
        // one candidate's window: which is which can't be told yet.
        if ($candidates->count() > 1 || ($candidates->count() === 1 && $this->rivalsInWindow($name, $candidates->first(), $item, $items))) {
            $this->counts['ambiguous']++;

            if (SchedulerOnce::key("session-recordings-ambiguous:{$name}:{$item->id}:".now()->toDateString(), now()->addDay())) {
                Log::warning('A provider recording can\'t be told apart from another; left for a later run.', ['provider' => $name, 'providerRecordingId' => $item->id, 'room' => $item->roomName]);
            }

            return false;
        }

        $recording = $candidates->first();

        return $recording && $this->adopt($recording, $item) ? $recording : null;
    }

    // Other listed recordings in the same room, inside this recording of ours' window, not matched to any of ours.
    private function rivalsInWindow(string $name, SessionRecording $recording, ProviderRecording $item, Collection $items): bool
    {
        $from = $recording->start_sent_at->copy()->subSeconds(self::ADOPT_SECONDS_BEFORE);
        $to = $recording->start_sent_at->copy()->addSeconds(self::ADOPT_SECONDS_AFTER);

        $rivals = $items
            ->filter(fn (ProviderRecording $other) => $other->id !== $item->id
                && $other->roomName === $item->roomName
                && $other->startedAt && $other->startedAt->between($from, $to))
            ->pluck('id');

        if ($rivals->isEmpty()) {
            return false;
        }

        $matched = $this->ours($name)->whereIn('provider_recording_id', $rivals->all())->pluck('provider_recording_id');

        return $rivals->diff($matched)->isNotEmpty();
    }

    private function adopt(SessionRecording $recording, ProviderRecording $item): bool
    {
        if ($recording->provider_recording_id !== null) {
            return $recording->provider_recording_id === $item->id;
        }

        $adopted = SessionRecording::query()
            ->whereKey($recording->id)
            ->whereNull('provider_recording_id')
            ->update(['provider_recording_id' => $item->id]) === 1;

        $recording->refresh();

        if ($adopted) {
            $this->counts['adopted']++;
        }

        return $recording->provider_recording_id === $item->id;
    }

    // One of this database's rooms on that provider -- and on Daily, with this environment's prefix.
    private function isOurRoom(string $name, ?string $room): bool
    {
        if (blank($room) || ($name === 'daily' && ! str_starts_with($room, (string) config('video.room_prefix')))) {
            return false;
        }

        return $this->ourRooms["{$name}:{$room}"] ??= VideoSession::query()->where('provider', $name)->where('provider_room_id', $room)->exists();
    }

    // Step 2.
    private function deleteLeftoverProviderCopies(RecordingProviderInterface $provider, string $name): void
    {
        SessionRecording::query()
            ->where('provider', $name)
            ->whereIn('status', SessionRecordingStatusEnum::valuesOf([SessionRecordingStatusEnum::deleted, SessionRecordingStatusEnum::failed, SessionRecordingStatusEnum::available]))
            ->whereNull('provider_deleted_at')
            ->whereNotNull('provider_recording_id')
            ->whereNotIn('id', $this->stillRunning)
            ->lazyById()
            ->each(function (SessionRecording $recording) use ($provider) {
                try {
                    $this->call(fn () => $provider->deleteProviderCopy($recording));
                } catch (ReconcileRunStopped $stopped) {
                    throw $stopped;
                } catch (Throwable $exception) {
                    $this->counts['errors']++;

                    // Daily may still be finishing it; tried again every run, logged once a day.
                    if (SchedulerOnce::key("session-recording-provider-copy:{$recording->id}:".now()->toDateString(), now()->addDay())) {
                        Log::warning('A deleted or failed session recording\'s provider copy could not be deleted yet.', [
                            'session_recording_id' => $recording->id, 'error' => class_basename($exception),
                        ]);
                    }

                    return;
                }

                $recording->forceFill(['provider_deleted_at' => now()])->save();
                $this->counts['providerCopiesDeleted']++;
            });
    }

    // Step 3. StopSessionRecordingAction itself isn't gated, so this works with recording off.
    private function stopWhileSwitchedOff(string $name): void
    {
        SessionRecording::query()
            ->where('provider', $name)
            ->whereIn('status', SessionRecordingStatusEnum::valuesOf([
                SessionRecordingStatusEnum::requested, SessionRecordingStatusEnum::consenting,
                SessionRecordingStatusEnum::starting, SessionRecordingStatusEnum::recording,
            ]))
            ->lazyById()
            ->each(function (SessionRecording $recording) {
                try {
                    $this->call(fn () => StopSessionRecordingAction::new()->execute($recording));
                    $this->counts['stoppedSwitchedOff']++;
                } catch (ReconcileRunStopped $stopped) {
                    throw $stopped;
                } catch (Throwable $exception) {
                    $this->counts['errors']++;
                    Log::warning('Could not stop a session recording after recording was switched off.', [
                        'session_recording_id' => $recording->id, 'error' => class_basename($exception),
                    ]);
                }
            });
    }

    // Step 4.
    private function settleStuckRecordings(RecordingProviderInterface $provider, string $name, bool $trusted): void
    {
        SessionRecording::query()
            ->where('provider', $name)
            ->whereIn('status', SessionRecordingStatusEnum::valuesOf(self::WORKING))
            ->where('updated_at', '<=', now()->subMinutes((int) config('video.recording.reconcile_after_minutes')))
            ->where(fn ($query) => $query->where('status', '!=', SessionRecordingStatusEnum::processing->value)->orWhereNull('provider_ready_at'))
            // Without its provider id, only a listing that could be trusted this run can tell "not there" from "not seen".
            ->when(! $trusted, fn ($query) => $query->whereNotNull('provider_recording_id'))
            ->lazyById()
            ->each(function (SessionRecording $recording) use ($provider) {
                try {
                    $this->settle($recording, $this->call(fn () => $provider->status($recording)));
                } catch (ReconcileRunStopped $stopped) {
                    throw $stopped;
                } catch (Throwable $exception) {
                    $this->counts['errors']++;
                    Log::warning('Could not settle a session recording with its provider.', [
                        'session_recording_id' => $recording->id, 'error' => class_basename($exception),
                    ]);
                }
            });
    }

    private function settle(SessionRecording $recording, RecordingStatusDTO $status): void
    {
        $from = $recording->status;

        // A stop that came while it was starting: stopped and deleted, as the start itself would have.
        if ($from === SessionRecordingStatusEnum::starting && $recording->stop_requested_at) {
            DeleteSessionRecordingAction::new()->execute($recording, DeleteSessionRecordingAction::reasonForStopWhileStarting($recording->session_id));
            $this->counts['settled']++;

            return;
        }

        // Unknown here means a trusted listing didn't show it -- failed only after it has been missing from several.
        if ($status->state === RecordingProviderStateEnum::unknown && $this->countMiss($recording) < self::MISSES_BEFORE_FAILED) {
            $this->counts['awaitingProvider']++;

            return;
        }

        if (in_array($status->state, [RecordingProviderStateEnum::failed, RecordingProviderStateEnum::unknown], true)) {
            if ($recording->transition([$from], SessionRecordingStatusEnum::failed)) {
                $this->counts['failed']++;
                Log::warning('A session recording failed at the provider.', ['session_recording_id' => $recording->id, 'was' => $from->value]);
                $this->purgeFailed($recording);
            }

            return;
        }

        if ($status->state === RecordingProviderStateEnum::ready) {
            if ($recording->transition([$from], SessionRecordingStatusEnum::processing, ['provider_ready_at' => now(), 'duration_seconds' => $status->durationSeconds], fn ($query) => $query->whereNull('provider_ready_at'))) {
                $this->counts['settled']++;
                // SCRUM-493: the file is ready -- fetch it.
                CopyInSessionRecordingJob::dispatchFor($recording->id);
            }

            return;
        }

        // Still in progress at the provider: a start it confirmed, or a stop to (re)send.
        if ($from === SessionRecordingStatusEnum::starting) {
            if ($recording->transition([$from], SessionRecordingStatusEnum::recording, [], fn ($query) => $query->whereNull('stop_requested_at'))) {
                $this->counts['settled']++;
            }
        } elseif ($from === SessionRecordingStatusEnum::stopping || ($from === SessionRecordingStatusEnum::recording && $recording->stop_requested_at)) {
            $this->call(fn () => StopSessionRecordingAction::new()->execute($recording));
            $this->counts['settled']++;
        } elseif ($from === SessionRecordingStatusEnum::processing) {
            $this->alertIfLong($recording);
        }
    }

    // Step 4b (SCRUM-493). Queued, not run here: a download is no work for the reconciler's run.
    private function queueCopyIns(string $name): void
    {
        try {
            SessionRecording::query()
                ->where('provider', $name)
                ->where('status', SessionRecordingStatusEnum::processing->value)
                ->whereNotNull('provider_ready_at')
                ->whereNull('path')
                ->whereNull('deleted_at')
                ->whereNull('admin_delete_requested_at')
                ->where('updated_at', '<=', now()->subMinutes((int) config('video.recording.reconcile_after_minutes')))
                ->lazyById()
                ->each(function (SessionRecording $recording) {
                    // Review R5: a terminal give-up -- re-queued this many times and still not in, it is failed (and so
                    // its provider copy deleted by step 2: nothing of ours can play it, and the provider must not keep it).
                    if ($this->countCopyInRequeue($recording) > self::COPY_IN_REQUEUES_BEFORE_FAILED) {
                        if ($recording->transition([SessionRecordingStatusEnum::processing], SessionRecordingStatusEnum::failed)) {
                            $this->counts['copyInGaveUp']++;
                            Log::error('A session recording could not be copied in after repeated attempts; it is marked failed.', ['session_recording_id' => $recording->id]);
                            $this->purgeFailed($recording);
                        }

                        return;
                    }

                    CopyInSessionRecordingJob::dispatchFor($recording->id);
                    $this->counts['copyInQueued']++;
                });
        } catch (Throwable $exception) {
            $this->counts['errors']++;
            Log::warning('Could not queue session recordings to be copied in.', ['error' => class_basename($exception)]);
        }
    }

    // Security re-review N1: a failed recording keeps no file of ours (a copy-in attempt may have left one under its
    // prefix). A disk failure is logged; the sweep prefix-cleans recently failed rows too.
    private function purgeFailed(SessionRecording $recording): void
    {
        try {
            DeleteSessionRecordingAction::new()->purgeFiles($recording);
        } catch (Throwable $exception) {
            $this->counts['errors']++;
            Log::warning('A failed session recording\'s files could not be deleted; the sweep retries.', [
                'session_recording_id' => $recording->id, 'error' => class_basename($exception),
            ]);
        }
    }

    // How many times step 4b has queued this recording's copy-in again (scheduler cache store, as countMiss(); two days'
    // expiry, so a recording a day's outage held up isn't failed for it the moment the outage ends).
    private function countCopyInRequeue(SessionRecording $recording): int
    {
        $store = Cache::store(config('cache.scheduler_store'));
        $key = "session-recording-copy-in-requeues:{$recording->id}";
        $store->add($key, 0, now()->addDays(2));

        return (int) $store->increment($key);
    }

    // How many trusted listings in a row this recording has now been missing from. In the scheduler's cache store
    // (which the deploy's cache:clear leaves alone); a day's expiry, far longer than three five-minute runs.
    private function countMiss(SessionRecording $recording): int
    {
        $store = Cache::store(config('cache.scheduler_store'));
        $key = "session-recording-missing:{$recording->id}";
        $store->add($key, 0, now()->addDay());

        return (int) $store->increment($key);
    }

    // Step 5. The rooms of recordings whose start was sent in the lookback and is over, while their call is open.
    private function secureRooms(RecordingProviderInterface $provider, string $name): void
    {
        VideoSession::query()
            ->where('provider', $name)
            ->whereNull('ended_at')
            ->whereHas('recordings', fn ($query) => $query
                ->where('start_sent_at', '>=', now()->subHours((int) config('video.recording.reconcile_lookback_hours')))
                ->where('status', '!=', SessionRecordingStatusEnum::starting->value))
            ->lazyById()
            ->each(function (VideoSession $videoSession) use ($provider) {
                try {
                    $this->call(fn () => $provider->secureRoom($videoSession));
                    $this->counts['roomsSecured']++;
                } catch (ReconcileRunStopped $stopped) {
                    throw $stopped;
                } catch (Throwable $exception) {
                    $this->counts['errors']++;
                    Log::critical('A video room may still let participants start a recording: securing it failed.', [
                        'video_session_id' => $videoSession->id, 'error' => class_basename($exception),
                    ]);
                }
            });
    }

    // Still being finished by the provider an hour after it stopped: once a day per recording, to follow up by hand.
    private function alertIfLong(SessionRecording $recording): void
    {
        if ($recording->updated_at->lte(now()->subHour()) && SchedulerOnce::key("session-recording-stuck:{$recording->id}:".now()->toDateString(), now()->addDay())) {
            Log::warning('A session recording is still being processed by the provider an hour after it stopped.', ['session_recording_id' => $recording->id]);
        }
    }

    // Every provider call goes through here: the run's budget, and a 429 ends the run.
    private function call(callable $providerCall): mixed
    {
        if (++$this->providerCalls > (int) config('video.recording.reconcile_max_provider_calls')) {
            throw new ReconcileRunStopped('provider call budget spent');
        }

        try {
            return $providerCall();
        } catch (RequestException $exception) {
            if ($exception->response->status() === 429) {
                throw new ReconcileRunStopped('the provider is rate limiting (429)');
            }

            throw $exception;
        }
    }
}
