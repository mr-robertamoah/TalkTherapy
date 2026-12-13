<?php

namespace App\Actions\Organization;

use App\Actions\Action;
use App\Enums\OrganizationCounsellorSourceEnum;
use App\Enums\OrganizationCounsellorStatusEnum;
use App\Enums\RequestTypeEnum;
use App\Models\Counsellor;
use App\Models\OrganizationCounsellor;
use App\Models\Request;
use Illuminate\Database\UniqueConstraintViolationException;

class CreateOrganizationCounsellorAffiliationAction extends Action
{
    // Called from RespondToOrganizationCounsellorRequestAction once a request has already
    // transitioned to accepted -- the resulting row starts `pending`; TT-6.4b (SCRUM-122)
    // transitions it to `active` once compensation terms are agreed.
    //
    // If a row for this (organization, counsellor) pair already exists, it is left as it is --
    // unless it has ended (SCRUM-519, which introduced ending one): a new invitation or application
    // accepted is the deliberate way back, so the row returns to `pending` and new compensation
    // terms must be agreed before it is active again (OrganizationCounsellor::reaffiliate()).
    public function execute(Request $request): OrganizationCounsellor
    {
        $organization = $request->for;
        $counsellor = $request->from instanceof Counsellor ? $request->from : $request->to;

        EnsureCounsellorIsPlatformVerifiedAction::new()->execute($counsellor);

        $source = $request->type === RequestTypeEnum::organizationCounsellorApplication->value
            ? OrganizationCounsellorSourceEnum::applied->value
            : OrganizationCounsellorSourceEnum::invited->value;

        $existing = OrganizationCounsellor::query()
            ->where('organization_id', $organization->id)
            ->where('counsellor_id', $counsellor->id)
            ->first();

        if ($existing) {
            if ($existing->isEnded()) {
                $existing->reaffiliate($source);
            }

            return $existing;
        }

        // Mirrors RespondToGuardianshipRequestAction::createGuardianshipIfMissing() -- the
        // existence check above isn't atomic with this insert, so two concurrently-accepted
        // requests for the same pair (e.g. an invite and an application both accepted at once)
        // can both pass the check; the loser degrades to re-fetching the winner's row instead
        // of surfacing an uncaught constraint-violation error.
        try {
            return OrganizationCounsellor::query()->create([
                'organization_id' => $organization->id,
                'counsellor_id' => $counsellor->id,
                'status' => OrganizationCounsellorStatusEnum::pending->value,
                'source' => $source,
            ]);
        } catch (UniqueConstraintViolationException) {
            return OrganizationCounsellor::query()
                ->where('organization_id', $organization->id)
                ->where('counsellor_id', $counsellor->id)
                ->first();
        }
    }
}
