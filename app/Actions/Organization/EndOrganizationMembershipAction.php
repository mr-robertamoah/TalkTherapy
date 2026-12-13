<?php

namespace App\Actions\Organization;

use App\Actions\Action;
use App\DTOs\EndOrganizationAffiliationDTO;
use App\Exceptions\OrganizationException;
use App\Models\OrganizationMember;
use App\Notifications\OrganizationMembershipEndedNotification;
use Illuminate\Support\Facades\DB;

// SCRUM-519: an owner or admin ends a membership. From then on the organisation no longer pays for the person: every
// coverage check reads an ACTIVE membership (GetRetainerCoveringOrganizationAction, EnsureOrganizationCanPayForModelAction),
// so a retainer stops covering their sessions and the organisation's card can't be charged for them. What was
// already charged, and sessions already on a retainer invoice, stay billed -- the organisation used them. Their
// therapies carry on; paying for one is theirs again. The person is told (always: it changes who pays for their care).
class EndOrganizationMembershipAction extends Action
{
    public function execute(EndOrganizationAffiliationDTO $dto): OrganizationMember
    {
        $membership = DB::transaction(function () use ($dto) {
            $membership = OrganizationMember::query()->lockForUpdate()->findOrFail($dto->organizationMember->id);

            if ($membership->isEnded()) {
                throw new OrganizationException('This membership has already ended.', 422);
            }

            $membership->end($dto->user, $dto->reason);

            return $membership;
        });

        $membership->load(['organization', 'user', 'latestBillingConfig']);

        $membership->user?->notify(new OrganizationMembershipEndedNotification($membership->organization, $dto->reason));

        return $membership;
    }
}
