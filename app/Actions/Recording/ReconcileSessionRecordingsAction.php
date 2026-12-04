<?php

namespace App\Actions\Recording;

use App\Actions\Action;
use App\Contracts\RecordingProviderInterface;
use App\DTOs\Recording\ProviderRecording;
use App\DTOs\Recording\RecordingStatusDTO;
use App\Enums\RecordingProviderStateEnum;
use App\Enums\SessionRecordingDeletionReasonEnum;
use App\Enums\SessionRecordingStatusEnum;
use App\Models\SessionRecording;
use App\Services\Recording\RecordingProviders;
use App\Support\SchedulerOnce;
use Illuminate\Support\Facades\Log;
use Throwable;

// SCRUM-490 (TT-3.4c): the source of truth for recordings (the SCRUM-29 design: the reconciler first, Daily's webhook
// later only as a trigger to run it sooner). Every five minutes (routes/console.php), in three steps:
//
// 1. The provider's recordings since video.recording.reconcile_lookback_hours: each is matched to ours -- by the
//    provider's recording id, by our instance id, or, for one of our rooms with a recording whose provider id we don't
//    know yet (Daily's start only answers "sent"), adopted by the earliest recording started there. One we don't hold
//    is unauthorized: stopped, then deleted (discardProviderRecording). One whose recording is deleted, failed or
//    not_recorded is stopped and its copy deleted.
// 2. Provider copies of deleted and failed recordings still not deleted (the delete path couldn't yet) are deleted.
// 3. Recordings that haven't moved for video.recording.reconcile_after_minutes in starting, recording, stopping or
//    processing are checked with the provider and moved on: on to recording or processing, stopped if a stop was asked
//    for, failed when the provider failed it or has nothing. A processing recording the provider says is ready gets
//    provider_ready_at -- the copy-in (TT-3.4f) takes it from there.
//
// Deleting never depends on SessionRecordingFeature::isOn(): it all runs with recording switched off, for any
// provider recording supports (RecordingProviders::supports()); an unsupported provider (Chime) is skipped.
class ReconcileSessionRecordingsAction extends Action
{
    private const WORKING = [
        SessionRecordingStatusEnum::starting, SessionRecordingStatusEnum::recording,
        SessionRecordingStatusEnum::stopping, SessionRecordingStatusEnum::processing,
    ];

    private const DEAD = [
        SessionRecordingStatusEnum::deleted, SessionRecordingStatusEnum::failed, SessionRecordingStatusEnum::not_recorded,
    ];

    /** @var list<int> recordings whose provider copy was found still running this run */
    private array $stillRunning = [];

    private array $counts = ['adopted' => 0, 'unknownDiscarded' => 0, 'providerCopiesDeleted' => 0, 'settled' => 0, 'failed' => 0, 'errors' => 0];

    public function execute(): array
    {
        $providers = app(RecordingProviders::class);
        $listed = [];

        foreach ($this->providersInUse() as $name) {
            if (! $providers->supports($name)) {
                continue;
            }

            $provider = $providers->named($name);
            $listed[$name] = $this->reconcileProviderRecordings($provider, $name);
            $this->deleteLeftoverProviderCopies($provider, $name);
            $this->settleStuckRecordings($provider, $name, $listed[$name]);
        }

        if (array_sum($this->counts) > 0) {
            Log::info('Session recordings reconciled.', $this->counts);
        }

        return $this->counts;
    }

    // The configured provider (for recordings we may not hold at all), plus any other a recording still needs
    // something from (a provider switched since).
    private function providersInUse(): array
    {
        $fromRows = SessionRecording::query()
            ->where(fn ($query) => $query
                ->whereIn('status', $this->values(self::WORKING))
                ->orWhere(fn ($query) => $query->whereIn('status', $this->values(self::DEAD))->whereNull('provider_deleted_at')->whereNotNull('provider_recording_id')))
            ->distinct()
            ->pluck('provider')
            ->all();

        return array_values(array_unique([(string) config('video.provider'), ...$fromRows]));
    }

