<?php

namespace App\Enums;

use App\Traits\EnumTrait;

// SCRUM-558: a session end review waits for an administrator (open) until one decides it (decided).
enum SessionEndReviewStatusEnum: string
{
    use EnumTrait;

    case open = 'open';
    case decided = 'decided';
}
