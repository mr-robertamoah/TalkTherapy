<?php

namespace App\Actions\AccountSetup;

use App\Actions\Action;
use App\Exceptions\UserException;
use App\Models\User;
use App\Notifications\AccountInviteNotification;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Support\Facades\Password;

// SCRUM-574 (SCRUM-573): emails an account a super administrator created a link to set its own password (the `invites`
// broker, config/auth.php: 7 days). A new link replaces any earlier one. The administrator never sees the token -- it
// only travels in the (encrypted, queued) email.
class SendAccountInviteAction extends Action
{
    public const BROKER = 'invites';

    public const NOT_PENDING = 'This account is already set up, so there is no invite to send.';

    public const TOO_SOON = 'An invite was sent to this account a moment ago. Please wait a minute before sending another.';

    /**
     * @throws UserException
     */
    public function execute(User $user): void
    {
        if (! $user->awaitingInvite()) {
            throw new UserException(self::NOT_PENDING, 422);
        }

        $broker = self::broker();

        // The broker's own throttle (60 seconds), on top of the route's.
        if ($broker->getRepository()->recentlyCreatedToken($user)) {
            throw new UserException(self::TOO_SOON, 429);
        }

        $user->notify(new AccountInviteNotification($broker->createToken($user)));
    }

    // How long a link works, from the broker's configuration (config/auth.php).
    public static function expiryMinutes(): int
    {
        return (int) config('auth.passwords.'.self::BROKER.'.expire');
    }

    // In whole days -- 0 when it is under a day.
    public static function expiryDays(): int
    {
        return intdiv(self::expiryMinutes(), 60 * 24);
    }

    public static function broker(): PasswordBroker
    {
        return Password::broker(self::BROKER);
    }
}
