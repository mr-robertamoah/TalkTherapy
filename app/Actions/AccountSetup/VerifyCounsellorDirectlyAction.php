<?php

namespace App\Actions\AccountSetup;

use App\Actions\Action;
use App\Actions\Admin\GetAdminToDoCountsAction;
use App\Actions\CounsellorVerification\ApplyCounsellorVerificationAction;
use App\Actions\Request\SupersedePendingCounsellorVerificationRequestsAction;
use App\Enums\AdminAccountSetupEventActionEnum;
use App\Exceptions\UserException;
use App\Models\Counsellor;
use App\Models\CounsellorVerificationEvent;
use App\Models\User;
use App\Support\CounsellorVerification;

// SCRUM-576 (SCRUM-573 M3): super administrator $admin verifies $counsellor without a request ("Add counsellor" and
// "Verify now") -- no licences (the user's decision), with a reason kept for administrators only. Inside the caller's
// transaction: a verification request of theirs still waiting is closed as superseded (requests first, then the
// counsellor -- the lock order accepting one takes), then the normal verification (ApplyCounsellorVerificationAction:
// the usual end date, a verified/reverified event with the administrator and reason, no request) and an
// account-setup log row. A counsellor who is currently verified is refused (nothing to do; renewing is their request).
// User decision A (2026-12-30): a revoked counsellor is verified only with $liftRevocation (the administrator has seen
// the revocation and ticked that they want to lift it); the event and the log row are then marked revocation_lifted,
// and $liftedRevocation holds the revocation lifted, so the caller can tell whoever revoked it once this commits.
class VerifyCounsellorDirectlyAction extends Action
{
    public const ALREADY_VERIFIED = 'This counsellor is already verified.';

    public const REVOKED = 'This counsellor\'s verification was revoked. Read why, then tick that you want to lift the revocation.';

    public const REASON = 'Give a reason of '.CounsellorVerification::REASON_MIN.' to '.CounsellorVerification::REASON_MAX.' characters. Only administrators see it.';

    public ?CounsellorVerificationEvent $liftedRevocation = null;

    /**
     * @throws UserException
     */
    public function execute(User $admin, Counsellor $counsellor, string $reason, bool $liftRevocation = false): Counsellor
    {
        // Checked again here: this action can be called on its own.
        $reason = trim($reason);
        if (! CounsellorVerification::reasonFits($reason)) {
            throw new UserException(self::REASON, 422);
        }

        SupersedePendingCounsellorVerificationRequestsAction::new()->execute($counsellor);

        $counsellor = Counsellor::query()->lockForUpdate()->find($counsellor->id);

        if (! $counsellor) {
            throw new UserException(EnsureCanSetUpCounsellorAction::NOT_FOUND, 404);
        }

        if ($counsellor->isVerified()) {
            throw new UserException(self::ALREADY_VERIFIED, 422);
        }

        $revoked = ! is_null($counsellor->verification_revoked_at);
        if ($revoked && ! $liftRevocation) {
            throw new UserException(self::REVOKED, 422);
        }

        $this->liftedRevocation = $revoked ? $counsellor->latestRevocation() : null;

        $counsellor = ApplyCounsellorVerificationAction::new()->execute($counsellor, null, $admin, $reason);

        RecordAccountSetupEventAction::new()->execute(
            $admin,
            $revoked ? AdminAccountSetupEventActionEnum::revocationLifted : AdminAccountSetupEventActionEnum::counsellorVerified,
            $counsellor->user,
            [
                'counsellor_id' => $counsellor->id,
                'reason' => $reason,
                'related_user_id' => $this->liftedRevocation?->actor_user_id,
            ],
        );

        // The renewals count (ended and revoked verifications) may no longer include them.
        GetAdminToDoCountsAction::forgetAfterCommit(['verified_counsellor' => $counsellor->id]);

        return $counsellor;
    }
}
