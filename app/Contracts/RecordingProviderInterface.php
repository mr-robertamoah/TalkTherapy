<?php

namespace App\Contracts;

use App\DTOs\Recording\ProviderRecording;
use App\DTOs\Recording\ProviderRecordingList;
use App\DTOs\Recording\RecordingArtifact;
use App\DTOs\Recording\RecordingStatusDTO;
use App\Models\SessionRecording;
use App\Models\VideoSession;
use Carbon\CarbonInterface;

// SCRUM-490 (TT-3.4c): a video provider's recording API, kept apart from VideoProviderInterface so a video adapter
// with no recording (Chime, until the AWS decision) needn't stub any of it. Resolved through
// App\Services\Recording\RecordingProviders (by provider name, or by the provider a recording was made on).
//
// The ids are ours: an adapter reads what it needs (the room, our instance id, the provider's recording id) from the
// SessionRecording. Every method throws on a provider error; none of them changes our rows -- the actions do.
interface RecordingProviderInterface
{
    // Tells the provider to start an audio-only recording of this video session's room, tagged with the recording's
    // provider_instance_id and capped at video.recording.max_duration_seconds. Returns the provider's recording id
    // when it gives one straight away, else the instance id (Daily's start is asynchronous: "sent").
    public function start(VideoSession $videoSession, SessionRecording $recording): string;

    public function stop(SessionRecording $recording): void;

    // unknown while the provider's id for it isn't known yet; failed when the provider doesn't have it.
    public function status(SessionRecording $recording): RecordingStatusDTO;

    // Where the finished file can be fetched from (TT-3.4f's copy-in).
    public function artifact(SessionRecording $recording): RecordingArtifact;

    // Deletes the provider's copy. Succeeds (a copy that is already gone counts) or throws -- never a silent no-op.
    public function deleteProviderCopy(SessionRecording $recording): void;

    // The provider's recordings started at or after $since (for the reconciler), and whether that list is complete.
    public function listProviderRecordings(CarbonInterface $since): ProviderRecordingList;

    // One provider recording by the provider's id, with whatever detail the list leaves out (instance id, type); null
    // when the provider doesn't have it.
    public function findProviderRecording(string $providerRecordingId): ?ProviderRecording;

    // For a provider recording we must not keep (one we don't hold, or whose row is deleted, failed or not recorded):
    // stops it while it is still running -- by its instance id only, never a bare room-wide stop (throws without one)
    // -- and deletes it once it has finished. Succeeds or throws.
    public function discardProviderRecording(ProviderRecording $recording): void;

    // Makes sure nobody but our server can start a recording in this video session's room (Daily: the room's
    // enable_recording is cleared, and read back). Nothing to do where no room setting is ever made. Throws when it
    // can't confirm it.
    public function secureRoom(VideoSession $videoSession): void;
}
