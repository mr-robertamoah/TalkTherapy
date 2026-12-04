<?php

namespace App\Services\Daily;

use App\Contracts\RecordingProviderInterface;
use App\DTOs\Recording\ProviderRecording;
use App\DTOs\Recording\RecordingArtifact;
use App\DTOs\Recording\RecordingStatusDTO;
use App\Enums\RecordingProviderStateEnum;
use App\Models\SessionRecording;
use App\Models\VideoSession;
use App\Services\Recording\RecordingProviderException;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

// SCRUM-490 (TT-3.4c): Daily's cloud recording, built to the SCRUM-488 spike's API shapes
// (documentation/operations/session-recording-providers.md) -- desk research only, so every UNVERIFIED point there is
// for SCRUM-317's live test.
//
// Who can start a recording is not settled by Daily's docs: a room with `enable_recording` may let any participant
// start one from their browser. So `enable_recording` never goes on a token (DailyVideoProvider; pinned by tests),
// and the room only ever gets it when video.recording.daily_room_enable_for_start is on (off until SCRUM-317 shows the
// REST start needs it) -- then only from just before the server's start until straight after it. Every start carries
// our own instanceId and an explicit maxDuration; the reconciler stops and deletes any recording we don't hold.
class DailyRecordingProvider implements RecordingProviderInterface
{
    // Daily's access links last 900 s to 12 h; the copy-in fetches straight away, so the shortest.
    private const ACCESS_LINK_SECONDS = 900;

    private const LIST_PAGE_SIZE = 100;

    // Bounds one reconciler run (10 x 100 recordings).
    private const LIST_MAX_PAGES = 10;

    public function __construct(private DailyClient $client) {}

    public function start(VideoSession $videoSession, SessionRecording $recording): string
    {
        $room = $videoSession->provider_room_id ?: throw new RecordingProviderException("Video session {$videoSession->id} has no Daily room to record.");
        $instanceId = $recording->provider_instance_id ?: throw new RecordingProviderException("Session recording {$recording->id} has no instance id.");

        $options = [
            // Audio only: one .m4a file, nothing composed from video.
            'type' => 'cloud-audio-only',
            'instanceId' => $instanceId,
            'maxDuration' => (int) config('video.recording.max_duration_seconds'),
        ];

        if (! config('video.recording.daily_room_enable_for_start')) {
            $this->client->startRecording($room, $options);

            return $instanceId;
        }

        $this->client->updateRoomProperties($room, ['enable_recording' => 'cloud-audio-only']);

        try {
            $this->client->startRecording($room, $options);
        } finally {
            $this->clearRoomRecording($room);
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
            $this->clearRoomRecording($room);
        }
    }

    public function status(SessionRecording $recording): RecordingStatusDTO
    {
        // Daily's start answers only "sent"; until the reconciler (or, later, the webhook) has learned the recording's
        // id there is nothing to ask about.
        if (! $recording->provider_recording_id) {
            return RecordingStatusDTO::failed();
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

    public function listProviderRecordings(CarbonInterface $since): iterable
    {
        $cursor = null;

        // Assumed newest first, paged with starting_after (UNVERIFIED, SCRUM-317).
        for ($page = 0; $page < self::LIST_MAX_PAGES; $page++) {
            $items = $this->client->listRecordings(array_filter(['limit' => self::LIST_PAGE_SIZE, 'starting_after' => $cursor]))['data'] ?? [];

            foreach ($items as $item) {
                $startedAt = isset($item['start_ts']) ? Carbon::createFromTimestamp($item['start_ts']) : null;

                if ($startedAt && $startedAt->lt($since)) {
                    return;
                }

                yield new ProviderRecording(
                    (string) $item['id'],
                    $item['room_name'] ?? null,
                    // Not in Daily's documented list shape (UNVERIFIED); used when present.
                    $item['instanceId'] ?? $item['instance_id'] ?? null,
                    $this->stateOf($item),
                    $startedAt,
                );
            }

            if (count($items) < self::LIST_PAGE_SIZE) {
                return;
            }

            $cursor = end($items)['id'];
        }
    }

    public function discardProviderRecording(ProviderRecording $recording): void
    {
        if (! $recording->isInProgress()) {
            $this->client->deleteRecording($recording->id);

            return;
        }

        if (! $recording->roomName) {
            throw new RecordingProviderException("Daily recording {$recording->id} is still running in an unknown room.");
        }

        // A running recording is stopped; once Daily has finished it, the next reconciler run deletes it.
        $this->client->stopRecording($recording->roomName, array_filter(['instanceId' => $recording->instanceId]));
    }

    private function stateOf(array $recording): RecordingProviderStateEnum
    {
        return match ($recording['status'] ?? null) {
            'in-progress' => RecordingProviderStateEnum::in_progress,
            'finished' => RecordingProviderStateEnum::ready,
            default => RecordingProviderStateEnum::failed, // canceled, or anything undocumented
        };
    }

    // Best effort: a failure here must not turn a started recording into a failed one. Reported, and tried again at
    // the stop.
    private function clearRoomRecording(string $room): void
    {
        rescue(fn () => $this->client->updateRoomProperties($room, ['enable_recording' => null]), report: true);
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
