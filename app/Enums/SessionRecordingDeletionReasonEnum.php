<?php

namespace App\Enums;

use App\Models\SessionRecordingConsent;
use App\Traits\EnumTrait;

// SCRUM-489 (TT-3.4b): why a recording was deleted (its row stays, as a tombstone). The one shared delete path
// (TT-3.4d/f) records which of these it was.
enum SessionRecordingDeletionReasonEnum: string
{
    use EnumTrait;

    // Either person withdrew consent: the whole session's recording goes (the user's decision).
    case consent_withdrawn = 'CONSENT_WITHDRAWN';
    // Either person deleted it themselves.
    case participant_request = 'PARTICIPANT_REQUEST';
    // The retention sweep (config('video.recording.retention_days')).
    case retention_expired = 'RETENTION_EXPIRED';
    // A participant's account was erased.
    case account_erased = 'ACCOUNT_ERASED';
    // SCRUM-490 (TT-3.4c): a stop (a withdrawal or the session ending) came while the provider was being told to
    // start; whatever it started is stopped and deleted at once.
    case stopped_while_starting = 'STOPPED_WHILE_STARTING';

    // Why a recording stopped while it was starting is deleted: a withdrawal if anyone in the session has withdrawn.
    public static function forStopWhileStarting(int $sessionId): self
    {
        return SessionRecordingConsent::sessionHasWithdrawal($sessionId) ? self::consent_withdrawn : self::stopped_while_starting;
    }
}
