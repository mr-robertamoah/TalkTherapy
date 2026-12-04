<?php

namespace App\Services\Daily;

use App\Contracts\RecordingProviderInterface;
use App\DTOs\Recording\ProviderRecording;
use App\DTOs\Recording\ProviderRecordingList;
use App\DTOs\Recording\RecordingArtifact;
use App\DTOs\Recording\RecordingStatusDTO;
use App\Enums\RecordingProviderStateEnum;
use App\Models\SessionRecording;
use App\Models\VideoSession;
use App\Services\Recording\RecordingProviderException;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

// SCRUM-490 (TT-3.4c): Daily's cloud recording, built to the SCRUM-488 spike's API shapes
// (documentation/operations/session-recording-providers.md) -- desk research only, so every UNVERIFIED point there is
// for SCRUM-317's live test.
//
// Who can start a recording is not settled by Daily's docs: a room with `enable_recording` may let any participant
// start one from their browser. So `enable_recording` never goes on a token (DailyVideoProvider; pinned by tests),
// and the room only ever gets it when video.recording.daily_room_enable_for_start is on (off until SCRUM-317 shows the
// REST start needs it AND that `null` clears it) -- then only from just before the server's start until straight
// after it, the clear read back to confirm it. Every start carries our own instanceId and an explicit maxDuration; the
// reconciler stops and deletes recordings in our rooms we don't hold.
class DailyRecordingProvider implements RecordingProviderInterface
{
    public const TYPE = 'cloud-audio-only';

    // Daily's access links last 900 s to 12 h; the copy-in fetches straight away, so the shortest.
    private const ACCESS_LINK_SECONDS = 900;

    private const LIST_PAGE_SIZE = 100;

    // Bounds one reconciler run (10 x 100 recordings); a listing cut short here says it isn't complete.
    private const LIST_MAX_PAGES = 10;

    public function __construct(private DailyClient $client) {}

    public function start(VideoSession $videoSession, SessionRecording $recording): string
    {
        $room = $videoSession->provider_room_id ?: throw new RecordingProviderException("Video session {$videoSession->id} has no Daily room to record.");
        $instanceId = $recording->provider_instance_id ?: throw new RecordingProviderException("Session recording {$recording->id} has no instance id.");

        $options = [
            // Audio only: one .m4a file, nothing composed from video.
            'type' => self::TYPE,
            'instanceId' => $instanceId,
            'maxDuration' => (int) config('video.recording.max_duration_seconds'),
        ];

        if (! config('video.recording.daily_room_enable_for_start')) {
            $this->client->startRecording($room, $options);

            return $instanceId;
        }

        $this->client->updateRoomProperties($room, ['enable_recording' => self::TYPE]);

        // Cleared whether the start worked or not. A clear that can't be confirmed is critical, but doesn't fail a
        // start that worked: the reconciler's secureRoom() keeps trying while the setting is on.
        try {
            $this->client->startRecording($room, $options);
        } finally {
            try {
                $this->clearRoomRecording($room);
            } catch (Throwable $exception) {
                Log::critical('A Daily room may still let participants start a recording: clearing enable_recording after a start could not be confirmed.', [
                    'room' => $room, 'session_recording_id' => $recording->id, 'error' => class_basename($exception),
                ]);
            }
        }

        return $instanceId;
    }

    public function stop(SessionRecording $recording): void
    {
        $room = $this->roomOf($recording);

        // Whether the REST stop takes an instanceId is UNVERIFIED (SCRUM-317); a recording started with one may need it.
        $this->client->stopRecording($room, array_filter(['instanceId' => $recording->provider_instance_id]));

        // In case clearing it straight after the start failed.
        if (config('video.recording.daily_room_enable_for_start')) {
            rescue(fn () => $this->clearRoomRecording($room, onlyIfSet: true), report: true);
        }
    }

    public function status(SessionRecording $recording): RecordingStatusDTO
    {
        // Daily's start answers only "sent"; until the reconciler (or, later, the webhook) has learned the recording's
        // id there is nothing to ask about.
        if (! $recording->provider_recording_id) {
            return RecordingStatusDTO::unknown();
        }

        $found = $this->client->getRecording($recording->provider_recording_id);

        if ($found === null) {
            return RecordingStatusDTO::failed();
        }

        return new RecordingStatusDTO($this->stateOf($found), isset($found['duration']) ? (int) $found['duration'] : null);
    }

    public function artifact(SessionRecording $recording): RecordingArtifact
    {
        $link = $this->client->getRecordingAccessLink($this->recordingIdOf($recording), self::ACCESS_LINK_SECONDS);

        return RecordingArtifact::download($link['download_link'] ?? throw new RecordingProviderException("Daily gave no download link for session recording {$recording->id}."));
    }

    public function deleteProviderCopy(SessionRecording $recording): void
    {
        // Never sent to Daily: nothing there to delete.
        if (! $recording->provider_recording_id && ! $recording->provider_instance_id) {
            return;
        }

        $this->client->deleteRecording($this->recordingIdOf($recording));
    }

