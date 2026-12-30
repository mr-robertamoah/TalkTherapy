<?php

namespace App\Support;

// SCRUM-579: the one support address (config/support.php), falling back to the default from-address when it isn't set or
// isn't a valid address. If the from-address is unset too it is '' (the production checklist requires
// MAIL_FROM_ADDRESS). The same check as SafetyFlag::fallbackMailbox(), kept apart from it (see the config's comment).
final class SupportEmail
{
    public static function address(): string
    {
        $address = config('support.email');

        return is_string($address) && filter_var($address, FILTER_VALIDATE_EMAIL) ? $address : (string) config('mail.from.address');
    }
}
