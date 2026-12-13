<?php

namespace App\Actions\Organization;

use App\Actions\Action;
use App\DTOs\EndOrganizationAffiliationDTO;
use App\Enums\RequestStatusEnum;
use App\Enums\RequestTypeEnum;
use App\Exceptions\OrganizationException;
use App\Models\OrganizationCounsellor;
use App\Models\Request;
use App\Notifications\OrganizationCounsellorAffiliationEndedNotification;
use Illuminate\Support\Facades\DB;

// SCRUM-519: an owner or admin ends a counsellor's affiliation (pending or active). From then on the organisation no
// longer covers that counsellor's work: coverage reads an ACTIVE affiliation only, so its members' sessions with them
// are no longer on its retainer or its card. Earnings and invoice lines already made stay. A compensation negotiation
// still waiting closes as moot (accepting it would fail anyway -- RespondToOrganizationCounsellorCompensationRequestAction),
// as DeleteCounsellorAction closes a deleted counsellor's. The counsellor is told.
class EndOrganizationCounsellorAffiliationAction extends Action
{
    public function execute(EndOrganizationAffiliationDTO $dto): OrganizationCounsellor
    {
        $affiliation = DB::transaction(function () use ($dto) {
            $affiliation = OrganizationCounsellor::query()->lockForUpdate()->findOrFail($dto->organizationCounsellor->id);

            if ($affiliation->isEnded()) {
                throw new OrganizationException('This affiliation has already ended.', 422);
            }

            $affiliation->end($dto->user, $dto->reason);

            Request::query()
                ->whereType(RequestTypeEnum::organizationCounsellorCompensationChange->value)
                ->wherePending()
                ->whereFor($affiliation)
                ->update(['status' => RequestStatusEnum::inconsequencial->value, 'responded_at' => now()]);

            return $affiliation;
        });

        $affiliation->load(['organization', 'counsellor.user', 'counsellor.avatarFile', 'latestCompensation', 'pendingCompensationRequest']);

        $affiliation->counsellor?->notify(new OrganizationCounsellorAffiliationEndedNotification($affiliation->organization, $dto->reason));

        return $affiliation;
    }
}
