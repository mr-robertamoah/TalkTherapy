<?php

namespace App\DTOs\Recording;

use App\Enums\RecordingProviderStateEnum;
use Carbon\CarbonInterface;

// SCRUM-490 (TT-3.4c): one recording as the provider lists it (RecordingProviderInterface::listProviderRecordings()),
// for the reconciler to match against ours: the provider's recording id, the room, and our instance id when the
// provider reports it (Daily's list documents none -- UNVERIFIED, SCRUM-317).
final class ProviderRecording
{
    public function __construct(
        public readonly string $id,
        public readonly ?string $roomName,
        public readonly ?string $instanceId,
        public readonly RecordingProviderStateEnum $state,
        public readonly ?CarbonInterface $startedAt = null,
    ) {}

    public function isInProgress(): bool
    {
        return $this->state === RecordingProviderStateEnum::in_progress;
    }
}
