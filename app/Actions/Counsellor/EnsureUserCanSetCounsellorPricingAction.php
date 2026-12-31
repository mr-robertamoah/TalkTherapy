<?php

namespace App\Actions\Counsellor;

use App\Actions\Action;
use App\DTOs\CounsellorPricingDTO;
use App\Exceptions\CounsellorException;
use App\Support\AdminAuthority;

class EnsureUserCanSetCounsellorPricingAction extends Action
{
    // Self-service only, plus a platform-admin bypass -- mirrors the codebase's established
    // Action-based (not Policy-based) authorization convention. There is no org-admin path here,
    // unlike EnsureUserCanSetOrganizationMemberBillingConfigAction: pricing is the counsellor's
    // own, unilateral, informational number, not something an organization sets on their behalf.
    public function execute(CounsellorPricingDTO $dto): void
    {
        if (is_null($dto->user)) {
            throw new CounsellorException('You are not authorized to set this pricing.', 403);
        }

        // SCRUM-587: the counsellor themselves first; then an administrator, never on a counsellor caring for them or a
        // ward (refused with its own message).
        if ($dto->user->counsellor?->id === $dto->counsellor->id) {
            return;
        }

        AdminAuthority::refuseIfCaredForBy($dto->user, $dto->counsellor);

        if (! AdminAuthority::overCounsellor($dto->user, $dto->counsellor)) {
            throw new CounsellorException('You are not authorized to set this pricing.', 403);
        }
    }
}
