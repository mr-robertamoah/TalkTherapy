<?php

namespace App\Actions\AccountSetup;

use App\Actions\Action;
use App\Exceptions\UserException;
use App\Models\Counsellor;
use App\Models\User;

// SCRUM-576 (SCRUM-573 M3): whether $person may be made a verified counsellor ("Add counsellor", $newProfile) or have
// their counsellor profile verified directly ("Verify now") by super administrator $admin. Checked on the server
// whatever the people picker showed (its filters are only a convenience -- SearchPeopleForSetupAction's
// counsellor_candidate role mirrors these): an adult with a date of birth, not an administrator, not $admin, not closed
// or anonymised, with no suspension of either kind in force -- and, for a new profile, never a counsellor before (a
// deleted profile still holds its row, so it is restored by its owner, not replaced).
class EnsureCanSetUpCounsellorAction extends Action
{
    public const NOT_FOUND = 'That account could not be found.';

    public const CLOSED = 'This account is closed, so it can\'t be made a counsellor.';

    public const SELF = 'You can\'t make yourself a counsellor or verify yourself.';

    public const ADMINISTRATOR = 'An administrator can\'t be made a counsellor or verified here.';

    public const NO_DOB = 'This person has no date of birth on their account. A counsellor must be 18 or over, so add one first.';

    public const MINOR = 'This person is under 18, so they can\'t be a counsellor.';

    public const SUSPENDED = 'This person is suspended, so they can\'t be made a counsellor or verified until it ends.';

    public const ALREADY_COUNSELLOR = 'This person already has a counsellor profile (or had one that was deleted). Use "Verify now" on their profile instead.';

    /**
     * @throws UserException
     */
    public function execute(User $admin, ?User $person, bool $newProfile): User
    {
        if (! $person) {
            throw new UserException(self::NOT_FOUND, 404);
        }

        $message = match (true) {
            $person->trashed() || ! is_null($person->anonymised_at) => self::CLOSED,
            $person->is($admin) => self::SELF,
            $person->isAdmin() => self::ADMINISTRATOR,
            ! $person->dob => self::NO_DOB,
            ! $person->isAdult() => self::MINOR,
            $person->isSuspendedAsCounsellor() => self::SUSPENDED,
            $newProfile && Counsellor::withTrashed()->where('user_id', $person->id)->exists() => self::ALREADY_COUNSELLOR,
            default => null,
        };

        if ($message) {
            throw new UserException($message, 422);
        }

        return $person;
    }
}
