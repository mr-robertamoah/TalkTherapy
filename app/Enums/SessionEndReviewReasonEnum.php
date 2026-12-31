<?php

namespace App\Enums;

use App\Traits\EnumTrait;

// SCRUM-558: why a session's end waits for an administrator instead of being confirmed automatically.
enum SessionEndReviewReasonEnum: string
{
    use EnumTrait;

    // Someone in the session said something is wrong with it (M5).
    case disputed = 'disputed';
    // The therapy can't go on: its counsellor is suspended, or its minor client (a member) is paused for a missing guardian.
    case cannotProceed = 'cannot_proceed';
    // Whoever asked to end it, or everyone on the side that has to confirm it, no longer has an account.
    case partyGone = 'party_gone';
    // It was already waiting long before end confirmation by time shipped (older than limits.session_end_backlog_days).
    case backlog = 'backlog';
}
