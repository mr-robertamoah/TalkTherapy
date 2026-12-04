<?php

namespace App\Services\Daily;

use App\Services\Service;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

// Thin wrapper around Daily.co's REST API, mirroring PaystackClient's own established shape in
// this codebase exactly -- deliberately dumb: throws Laravel's own RequestException on a non-2xx
// response and lets DailyVideoProvider translate that, rather than coupling this class to an
// App\Exceptions\* type.
class DailyClient extends Service
{
    public function createRoom(array $data): array
    {
        return $this->request()
            ->post('/rooms', $data)
            ->throw()
            ->json();
    }

    public function createMeetingToken(array $properties): array
    {
        return $this->request()
            ->post('/meeting-tokens', ['properties' => $properties])
            ->throw()
            ->json();
    }

    public function deleteRoom(string $roomName): void
    {
        $this->request()->delete("/rooms/{$roomName}")->throw();
    }

    // TT-3.2b/SCRUM-309: Daily's own REST API for ejecting one or more currently-connected
    // participants without ending the room (https://docs.daily.co/reference/rest-api/rooms/eject).
    // Accepts `user_ids` (matching the `user_id` we already send when minting each participant's
    // own meeting token), so no separate Daily-generated participant id needs to be tracked.
    public function ejectParticipants(string $roomName, array $userIds): array
    {
        return $this->request()
            ->post("/rooms/{$roomName}/eject", ['user_ids' => $userIds])
            ->throw()
            ->json();
    }

    // TT-3.2f-e/SCRUM-322: Daily's own REST API for changing an already-connected participant's
    // permissions live, without a reconnect (https://docs.daily.co/reference/rest-api/rooms/update-permissions),
    // confirmed via the SCRUM-320 research spike. $data is keyed by participant id (mirroring
    // ejectParticipants()'s own `user_ids`, matching the `user_id` sent at token-mint time) ->
    // an array of permission fields (canSend, hasPresence, canAdmin, canReceive) to overwrite.
    public function updateRoomPermissions(string $roomName, array $data): array
    {
        return $this->request()
            ->post("/rooms/{$roomName}/update-permissions", ['data' => $data])
            ->throw()
            ->json();
    }

    // SCRUM-490 (TT-3.4c): the recording endpoints (documentation/operations/session-recording-providers.md). Only
    // DailyRecordingProvider calls these.
    // https://docs.daily.co/reference/rest-api/rooms/update-room
    public function updateRoomProperties(string $roomName, array $properties): array
    {
        return $this->request()
            ->post("/rooms/{$roomName}", ['properties' => $properties])
            ->throw()
            ->json();
    }

    // https://docs.daily.co/reference/rest-api/rooms/get-room-config -- null when the room is gone.
    public function getRoom(string $roomName): ?array
    {
        $response = $this->request()->get("/rooms/{$roomName}");

        return $response->notFound() ? null : $response->throw()->json();
    }

    // https://docs.daily.co/reference/rest-api/rooms/recordings/start -- asynchronous: answers {"status": "sent"}.
    public function startRecording(string $roomName, array $options): array
    {
        return $this->request()
            ->post("/rooms/{$roomName}/recordings/start", $options)
            ->throw()
            ->json();
    }

    // https://docs.daily.co/reference/rest-api/rooms/recordings/stop -- a room that is gone (404) has no recording
    // left running, so that counts as stopped.
    public function stopRecording(string $roomName, array $options): void
    {
        $response = $this->request()->post("/rooms/{$roomName}/recordings/stop", $options);

        if (! $response->notFound()) {
            $response->throw();
        }
    }

    // https://docs.daily.co/reference/rest-api/recordings/get-recording -- null when Daily has no such recording.
    public function getRecording(string $recordingId): ?array
    {
        $response = $this->request()->get('/recordings/'.rawurlencode($recordingId));

        return $response->notFound() ? null : $response->throw()->json();
    }

    // https://docs.daily.co/reference/rest-api/recordings/get-recording-link
    public function getRecordingAccessLink(string $recordingId, int $validForSeconds): array
    {
        return $this->request()
            ->get('/recordings/'.rawurlencode($recordingId).'/access-link', ['valid_for_secs' => $validForSeconds])
            ->throw()
            ->json();
    }

    // https://docs.daily.co/reference/rest-api/recordings/delete-recording -- a recording already gone (404) counts as
    // deleted.
    public function deleteRecording(string $recordingId): void
    {
        $response = $this->request()->delete('/recordings/'.rawurlencode($recordingId));

        if (! $response->notFound()) {
            $response->throw();
        }
    }

    // https://docs.daily.co/reference/rest-api/recordings/list-recordings -- one page.
    public function listRecordings(array $query): array
    {
        return $this->request()
            ->get('/recordings', $query)
            ->throw()
            ->json();
    }

    private function request(): PendingRequest
    {
        return Http::baseUrl(config('services.daily.base_url'))
            ->withToken(config('services.daily.api_key'))
            ->acceptJson()
            // TT-3.2f-f/SCRUM-323 security-review finding: grant/revoke call Daily while holding a
            // row lock -- bound how long a slow Daily can hold it (Laravel's default is 30s).
            ->connectTimeout(5)
            ->timeout(10);
    }
}
