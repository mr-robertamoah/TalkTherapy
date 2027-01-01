<?php

namespace App\Actions\GroupTherapy;

use App\Actions\Action;
use App\Actions\Transaction\EnsureOrganizationCanPayForModelAction;
use App\DTOs\TransactionDTO;
use App\Enums\OrganizationMemberBillingModeEnum;
use App\Enums\OrganizationMemberStatusEnum;
use App\Enums\TherapyPaymentTypeEnum;
use App\Exceptions\TransactionException;
use App\Models\GroupTherapy;
use App\Models\OrganizationMember;
use App\Models\User;
use App\Support\GroupPlaceCover;
use App\Support\OrganizationsFeature;
use App\Support\SimulatedPayments;
use Illuminate\Support\Collection;

// SCRUM-595: the organisations a member can have pay for their place in a group, pay-per-use -- what the group page
// offers as "Paid by your organisation". The rule itself is EnsureOrganizationCanPayForModelAction's (the gate every
// organisation charge goes through), asked for each of the member's active memberships, so the offer and the charge
// can't disagree; plus a card on file for the kind of charge this group takes (ChargeOrganizationForModelAction picks
// the card the same way). A retainer never appears here: it covers the place without a payment. Nothing is offered while
// the group has no counsellor to share the payment (EnsureCanInitiateChargeAction refuses it then).
class GetOrganizationsPayingForGroupPlaceAction extends Action
{
    /** @return Collection<int, array{id: int, name: string}> */
    public function execute(GroupTherapy $group, ?User $user): Collection
    {
        if (! $user || ! OrganizationsFeature::enabled()
            || $group->payment_type !== TherapyPaymentTypeEnum::paid->value
            || ! $group->acceptsSponsoredMembers()
            || ! $group->isParticipant($user) || $group->isCounsellorUser($user)
            || $group->payableCounsellorsFor()->isEmpty()) {
            return collect();
        }

        $simulated = SimulatedPayments::appliesTo($group);

        return OrganizationMember::query()
            ->with('organization.paymentInstrument')
            ->where('user_id', $user->id)
            ->where('status', OrganizationMemberStatusEnum::active->value)
            ->get()
            ->map(fn (OrganizationMember $member) => $member->organization)
            ->filter(function ($organization) use ($group, $user, $simulated) {
                if (! $organization || ! $organization->paymentInstrumentFor($simulated)) {
                    return false;
                }

                try {
                    EnsureOrganizationCanPayForModelAction::new()->execute(TransactionDTO::new()->fromArray([
                        'user' => $user,
                        'for' => $group,
                        'organizationId' => $organization->id,
                        'organization' => $organization,
                    ]));
                } catch (TransactionException) {
                    return false;
                }

                return true;
            })
            ->map(fn ($organization) => ['id' => $organization->id, 'name' => $organization->name])
            ->values();
    }

    // SCRUM-595: why none of the member's pay-per-use organisations pays for their place, when one would have but for the
    // member having created the group or the organisation's group place cap (GroupPlaceCover::TOLD) -- for the page.
    public function refusalToTell(GroupTherapy $group, User $user): ?string
    {
        if (! OrganizationsFeature::enabled()) {
            return null;
        }

        return OrganizationMember::query()
            ->with(['organization', 'latestBillingConfig'])
            ->where('user_id', $user->id)
            ->where('status', OrganizationMemberStatusEnum::active->value)
            ->whereHas('organization', fn ($query) => $query->where('is_consumer', true)->whereNotNull('verified_at'))
            ->get()
            ->map(fn (OrganizationMember $member) => $member->currentBillingConfig())
            ->filter(fn ($config) => $config?->mode === OrganizationMemberBillingModeEnum::payPerUse->value)
            ->map(fn ($config) => GroupPlaceCover::refusal($group, $user, $config))
            ->first(fn (?string $reason) => in_array($reason, GroupPlaceCover::TOLD, true));
    }
}
