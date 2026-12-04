<?php

namespace App\Enums;

use App\Traits\EnumTrait;

// SCRUM-489 (TT-3.4b): one person's answer about recording a session. A decline is never stored as an answer of its
// own -- someone who doesn't agree simply has no agree row (the user's decision: a decline looks like no answer).
enum SessionRecordingConsentDecisionEnum: string
{
    use EnumTrait;

    case agree = 'AGREE';
    case withdraw = 'WITHDRAW';
}
