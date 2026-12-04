<?php

namespace App\Enums;

use App\Traits\EnumTrait;

// SCRUM-489 (TT-3.4b): a recording attempt's life. The counsellor asks (requested), both people answer (consenting),
// the provider is told to start (starting) and confirms (recording); then stopping, and processing while our copy is
// fetched, until it is available. A request that doesn't end with both agreeing -- a decline and no answer alike --
// is not_recorded (the user's decision: the two look the same). failed is the provider's error; deleted is the
// tombstone left after a withdrawal, a participant's delete or the retention sweep.
//
// Terminal means "no longer in progress": at most one non-terminal recording per video session (the
// session_recordings.active_video_session_id unique index -- its migration's CASE list must match nonTerminal()). An
// available recording is terminal in that sense but can still become deleted.
enum SessionRecordingStatusEnum: string
{
    use EnumTrait;

    // SCRUM-491 (TT-3.4d): the only statuses the two people are ever told (publicStatus()).
    public const PUBLIC_REQUESTED = 'requested';

    public const PUBLIC_RECORDING = 'recording';

    public const PUBLIC_NOT_RECORDING = 'not_recording';

    case requested = 'REQUESTED';
    case consenting = 'CONSENTING';
    case starting = 'STARTING';
    case recording = 'RECORDING';
    case stopping = 'STOPPING';
    case processing = 'PROCESSING';
    case available = 'AVAILABLE';
    case deleted = 'DELETED';
    case not_recorded = 'NOT_RECORDED';
    case failed = 'FAILED';

    /** @return list<self> */
    public static function nonTerminal(): array
    {
        return [self::requested, self::consenting, self::starting, self::recording, self::stopping, self::processing];
    }

    // SCRUM-491 (review): the statuses StopSessionRecordingAction acts on (processing has already stopped).
    /** @return list<self> */
    public static function stoppable(): array
    {
        return [self::requested, self::consenting, self::starting, self::recording, self::stopping];
    }

    /** @return list<self> */
    public static function terminal(): array
    {
        return array_values(array_filter(self::cases(), fn (self $status) => $status->isTerminal()));
    }

    /**
     * @param  list<self>  $statuses
     * @return list<string>
     */
    public static function valuesOf(array $statuses): array
    {
        return array_map(fn (self $status) => $status->value, $statuses);
    }

    // SCRUM-491 (TT-3.4d): asked for or starting => requested; running => recording; anything else (stopping,
    // processing, available, deleted, not_recorded, failed) => not_recording. A decline and no answer both stay
    // requested until the window runs out, then not_recording.
    public function publicStatus(): string
    {
        return match ($this) {
            self::requested, self::consenting, self::starting => self::PUBLIC_REQUESTED,
            self::recording => self::PUBLIC_RECORDING,
            default => self::PUBLIC_NOT_RECORDING,
        };
    }

    public function isTerminal(): bool
    {
        return ! in_array($this, self::nonTerminal(), true);
    }
}
