<?php

namespace App\Actions\AccountSetup;

use App\Actions\Action;
use App\Actions\Guardianship\CreateGuardianshipAction;
use App\Actions\Guardianship\EnsureCanHaveNewGuardianAction;
use App\Actions\Request\SupersedePendingDobChangeRequestsAction;
use App\Actions\User\ApplyVerifiedDobAction;
use App\Enums\AdminAccountSetupEventActionEnum;
use App\Enums\SuspensionScopeEnum;
use App\Exceptions\AdminInvolvedException;
use App\Exceptions\UserException;
use App\Models\Guardianship;
use App\Models\Suspension;
use App\Models\User;
use App\Notifications\GuardianLinkedByAdminNotification;
use App\Notifications\GuardianshipEstablishedNotification;
use App\Support\AdminInvolvement;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

// SCRUM-577 (SCRUM-573 M4): a super administrator links a guardian to a child directly -- no request to accept. Either
// party is an existing account (picked) or a new one made here (CreateInvitedAccountAction, emailed an invite); a child's
// account is made ONLY here, so a minor made by an administrator never exists without a guardian. In one transaction:
//  1. the parties, each checked again here (the picker's filters are only a convenience): the guardian an adult, not an
//     administrator, not suspended, not closed -- the admin-path rule. Unlike a request or a link
//     (EnsureUserCanBeGuardianAction), an unconfirmed email is allowed: someone who hasn't used their invite yet can be
//     linked (the user's decision; the form warns). The child: not an administrator, not suspended, not closed, and not
//     18 or over by a date of birth already on their account (an adult is never made a minor through this tool). A
//     child with NO date of birth on their account is only taken with the administrator's explicit confirmation that
//     they are under 18 (confirmNoDobIsMinor), and a date of birth that was already verified is only replaced by a
//     different one with replaceVerifiedDob -- both safeguarding checks, and both noted in the log row's reason;
//  2. the date of birth the administrator entered, saved as verified (ApplyVerifiedDobAction, which also corrects the
//     minor snapshots), and any pending date of birth change or age verification request closed as superseded;
//  3. the guardianship (CreateGuardianshipAction, under the child's lock, with the guardian and age re-checked there --
//     a child paused for having no guardian is resumed by its around(), told once);
//  4. one guardian_linked row in the account-setup log (with the date of birth before and after), and the invites.
// Once it commits, the child is told they have a guardian and the guardian(s) that it was done by the administration --
// never the administrator's reason. Anything refused rolls all of it back, the new accounts included.
class LinkGuardianDirectlyAction extends Action
{
    public const NOT_FOUND = 'That account could not be found.';

    public const SELF = 'You can\'t link yourself as a guardian or as a child.';

    public const SAME_PERSON = 'The guardian and the child must be different people.';

    public const GUARDIAN_ADMIN = 'An administrator can\'t be linked as a guardian.';

    public const GUARDIAN_NOT_ADULT = 'A guardian must be 18 or over.';

    public const GUARDIAN_SUSPENDED = 'This person\'s account is suspended, so they can\'t be linked as a guardian.';

    public const WARD_ADMIN = 'An administrator can\'t be linked as a child.';

    public const WARD_ADULT = 'This person is 18 or over by the date of birth on their account, so they can\'t be given a guardian here.';

    public const WARD_SUSPENDED = 'This child\'s account is suspended, so a guardian can\'t be linked now.';

    public const CONFIRM_NO_DOB = 'This account has no date of birth. Confirm that this person is under 18 to link them.';

    public const CONFIRM_REPLACE_VERIFIED = 'This account\'s date of birth was already verified. Confirm that you are replacing it to link them.';

    public const DUPLICATE = 'This person is already a guardian of this child.';

    // What the log row's reason starts with when a safeguarding confirmation was given (the table has no column for it;
    // append-only, so it isn't altered for this).
    public const NOTE_NO_DOB = '[Confirmed under 18: the account had no date of birth.] ';

    public const NOTE_REPLACED_VERIFIED = '[Replaced a date of birth that was already verified.] ';

    /**
     * @param  array{minor: array, guardian: array, minorDob: string, reason: string, confirmNoDobIsMinor?: bool, replaceVerifiedDob?: bool}  $values  validated (AdminLinkGuardianRequest::values())
     */
    public function execute(User $admin, array $values): Guardianship
    {
        return DB::transaction(function () use ($admin, $values) {
            $newGuardian = $values['guardian']['mode'] === 'new';
            $newWard = $values['minor']['mode'] === 'new';

            $guardian = $newGuardian
                ? $this->createAccount('guardian', $values['guardian'])
                : $this->existingGuardian($admin, (int) $values['guardian']['id']);

            if (! $newGuardian) {
                $this->ensureGuardianEligible($guardian);
            }

            $ward = $newWard
                ? $this->createAccount('minor', [...$values['minor'], 'dob' => null, 'country' => null])
                : $this->existingWard($admin, (int) $values['minor']['id'], $guardian);

            $notes = $newWard ? '' : $this->ensureDobChangeConfirmed($ward, $values);
            $oldDob = $ward->dob?->toDateString();

            ApplyVerifiedDobAction::new()->execute($ward, $values['minorDob'], verified: true);

            if (! $newWard) {
                SupersedePendingDobChangeRequestsAction::new()->execute($ward, byAdministration: true);
            }

            $guardianship = CreateGuardianshipAction::new()->execute($guardian, $ward, function () use ($ward, $guardian) {
                EnsureCanHaveNewGuardianAction::new()->execute($ward->refresh());
                $this->ensureGuardianEligible(User::query()->whereKey($guardian->id)->sharedLock()->first() ?? throw new UserException(self::NOT_FOUND, 422), lock: true);
            });

            if (! $guardianship) {
                throw new UserException(self::DUPLICATE, 422);
            }

            RecordAccountSetupEventAction::new()->execute($admin, AdminAccountSetupEventActionEnum::guardianLinked, $ward, [
                'related_user_id' => $guardian->id,
                'guardianship_id' => $guardianship->id,
                'reason' => $notes.$values['reason'],
                'old_dob' => $oldDob,
                'new_dob' => $values['minorDob'],
            ]);

            if ($newGuardian) {
                SendAccountInviteAction::new()->execute($guardian);
            }

            if ($newWard) {
                SendAccountInviteAction::new()->execute($ward);
            }

            DB::afterCommit(fn () => $this->notify($guardianship));

            return $guardianship;
        });
    }

