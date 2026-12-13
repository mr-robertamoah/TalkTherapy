<?php

namespace App\Enums;

use App\Traits\EnumTrait;

// SCRUM-516 follow-up: what Enter does in the chat message box, a per-user setting (users.settings.chat_enter).
// "send" (Enter sends, Shift+Enter adds a new line) is the default, for anyone who never chose.
enum ChatEnterKeyEnum: string
{
    use EnumTrait;

    case send = 'send';
    case newline = 'newline';

    public static function forSettings(?array $settings): self
    {
        $value = $settings['chat_enter'] ?? null;

        return (is_string($value) ? self::tryFrom($value) : null) ?? self::send;
    }
}
