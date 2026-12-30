<?php

namespace App\Actions\AccountSetup;

use App\Actions\Action;
use App\Actions\Counsellor\CreateCounsellorAction;
use App\Actions\Counsellor\EnsureUserCanBecomeCounsellorAction;
use App\DTOs\CreateCounsellorDTO;
use App\Enums\AdminAccountSetupEventActionEnum;
use App\Exceptions\UserException;
use App\Models\Counsellor;
use App\Models\User;

// SCRUM-576 (SCRUM-573 M3): super administrator $admin makes $personId a counsellor and verifies them in one go ("Add
// counsellor"). Inside the caller's transaction: the person's row is locked (two submissions can't make two profiles),
// checked (EnsureCanSetUpCounsellorAction, then the usual EnsureUserCanBecomeCounsellorAction), given a profile the
// usual way (CreateCounsellorAction) with the profession and phone chosen, logged, and verified directly
// (VerifyCounsellorDirectlyAction, which logs the verification too).
class MakeCounsellorAction extends Action
{
    /**
     * @param  array{professionId: int, phone: ?string, reason: string}  $values  validated (AdminAddCounsellorRequest)
     *
     * @throws UserException
     */
    public function execute(User $admin, int $personId, array $values): Counsellor
    {
        $person = EnsureCanSetUpCounsellorAction::new()->execute(
            $admin,
            User::withTrashed()->lockForUpdate()->find($personId),
            newProfile: true,
        );

        $dto = CreateCounsellorDTO::new()->fromArray(['user' => $admin, 'potentialCounsellor' => $person]);
        EnsureUserCanBecomeCounsellorAction::new()->execute($dto);

        // Two writes on purpose: CreateCounsellorAction stays the one way a profile is made (it fills only the DTO's
        // name and about), and the profession and phone go on after, in the same transaction, so a failure leaves neither.
        $counsellor = CreateCounsellorAction::new()->execute($dto);
        $counsellor->update(['profession_id' => $values['professionId'], 'phone' => $values['phone']]);

        RecordAccountSetupEventAction::new()->execute($admin, AdminAccountSetupEventActionEnum::counsellorCreated, $person, [
            'counsellor_id' => $counsellor->id,
            'reason' => $values['reason'],
        ]);

        return VerifyCounsellorDirectlyAction::new()->execute($admin, $counsellor, $values['reason']);
    }
}
