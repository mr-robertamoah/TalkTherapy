<?php

namespace App\Actions\AccountSetup;

use App\Actions\Action;
use App\Enums\AdminAccountSetupEventActionEnum;
use App\Models\AdminAccountSetupEvent;
use App\Models\User;

// SCRUM-574 (SCRUM-573): one row of the account-setup log for each thing a super administrator does through the
// account-setup tools -- who, what, to whom, why, from where. Called inside the change's own transaction, so a change
// that is rolled back leaves no row and a row never outlives its change.
class RecordAccountSetupEventAction extends Action
{
    /**
     * @param  array{related_user_id?: ?int, counsellor_id?: ?int, guardianship_id?: ?int, reason?: ?string, old_dob?: mixed, new_dob?: mixed}  $details
     */
    public function execute(User $admin, AdminAccountSetupEventActionEnum $action, User $subject, array $details = []): AdminAccountSetupEvent
    {
        return AdminAccountSetupEvent::create([
            ...array_intersect_key($details, array_flip(['related_user_id', 'counsellor_id', 'guardianship_id', 'reason', 'old_dob', 'new_dob'])),
            'admin_user_id' => $admin->id,
            'action' => $action,
            'subject_user_id' => $subject->id,
            'ip' => request()?->ip(),
            'user_agent' => ($agent = request()?->userAgent()) ? mb_substr($agent, 0, 255) : null,
        ]);
    }
}