    // Pages GET /recordings to the cap, keeping those started at or after $since. Doesn't rely on the order (newest
    // first is UNVERIFIED, SCRUM-317): older ones are skipped, not taken as the end. Complete only when Daily's last
    // page was reached.
    public function listProviderRecordings(CarbonInterface $since): ProviderRecordingList
    {
        $items = [];
        $cursor = null;
        $previousStart = null;
        $outOfOrder = false;

        for ($page = 0; $page < self::LIST_MAX_PAGES; $page++) {
            $data = $this->client->listRecordings(array_filter(['limit' => self::LIST_PAGE_SIZE, 'starting_after' => $cursor]))['data'] ?? [];

            foreach ($data as $item) {
                $startedAt = isset($item['start_ts']) ? Carbon::createFromTimestamp($item['start_ts']) : null;
                $outOfOrder = $outOfOrder || ($startedAt && $previousStart && $startedAt->gt($previousStart));
                $previousStart = $startedAt ?? $previousStart;

                if (! $startedAt || $startedAt->gte($since)) {
                    $items[] = $this->providerRecordingFrom($item);
                }
            }

            if (count($data) < self::LIST_PAGE_SIZE) {
                $this->warnIfOutOfOrder($outOfOrder);

                return new ProviderRecordingList($items, true);
            }

            $cursor = end($data)['id'];
        }

        $this->warnIfOutOfOrder($outOfOrder);
        Log::warning('Daily\'s recordings list was longer than one reconciler run reads; recordings past the cap were not checked.', [
            'pages' => self::LIST_MAX_PAGES, 'pageSize' => self::LIST_PAGE_SIZE,
        ]);

        return new ProviderRecordingList($items, false);
    }

    public function findProviderRecording(string $providerRecordingId): ?ProviderRecording
    {
        $found = $this->client->getRecording($providerRecordingId);

        return $found === null ? null : $this->providerRecordingFrom($found);
    }

    public function discardProviderRecording(ProviderRecording $recording): void
    {
        if (! $recording->isInProgress()) {
            $this->client->deleteRecording($recording->id);

            return;
        }

        // Never a bare room-wide stop (security re-check N5): without the instance id it could stop another recording
        // in the room.
        if (! $recording->roomName || ! $recording->instanceId) {
            throw new RecordingProviderException("Daily recording {$recording->id} is still running and can't be stopped without its room and instance id.");
        }

        // A running recording is stopped; once Daily has finished it, the next reconciler run deletes it.
        $this->client->stopRecording($recording->roomName, ['instanceId' => $recording->instanceId]);
    }

    // Only ever needed while the room setting is used at all: a room is only given enable_recording by start().
    public function secureRoom(VideoSession $videoSession): void
    {
        if ($videoSession->provider_room_id) {
            $this->clearRoomRecording($videoSession->provider_room_id, onlyIfSet: true);
        }
    }

    private function providerRecordingFrom(array $item): ProviderRecording
    {
        return new ProviderRecording(
            (string) $item['id'],
            $item['room_name'] ?? null,
            // Not in Daily's documented shapes (UNVERIFIED); used when present.
            $item['instanceId'] ?? $item['instance_id'] ?? null,
            $this->stateOf($item),
            isset($item['start_ts']) ? Carbon::createFromTimestamp($item['start_ts']) : null,
            $item['type'] ?? null,
        );
    }

    private function stateOf(array $recording): RecordingProviderStateEnum
    {
        return match ($recording['status'] ?? null) {
            'in-progress' => RecordingProviderStateEnum::in_progress,
            'finished' => RecordingProviderStateEnum::ready,
            default => RecordingProviderStateEnum::failed, // canceled, or anything undocumented
        };
    }

    // Clears the room's enable_recording and reads it back (that `null` clears it is UNVERIFIED, SCRUM-317); with
    // $onlyIfSet, reads first and leaves a room without it alone. A room that is gone has nothing to clear. Throws when
    // the clear can't be confirmed.
    private function clearRoomRecording(string $room, bool $onlyIfSet = false): void
    {
        if ($onlyIfSet && ! $this->roomAllowsRecording($this->client->getRoom($room))) {
            return;
        }

        $this->client->updateRoomProperties($room, ['enable_recording' => null]);

        if ($this->roomAllowsRecording($this->client->getRoom($room))) {
            throw new RecordingProviderException("Daily room {$room} still has enable_recording after clearing it.");
        }
    }

    // Daily's room object keeps its properties under `config`. Null, absent, false or empty all count as cleared (how
    // Daily reports a cleared value is UNVERIFIED, SCRUM-317).
    private function roomAllowsRecording(?array $room): bool
    {
        $value = data_get($room, 'config.enable_recording') ?? data_get($room, 'properties.enable_recording');

        return $room !== null && ! in_array($value, [null, false, ''], true);
    }

    private function warnIfOutOfOrder(bool $outOfOrder): void
    {
        if ($outOfOrder) {
            Log::warning('Daily\'s recordings list is not newest first, as assumed (SCRUM-317); the reconciler reads it to the page cap regardless.');
        }
    }

    private function roomOf(SessionRecording $recording): string
    {
        return $recording->videoSession?->provider_room_id
            ?: throw new RecordingProviderException("Session recording {$recording->id} has no Daily room.");
    }

    private function recordingIdOf(SessionRecording $recording): string
    {
        return $recording->provider_recording_id
            ?: throw new RecordingProviderException("Daily's id for session recording {$recording->id} isn't known yet.");
    }
}
