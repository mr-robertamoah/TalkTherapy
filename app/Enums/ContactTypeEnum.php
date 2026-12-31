<?php

namespace App\Enums;

use App\Traits\EnumTrait;

enum ContactTypeEnum: string
{
    use EnumTrait;

    case suggestion = 'SUGGESTION';
    case help = 'HELP';
    case general = 'GENERAL';
    case sponsorship = 'SPONSORSHIP';

    // SCRUM-580: what the type is called on screen (the stored values stay as they are).
    public function label(): string
    {
        return __("layout.contact.types.{$this->value}");
    }
}
