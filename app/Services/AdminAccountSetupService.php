<?php

namespace App\Services;

use App\Actions\AccountSetup\CreateInvitedAccountAction;
use App\Actions\AccountSetup\EnsureCanSetUpCounsellorAction;
use App\Actions\AccountSetup\LinkGuardianDirectlyAction;
use App\Actions\AccountSetup\MakeCounsellorAction;
use App\Actions\AccountSetup\RecordAccountSetupEventAction;
use App\Actions\AccountSetup\SendAccountInviteAction;
use App\Actions\AccountSetup\VerifyCounsellorDirectlyAction;
use App\Actions\EnsureIsSuperAdminAction;
use App\DTOs\AdminAccountSetupDTO;
use App\Enums\AdminAccountSetupEventActionEnum as Event;
use App\Exceptions\UserException;
use App\Models\Counsellor;
use App\Models\Guardianship;
use App\Models\User;
use App\Notifications\CounsellorRevocationLiftedAdminNotification;
use App\Notifications\CounsellorVerifiedByAdminNotification;
use App\Support\BestEffort;
use Illuminate\Support\Facades\DB;

// SCRUM-573: a super administrator setting up accounts for people -- on a server with no demo data, the way test
// parties are made (SCRUM-574: creating an adult's account and sending its invite again; counsellors and guardians
// follow in later milestones). Super administrators only (the Form Requests refuse first; checked again here). Every
// change writes its account-setup log row in the same transaction; the invite email goes once it commits.
class AdminAccountSetupService extends Service
{
    public const NOT_ALLOWED = 'Only a super administrator can set up accounts for people.';

    public const NOT_FOUND = 'That account could not be found.';

    /**
     * @param  array{firstName: string, lastName: string, email: string, username: ?string, dob: string, country: ?string}  $values
     */
    public function createUser(AdminAccountSetupDTO $dto, array $values): User
    {
        $this->ensureCanManage($dto);

        return DB::transaction(function () use ($dto, $values) {
            $user = CreateInvitedAccountAction::new()->execute($values);

            RecordAccountSetupEventAction::new()->execute($dto->user, Event::userCreated, $user, ['new_dob' => $values['dob']]);
            SendAccountInviteAction::new()->execute($user);

            return $user;
        });
    }

    public function resendInvite(AdminAccountSetupDTO $dto): User
    {
        $this->ensureCanManage($dto);

        return DB::transaction(function () use ($dto) {
            $user = $dto->subjectUserId ? User::query()->lockForUpdate()->find($dto->subjectUserId) : null;

            if (! $user || $user->is($dto->user)) {
                throw new UserException(self::NOT_FOUND, 404);
            }

            SendAccountInviteAction::new()->execute($user);
            RecordAccountSetupEventAction::new()->execute($dto->user, Event::inviteResent, $user);

            return $user;
        });
    }

    // ---- SCRUM-576 (SCRUM-573 M3): counsellors ----------------------------------------------------------------------

    /**
     * "Add counsellor": an existing person ($userId) or a new one ($newPerson, the "Create user" values: their account
     * and invite as createUser()), made a counsellor and verified directly, all in one transaction. The new counsellor
     * is told once it commits (never the reason).
     *
     * @param  array{firstName: string, lastName: string, email: string, username: ?string, dob: string, country: ?string}|null  $newPerson
     * @param  array{professionId: int, phone: ?string, reason: string}  $values
     */
    public function addCounsellor(AdminAccountSetupDTO $dto, ?array $newPerson, ?int $userId, array $values): Counsellor
    {
        $this->ensureCanManage($dto);

        $counsellor = DB::transaction(function () use ($dto, $newPerson, $userId, $values) {
            if ($newPerson) {
                $userId = $this->createUser($dto, $newPerson)->id;
            }

            return MakeCounsellorAction::new()->execute($dto->user, (int) $userId, $values);
        });

        $this->tellVerified($counsellor, newProfile: true);

        return $counsellor;
    }

    // "Verify now": a counsellor who isn't currently verified (never, ended or revoked), verified directly. A
    // verification request of theirs still waiting is closed as superseded. A revoked one only with $liftRevocation
    // (user decision A), and whoever revoked it is told once this commits.
    public function verifyCounsellor(AdminAccountSetupDTO $dto, int $counsellorId, string $reason, bool $liftRevocation = false): Counsellor
    {
        $this->ensureCanManage($dto);

        $action = VerifyCounsellorDirectlyAction::new();

        $counsellor = DB::transaction(function () use ($dto, $counsellorId, $reason, $liftRevocation, $action) {
            $counsellor = Counsellor::query()->find($counsellorId);

            if (! $counsellor) {
                throw new UserException(EnsureCanSetUpCounsellorAction::NOT_FOUND, 404);
            }

            // Their account locked first, as "Add counsellor" does (account, then requests, then the counsellor).
            EnsureCanSetUpCounsellorAction::new()->execute(
                $dto->user,
                User::withTrashed()->lockForUpdate()->find($counsellor->user_id),
                newProfile: false,
            );

            return $action->execute($dto->user, $counsellor, $reason, $liftRevocation);
        });

        $this->tellVerified($counsellor, newProfile: false);
        $this->tellRevoker($counsellor, $action->liftedRevocation?->actor, $dto->user);

        return $counsellor;
    }

    // The administrator who revoked it, while still one and not the one lifting it. After the commit, best effort.
    private function tellRevoker(Counsellor $counsellor, ?User $revoker, User $lifter): void
    {
        if (! $revoker || $revoker->is($lifter) || ! $revoker->isAdmin()) {
            return;
        }

        BestEffort::attempt(fn () => $revoker->notify(new CounsellorRevocationLiftedAdminNotification($counsellor)), 'counsellor-revocation-lifted-admin', ['counsellor' => $counsellor->id]);
    }

    // After the commit; never undoes the verification.
    private function tellVerified(Counsellor $counsellor, bool $newProfile): void
    {
        $expiresAt = $counsellor->verification_expires_at;

        BestEffort::attempt(fn () => $counsellor->user->notify(new CounsellorVerifiedByAdminNotification($expiresAt, $newProfile)), 'counsellor-verified-by-admin', ['counsellor' => $counsellor->id]);
    }

    // ---- end SCRUM-576 ------------------------------------------------------------------------------------------------

    // ---- SCRUM-577 (SCRUM-573 M4): link a guardian to a child directly --------------------------------------------
    /**
     * @param  array{minor: array, guardian: array, minorDob: string, reason: string}  $values  AdminLinkGuardianRequest::values()
     */
    public function linkGuardian(AdminAccountSetupDTO $dto, array $values): Guardianship
    {
        $this->ensureCanManage($dto);

        return LinkGuardianDirectlyAction::new()->execute($dto->user, $values);
    }
    // ---- end SCRUM-577 ------------------------------------------------------------------------------------------------

    private function ensureCanManage(AdminAccountSetupDTO $dto): void
    {
        EnsureIsSuperAdminAction::new()->execute($dto, self::NOT_ALLOWED, 403);
    }
}
