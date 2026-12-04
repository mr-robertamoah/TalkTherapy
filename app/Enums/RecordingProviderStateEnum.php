<?php

namespace App\Enums;

use App\Traits\EnumTrait;

// SCRUM-490 (TT-3.4c): what a recording provider says about one recording (RecordingProviderInterface::status() and
// listProviderRecordings()). Daily: in-progress, finished, canceled. A recording the provider doesn't have (never
// started, or already deleted) is failed; unknown means we can't ask yet (Daily's id for it isn't learned).
enum RecordingProviderStateEnum: string
{
    use EnumTrait;

    case in_progress = 'IN_PROGRESS';
    case ready = 'READY';
    case failed = 'FAILED';
    case unknown = 'UNKNOWN';
}