    // A clash at insert (a race with another account taking the email or username) as the form's own field error.
    private function createAccount(string $party, array $values): User
    {
        try {
            return CreateInvitedAccountAction::new()->execute($values);
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(collect($e->errors())->mapWithKeys(fn ($messages, $field) => ["{$party}.{$field}" => $messages])->all());
        }
    }

    // The two safeguarding confirmations an existing child may need (see the class comment); returns the log row's note.
    // A missing one is that field's error, so the form shows it beside its checkbox (the browser can't know whether a
    // verified date differs from the one entered, so it only asks for the tick when the server says so).
    private function ensureDobChangeConfirmed(User $ward, array $values): string
    {
        if (! $ward->dob) {
            if (! ($values['confirmNoDobIsMinor'] ?? false)) {
                throw ValidationException::withMessages(['confirmNoDobIsMinor' => self::CONFIRM_NO_DOB]);
            }

            return self::NOTE_NO_DOB;
        }

        if ($ward->dob_verified_at && $ward->dob->toDateString() !== $values['minorDob']) {
            if (! ($values['replaceVerifiedDob'] ?? false)) {
                throw ValidationException::withMessages(['replaceVerifiedDob' => self::CONFIRM_REPLACE_VERIFIED]);
            }

            return self::NOTE_REPLACED_VERIFIED;
        }

        return '';
    }

    // The child is told who their guardian is now; the new guardian, and every other guardian of theirs who counts, that
    // the administration made the link.
    private function notify(Guardianship $guardianship): void
    {
        $guardian = User::query()->find($guardianship->guardian_id);
        $ward = User::query()->find($guardianship->ward_id);

        if (! $guardian || ! $ward) {
            return;
        }

        $ward->notify(new GuardianshipEstablishedNotification($guardian, byAdministration: true));
        $guardian->notify(new GuardianLinkedByAdminNotification($ward, $guardian, GuardianLinkedByAdminNotification::YOU));

        $ward->activeGuardianships([$guardian->id])->with('guardian')->get()
            ->each(fn (Guardianship $other) => $other->guardian?->notify(new GuardianLinkedByAdminNotification($ward, $guardian, GuardianLinkedByAdminNotification::ANOTHER)));
    }

    private function existingGuardian(User $admin, int $id): User
    {
        $guardian = User::query()->find($id);

        if (! $guardian) {
            throw new UserException(self::NOT_FOUND, 422);
        }

        if ($guardian->is($admin)) {
            throw new UserException(self::SELF, 422);
        }

        return $guardian;
    }

    // The admin-path guardian rule (see the class comment): adult, not an administrator, not suspended. Closed accounts
    // are soft-deleted, so never found. $lock: the suspension read is a locking (shared) read, as Guardianship::active()
    // does -- the re-check under the child's lock (CreateGuardianshipAction).
    private function ensureGuardianEligible(User $guardian, bool $lock = false): void
    {
        $suspended = $lock
            ? Suspension::query()->where('user_id', $guardian->id)->active()->covering(SuspensionScopeEnum::account)->sharedLock()->exists()
            : $guardian->isAccountSuspended();

        match (true) {
            $guardian->isAdmin() => throw new UserException(self::GUARDIAN_ADMIN, 422),
            ! $guardian->isAdult() => throw new UserException(self::GUARDIAN_NOT_ADULT, 422),
            $suspended => throw new UserException(self::GUARDIAN_SUSPENDED, 422),
            default => null,
        };
    }

    // Locked first (the guardianship's lock order: the child's row, then reads of the guardians'), then checked.
    private function existingWard(User $admin, int $id, User $guardian): User
    {
        $ward = User::query()->whereKey($id)->lockForUpdate()->first();

        match (true) {
            ! $ward => throw new UserException(self::NOT_FOUND, 422),
            $ward->is($admin) => throw new UserException(self::SELF, 422),
            // SCRUM-587 (M3 review, L3): never a child already in their care -- another administrator links their guardians.
            in_array((int) $ward->id, AdminInvolvement::people($admin), true) => throw AdminInvolvedException::person(),
            $ward->is($guardian) => throw new UserException(self::SAME_PERSON, 422),
            $ward->isAdmin() => throw new UserException(self::WARD_ADMIN, 422),
            $ward->isAdult() => throw new UserException(self::WARD_ADULT, 422),
            $ward->isAccountSuspended() => throw new UserException(self::WARD_SUSPENDED, 422),
            default => null,
        };

        return $ward;
    }
}
