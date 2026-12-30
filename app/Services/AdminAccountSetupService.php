<?php

namespace App\Services;

use App\Actions\AccountSetup\CreateInvitedAccountAction;
use App\Actions\AccountSetup\LinkGuardianDirectlyAction;
use App\Actions\AccountSetup\RecordAccountSetupEventAction;
use App\Actions\AccountSetup\SendAccountInviteAction;
use App\Actions\EnsureIsSuperAdminAction;
use App\DTOs\AdminAccountSetupDTO;
use App\Enums\AdminAccountSetupEventActionEnum as Event;
use App\Exceptions\UserException;
use App\Models\Guardianship;
use App\Models\User;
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
