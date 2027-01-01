<?php

namespace App\Actions\Request;

use App\Actions\Action;
use App\Enums\RequestStatusEnum;
use App\Models\Counsellor;
use App\Models\Request;

// SCRUM-576 (SCRUM-573 M3): a super administrator verified $counsellor directly (VerifyCounsellorDirectlyAction), so a
// verification request of theirs still waiting is moot -- closed as `superseded` (as SupersedePendingDobChangeRequests
// does for a date of birth), never `rejected` (nothing in it was judged). Called inside the caller's transaction,
// before the counsellor is locked: requests first, then the counsellor, the order accepting one takes
// (RespondToCounsellorVerificationRequestAction, then ApplyCounsellorVerificationAction), so the two can't deadlock --
// and an administrator answering one at the same moment either waits here or finds it already closed. Saved one by
// one: the Request saved hook clears the admin counts. The counsellor isn't told separately: they are told they're
// verified (CounsellorVerifiedByAdminNotification).
class SupersedePendingCounsellorVerificationRequestsAction extends Action
{
    public const REASON = 'Closed because an administrator verified you directly.';

    public function execute(Counsellor $counsellor): int
    {
        return Request::query()
            ->wherePendingCounsellorVerificationFrom($counsellor)
            ->lockForUpdate()
            ->get()
            ->each(function (Request $request): void {
                $request->forceFill([
                    'status' => RequestStatusEnum::superseded->value,
                    'data' => [...($request->data ?? []), 'reason' => self::REASON],
                ])->save();
            })
            ->count();
    }
}
