<?php

namespace App\Services\Recording;

use App\Contracts\RecordingProviderInterface;
use App\DTOs\Recording\ProviderRecording;
use App\DTOs\Recording\ProviderRecordingList;
use App\DTOs\Recording\RecordingArtifact;
use App\DTOs\Recording\RecordingStatusDTO;
use App\Models\SessionRecording;
use App\Models\VideoSession;
use Carbon\CarbonInterface;

// SCRUM-490 (TT-3.4c): the recording provider for a video provider that has none (Chime, until the AWS decision,
// TT-3.4h). Every call refuses. The eligibility gate already refuses recording there (SessionRecordingFeature), and
// the reconciler skips it, so reaching this is a bug or a misconfiguration -- loud, never a silent no-op.
class UnsupportedRecordingProvider implements RecordingProviderInterface
{
    public function __construct(private string $provider) {}

    public function start(VideoSession $videoSession, SessionRecording $recording): string
    {
        $this->refuse();
    }

    public function stop(SessionRecording $recording): void
    {
        $this->refuse();
    }

    public function status(SessionRecording $recording): RecordingStatusDTO
    {
        $this->refuse();
    }

    public function artifact(SessionRecording $recording): RecordingArtifact
    {
        $this->refuse();
    }

    public function deleteProviderCopy(SessionRecording $recording): void
    {
        $this->refuse();
    }

    public function listProviderRecordings(CarbonInterface $since): ProviderRecordingList
    {
        $this->refuse();
    }

    public function findProviderRecording(string $providerRecordingId): ?ProviderRecording
    {
        $this->refuse();
    }

    public function discardProviderRecording(ProviderRecording $recording): void
    {
        $this->refuse();
    }

    public function secureRoom(VideoSession $videoSession): void
    {
        $this->refuse();
    }

    private function refuse(): never
    {
        throw new RecordingProviderException("Session recording is not supported on the {$this->provider} video provider.");
    }
}
