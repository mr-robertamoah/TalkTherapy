<?php

namespace App\Services\Fake;

use App\Contracts\RecordingProviderInterface;
use App\DTOs\Recording\ProviderRecording;
use App\DTOs\Recording\ProviderRecordingList;
use App\DTOs\Recording\RecordingArtifact;
use App\DTOs\Recording\RecordingStatusDTO;
use App\Enums\RecordingProviderStateEnum;
use App\Enums\SessionRecordingStatusEnum;
use App\Models\SessionRecording;
use App\Models\VideoSession;
use App\Services\Recording\RecordingProviderException;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;
use LogicException;
use RuntimeException;
use Throwable;

// SCRUM-490 (TT-3.4c): the recording side of the fake video provider -- local development, browser QA and tests,
// never anywhere else (RecordingProviders refuses it outside local/testing). Makes no network call.
//
// Its default answers come from the recording row itself, so they hold across processes (a queue worker and the
// scheduler each get their own instance): a recording is in progress until a stop was asked for, then ready with
// the bundled one-second silent clip as its file. A test can script anything else (scriptStatus(), failNext(),
// addProviderRecording()) and assert on what was started, stopped, deleted and discarded -- those lists only cover
// this process.
class FakeRecordingProvider implements RecordingProviderInterface
{
    public const ARTIFACT = 'recording/fake-silent.m4a';

    /** @var list<string> instance ids started */
    public array $started = [];

    /** @var list<int> recording ids stopped */
    public array $stopped = [];

    /** @var list<int> recording ids whose provider copy was deleted */
    public array $deleted = [];

    /** @var list<string> provider recording ids discarded */
    public array $discarded = [];

    /** @var list<int> video sessions secureRoom() was asked about */
    public array $secured = [];

    // What listProviderRecordings() says about its own completeness.
    public bool $listComplete = true;

    /** @var array<string, ProviderRecording> what listProviderRecordings() returns, by provider recording id */
    private array $providerRecordings = [];

    /** @var array<string, RecordingStatusDTO> scripted status() answers, by provider recording id or instance id */
    private array $scriptedStatuses = [];

    /** @var array<string, Throwable> the next call to each method throws this */
    private array $failures = [];

    public function start(VideoSession $videoSession, SessionRecording $recording): string
    {
        $this->ensureOwnRecording($recording);
        $this->throwIfScripted('start');

        $id = 'fake-rec-'.Str::uuid();
        $this->started[] = $recording->provider_instance_id;
        $this->providerRecordings[$id] = new ProviderRecording(
            $id, $videoSession->provider_room_id, $recording->provider_instance_id, RecordingProviderStateEnum::in_progress, now(),
        );

        return $id;
    }

    public function stop(SessionRecording $recording): void
    {
        $this->ensureOwnRecording($recording);
        $this->throwIfScripted('stop');

        $this->stopped[] = $recording->id;

        if ($recording->provider_recording_id && isset($this->providerRecordings[$recording->provider_recording_id])) {
            $this->providerRecordings[$recording->provider_recording_id] = $this->withState($this->providerRecordings[$recording->provider_recording_id], RecordingProviderStateEnum::ready);
        }
    }

    public function status(SessionRecording $recording): RecordingStatusDTO
    {
        $this->ensureOwnRecording($recording);
        $this->throwIfScripted('status');

        foreach ([$recording->provider_recording_id, $recording->provider_instance_id] as $key) {
            if ($key && isset($this->scriptedStatuses[$key])) {
                return $this->scriptedStatuses[$key];
            }
        }

        // As Daily: nothing to ask about until the provider's id is known (the fake's start always hands one back).
        if (! $recording->provider_recording_id) {
            return RecordingStatusDTO::unknown();
        }

        $stopped = $recording->stop_requested_at
            || in_array($recording->status, [SessionRecordingStatusEnum::stopping, SessionRecordingStatusEnum::processing], true);

        return $stopped ? RecordingStatusDTO::ready(1) : RecordingStatusDTO::inProgress();
    }

