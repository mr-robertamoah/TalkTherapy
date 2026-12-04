<?php

namespace App\DTOs\Recording;

use App\Enums\RecordingProviderStateEnum;

// SCRUM-490 (TT-3.4c): RecordingProviderInterface::status()'s answer. $durationSeconds once the provider knows it.
final class RecordingStatusDTO
{
    public function __construct(
        public readonly RecordingProviderStateEnum $state,
        public readonly ?int $durationSeconds = null,
    ) {}

    public static function inProgress(): self
    {
        return new self(RecordingProviderStateEnum::in_progress);
    }

    public static function ready(?int $durationSeconds): self
    {
        return new self(RecordingProviderStateEnum::ready, $durationSeconds);
    }

    public static function failed(): self
    {
        return new self(RecordingProviderStateEnum::failed);
    }

    public static function unknown(): self
    {
        return new self(RecordingProviderStateEnum::unknown);
    }
}