    // Step 1. False when the provider couldn't be listed, so step 3 doesn't fail a recording it simply couldn't see.
    private function reconcileProviderRecordings(RecordingProviderInterface $provider, string $name): bool
    {
        try {
            $items = collect($provider->listProviderRecordings(now()->subHours((int) config('video.recording.reconcile_lookback_hours'))))
                ->sortBy(fn (ProviderRecording $item) => $item->startedAt?->getTimestamp() ?? 0)
                ->values();
        } catch (Throwable $exception) {
            $this->counts['errors']++;
            Log::warning('Could not list the recording provider\'s recordings.', ['provider' => $name, 'error' => class_basename($exception)]);

            return false;
        }

        foreach ($items as $item) {
            try {
                $this->reconcileProviderRecording($provider, $name, $item);
            } catch (Throwable $exception) {
                $this->counts['errors']++;
                Log::warning('Could not reconcile a provider recording.', ['provider' => $name, 'providerRecordingId' => $item->id, 'error' => class_basename($exception)]);
            }
        }

        return true;
    }

    private function reconcileProviderRecording(RecordingProviderInterface $provider, string $name, ProviderRecording $item): void
    {
        $recording = $this->match($name, $item);

        if (! $recording) {
            $provider->discardProviderRecording($item);
            $this->counts['unknownDiscarded']++;
            Log::warning('A provider recording we do not hold was stopped or deleted.', [
                'provider' => $name, 'providerRecordingId' => $item->id, 'room' => $item->roomName, 'inProgress' => $item->isInProgress(),
            ]);

            return;
        }

        if (! in_array($recording->status, self::DEAD, true)) {
            return;
        }

        // Stopped now; its copy is deleted once the provider has finished it (a later run), not by step 2 this run.
        if ($item->isInProgress()) {
            $provider->discardProviderRecording($item);
            $this->stillRunning[] = $recording->id;

            return;
        }

        $provider->deleteProviderCopy($recording);
        $recording->forceFill(['provider_deleted_at' => now()])->save();
        $this->counts['providerCopiesDeleted']++;
    }

