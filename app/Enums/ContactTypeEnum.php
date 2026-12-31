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

    // SCRUM-584: a stored type's name, for a value that may not be one of the cases (an older row, a notice's data) --
    // the value itself, or $fallback when given, if it isn't. The one place the inbox, the notices and emails word it.
    public static function labelFor(?string $value, ?string $fallback = null): string
    {
        return self::tryFrom((string) $value)?->label() ?? $fallback ?? (string) $value;
    }

    // SCRUM-583: the form's choices, in the order it lists them, each with its name and a line on when to pick it --
    // shared with every page (HandleInertiaRequestsV2 `contactTypes`), so the form never hard-codes them.
    /** @return list<array{value: string, label: string, hint: string}> */
    public static function options(): array
    {
        return array_map(fn (self $type) => [
            'value' => $type->value,
            'label' => $type->label(),
            'hint' => __("layout.contact.type_hints.{$type->value}"),
        ], [self::general, self::help, self::suggestion, self::sponsorship]);
    }
}
