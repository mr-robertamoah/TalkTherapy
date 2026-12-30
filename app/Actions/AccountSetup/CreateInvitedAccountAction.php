<?php

namespace App\Actions\AccountSetup;

use App\Actions\Action;
use App\Actions\Auth\CreateAccountAction;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

// SCRUM-574 (SCRUM-573): an account a super administrator creates for someone -- no password (they set their own from
// the invite, SendAccountInviteAction) and an unverified email (the invite verifies it). Through CreateAccountAction,
// the one way an account is made, without the per-address sign-up limit (the admin route is throttled and audited).
// Registered is never fired: its verify-email message would be a second email beside the invite.
class CreateInvitedAccountAction extends Action
{
    public const EMAIL_TAKEN = 'An account with this email already exists.';

    public const USERNAME_TAKEN = 'This username is already taken.';

    // How many generated usernames are tried before giving up (each has a random suffix, so a clash is rare).
    private const ATTEMPTS = 5;

    /**
     * @param  array{firstName: string, lastName: string, email: string, username: ?string, dob: ?string, country: ?string}  $values  validated
     *                                                                                                                                (AdminCreateUserRequest; SCRUM-577: a child's, from AdminLinkGuardianRequest, has no dob -- it is
     *                                                                                                                                saved verified next, ApplyVerifiedDobAction)
     *
     * @throws ValidationException
     */
    public function execute(array $values): User
    {
        for ($attempt = 1; ; $attempt++) {
            $username = $values['username'] ?? $this->generateUsername($values['firstName'], $values['lastName']);

            try {
                return CreateAccountAction::new()->execute(null, fn () => [
                    'username' => $username,
                    'email' => $values['email'],
                    'password' => null,
                    'firstName' => $values['firstName'],
                    'lastName' => $values['lastName'],
                    'dob' => $values['dob'],
                    'country' => $values['country'],
                ], limited: false);
            } catch (UniqueConstraintViolationException $e) {
                // Taken between the form's check and the insert (a race). Which index clashed decides it: the username's
                // -- a generated one is tried again with a new suffix, a typed one is that field's "already taken"; any
                // other (the email's) is the email's.
                if (! self::isUsernameClash($e)) {
                    throw ValidationException::withMessages(['email' => self::EMAIL_TAKEN]);
                }

                if (filled($values['username']) || $attempt >= self::ATTEMPTS) {
                    throw ValidationException::withMessages(['username' => self::USERNAME_TAKEN]);
                }
            }
        }
    }

    // The users.username unique index, by name -- MySQL says "for key 'users.users_username_unique'", SQLite "UNIQUE
    // constraint failed: users.username".
    public static function isUsernameClash(UniqueConstraintViolationException $e): bool
    {
        return str_contains($e->getMessage(), 'users_username_unique') || str_contains($e->getMessage(), 'users.username');
    }

    // The name in plain lower-case letters (at most 20), an underscore and 4 random digits -- e.g. ama_mensah_4821. A
    // name with no letters A-Z ("user" instead) still gets one. Checked first, so a clash at insert is only a race.
    public function generateUsername(string $firstName, string $lastName): string
    {
        $base = Str::limit(trim(Str::slug(Str::ascii("{$firstName} {$lastName}"), '_'), '_'), 20, '') ?: 'user';
        $base = rtrim($base, '_') ?: 'user';

        do {
            $candidate = $base.'_'.random_int(1000, 9999);
        } while (User::withTrashed()->where('username', $candidate)->exists());

        return $candidate;
    }
}