    private function match(string $name, ProviderRecording $item): ?SessionRecording
    {
        $ours = fn () => SessionRecording::query()->where('provider', $name);

        if ($recording = $ours()->where('provider_recording_id', $item->id)->first()) {
            return $recording;
        }

        if ($item->instanceId) {
            $recording = $ours()->where('provider_instance_id', $item->instanceId)->first();

            // Our instance id on a second provider recording is not ours.
            return $recording && $this->adopt($recording, $item) ? $recording : null;
        }

        if (! $item->roomName) {
            return null;
        }

        // A recording started in one of our rooms whose id we haven't learned: the earliest one there is ours (the
        // room never allows anyone else to start one before ours does -- DailyRecordingProvider); any later one isn't.
        $recording = $ours()
            ->whereNull('provider_recording_id')
            ->whereNotNull('provider_instance_id')
            ->whereIn('status', $this->values(self::WORKING))
            ->whereHas('videoSession', fn ($query) => $query->where('provider_room_id', $item->roomName))
            ->when($item->startedAt, fn ($query) => $query->where('created_at', '<=', $item->startedAt->copy()->addMinutes(5)))
            ->orderBy('id')
            ->first();

        return $recording && $this->adopt($recording, $item) ? $recording : null;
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

    // Step 2.
    private function deleteLeftoverProviderCopies(RecordingProviderInterface $provider, string $name): void
    {
        SessionRecording::query()
            ->where('provider', $name)
            ->whereIn('status', $this->values([SessionRecordingStatusEnum::deleted, SessionRecordingStatusEnum::failed]))
            ->whereNull('provider_deleted_at')
            ->whereNotNull('provider_recording_id')
            ->whereNotIn('id', $this->stillRunning)
            ->lazyById()
            ->each(function (SessionRecording $recording) use ($provider) {
                try {
                    $provider->deleteProviderCopy($recording);
                } catch (Throwable $exception) {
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

    // Step 3.
    private function settleStuckRecordings(RecordingProviderInterface $provider, string $name, bool $listed): void
    {
        SessionRecording::query()
            ->where('provider', $name)
            ->whereIn('status', $this->values(self::WORKING))
            ->where('updated_at', '<=', now()->subMinutes((int) config('video.recording.reconcile_after_minutes')))
            ->where(fn ($query) => $query->where('status', '!=', SessionRecordingStatusEnum::processing->value)->orWhereNull('provider_ready_at'))
            // Without its provider id, only a successful listing this run can tell "not there" from "not seen".
            ->when(! $listed, fn ($query) => $query->whereNotNull('provider_recording_id'))
            ->lazyById()
            ->each(function (SessionRecording $recording) use ($provider) {
                try {
                    $this->settle($provider, $recording, $provider->status($recording));
                } catch (Throwable $exception) {
                    $this->counts['errors']++;
                    Log::warning('Could not settle a session recording with its provider.', [
                        'session_recording_id' => $recording->id, 'error' => class_basename($exception),
                    ]);
                }
            });
    }

    private function settle(RecordingProviderInterface $provider, SessionRecording $recording, RecordingStatusDTO $status): void
    {
        $from = $recording->status;

        // A stop that came while it was starting: stopped and deleted, as the start itself would have.
        if ($from === SessionRecordingStatusEnum::starting && $recording->stop_requested_at) {
            DeleteSessionRecordingAction::new()->execute($recording, SessionRecordingDeletionReasonEnum::forStopWhileStarting($recording->session_id));
            $this->counts['settled']++;

            return;
        }

        if ($status->state === RecordingProviderStateEnum::failed) {
            if ($recording->transition([$from], SessionRecordingStatusEnum::failed)) {
                $this->counts['failed']++;
                Log::warning('A session recording failed at the provider.', ['session_recording_id' => $recording->id, 'was' => $from->value]);
            }

            return;
        }

        if ($status->state === RecordingProviderStateEnum::ready) {
            if ($recording->transition([$from], SessionRecordingStatusEnum::processing, ['provider_ready_at' => now(), 'duration_seconds' => $status->durationSeconds], fn ($query) => $query->whereNull('provider_ready_at'))) {
                $this->counts['settled']++;
            }

            return;
        }

        // Still in progress at the provider: a start it confirmed, or a stop to (re)send.
        if ($from === SessionRecordingStatusEnum::starting) {
            if ($recording->transition([$from], SessionRecordingStatusEnum::recording, [], fn ($query) => $query->whereNull('stop_requested_at'))) {
                $this->counts['settled']++;
            }
        } elseif ($from === SessionRecordingStatusEnum::stopping || ($from === SessionRecordingStatusEnum::recording && $recording->stop_requested_at)) {
            StopSessionRecordingAction::new()->execute($recording);
            $this->counts['settled']++;
        } elseif ($from === SessionRecordingStatusEnum::processing) {
            $this->alertIfLong($recording);
        }
    }

    // Still being finished by the provider an hour after it stopped: once a day per recording, to follow up by hand.
    private function alertIfLong(SessionRecording $recording): void
    {
        if ($recording->updated_at->lte(now()->subHour()) && SchedulerOnce::key("session-recording-stuck:{$recording->id}:".now()->toDateString(), now()->addDay())) {
            Log::warning('A session recording is still being processed by the provider an hour after it stopped.', ['session_recording_id' => $recording->id]);
        }
    }

    /** @param  list<SessionRecordingStatusEnum>  $statuses */
    private function values(array $statuses): array
    {
        return array_map(fn (SessionRecordingStatusEnum $status) => $status->value, $statuses);
    }
}
