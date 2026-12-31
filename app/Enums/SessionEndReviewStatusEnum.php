<?php

namespace App\Enums;

use App\Traits\EnumTrait;

// SCRUM-558: a session end review waits for an administrator (open) until one decides it (decided) -- or until the
// session stops waiting for its end some other way, or is deleted (superseded: closed undecided, by
// SessionEndReview::closeOpenFor -- SCRUM-558 M5 review).
enum SessionEndReviewStatusEnum: string
{
    use EnumTrait;

    case open = 'open';
    case decided = 'decided';
    case superseded = 'superseded';
}
