<?php

namespace App\Enums;

use App\Traits\EnumTrait;

// SCRUM-580 (SCRUM-560 M2): a support message is open until an administrator marks it handled; a handled one can be
// reopened. Changed only by TransitionContactStatusAction.
enum ContactStatusEnum: string
{
    use EnumTrait;

    case open = 'open';
    case handled = 'handled';

    public function label(): string
    {
        return match ($this) {
            self::open => 'Open',
            self::handled => 'Handled',
        };
    }
}
