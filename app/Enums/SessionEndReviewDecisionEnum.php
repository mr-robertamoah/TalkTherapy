<?php

namespace App\Enums;

use App\Traits\EnumTrait;

// SCRUM-558: what the administrator decided -- the session was held (billed, its star), or it is closed as abandoned.
enum SessionEndReviewDecisionEnum: string
{
    use EnumTrait;

    case held = 'held';
    case abandoned = 'abandoned';
}