    public function artifact(SessionRecording $recording): RecordingArtifact
    {
        $this->ensureOwnRecording($recording);
        $this->throwIfScripted('artifact');

        return RecordingArtifact::localFile(resource_path(self::ARTIFACT));
    }

    public function deleteProviderCopy(SessionRecording $recording): void
    {
        $this->ensureOwnRecording($recording);
        $this->throwIfScripted('deleteProviderCopy');

        // As Daily: a start that was sent but whose id we never got back can't be deleted by id (the reconciler finds it).
        if ($recording->provider_instance_id && ! $recording->provider_recording_id) {
            throw new RecordingProviderException("The fake's id for session recording {$recording->id} isn't known.");
        }

        $this->deleted[] = $recording->id;
        unset($this->providerRecordings[(string) $recording->provider_recording_id]);
    }

    public function listProviderRecordings(CarbonInterface $since): ProviderRecordingList
    {
        $this->throwIfScripted('listProviderRecordings');

        return new ProviderRecordingList(array_values(array_filter(
            $this->providerRecordings,
            fn (ProviderRecording $recording) => ! $recording->startedAt || $recording->startedAt->gte($since),
        )), $this->listComplete);
    }

    public function findProviderRecording(string $providerRecordingId): ?ProviderRecording
    {
        $this->throwIfScripted('findProviderRecording');

        return $this->providerRecordings[$providerRecordingId] ?? null;
    }

    public function discardProviderRecording(ProviderRecording $recording): void
    {
        $this->throwIfScripted('discardProviderRecording');

        // As Daily: never a stop without the instance id.
        if ($recording->isInProgress() && ! $recording->instanceId) {
            throw new RecordingProviderException("The fake won't stop recording {$recording->id} without its instance id.");
        }

        $this->discarded[] = $recording->id;

        // As Daily: a running one is only stopped (it finishes, and a later run deletes it).
        if ($recording->isInProgress()) {
            $this->providerRecordings[$recording->id] = $this->withState($recording, RecordingProviderStateEnum::ready);

            return;
        }

        unset($this->providerRecordings[$recording->id]);
    }

    // Nothing to secure: the fake has no room setting.
    public function secureRoom(VideoSession $videoSession): void
    {
        $this->secured[] = $videoSession->id;
    }

    // --- For tests -------------------------------------------------------------------------------------------------

    public function scriptStatus(string $providerRecordingOrInstanceId, RecordingStatusDTO $status): void
    {
        $this->scriptedStatuses[$providerRecordingOrInstanceId] = $status;
    }

    public function failNext(string $method, ?Throwable $exception = null): void
    {
        $this->failures[$method] = $exception ?? new RuntimeException("The fake recording provider's {$method} failed.");
    }

    public function addProviderRecording(ProviderRecording $recording): void
    {
        $this->providerRecordings[$recording->id] = $recording;
    }

    /** @return array<string, ProviderRecording> */
    public function providerRecordings(): array
    {
        return $this->providerRecordings;
    }

    private function throwIfScripted(string $method): void
    {
        if (isset($this->failures[$method])) {
            $exception = $this->failures[$method];
            unset($this->failures[$method]);

            throw $exception;
        }
    }

    private function withState(ProviderRecording $recording, RecordingProviderStateEnum $state): ProviderRecording
    {
        return new ProviderRecording($recording->id, $recording->roomName, $recording->instanceId, $state, $recording->startedAt, $recording->type);
    }

    // As the fake video provider's ensureOwnRoom(): never pretend to act on a real provider's recording.
    private function ensureOwnRecording(SessionRecording $recording): void
    {
        if ($recording->provider !== 'fake') {
            throw new LogicException("The fake recording provider can't act on a {$recording->provider} recording (session recording {$recording->id}).");
        }
    }
}
