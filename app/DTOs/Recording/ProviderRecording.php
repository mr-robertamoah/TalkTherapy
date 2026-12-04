<?php

namespace App\DTOs\Recording;

use App\Enums\RecordingProviderStateEnum;
use Carbon\CarbonInterface;

// SCRUM-490 (TT-3.4c): one recording as the provider reports it (RecordingProviderInterface::listProviderRecordings()
// and findProviderRecording()), for the reconciler to match against ours: the provider's recording id, the room, our
// instance id when the provider reports it (Daily's list documents none -- UNVERIFIED, SCRUM-317), and the recording
// type when reported (ours are always cloud-audio-only on Daily).
final class ProviderRecording
{
    public function __construct(
        public readonly string $id,
        public readonly ?string $roomName,
        public readonly ?string $instanceId,
        public readonly RecordingProviderStateEnum $state,
        public readonly ?CarbonInterface $startedAt = null,
        public readonly ?string $type = null,
    ) {}

    public function isInProgress(): bool
    {
        return $this->state === RecordingProviderStateEnum::in_progress;
    }
}
