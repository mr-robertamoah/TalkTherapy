<?php

namespace App\Actions\GroupTherapy;

use App\Actions\Action;
use App\Actions\Transaction\EnsureOrganizationCanPayForModelAction;
use App\DTOs\TransactionDTO;
use App\Enums\OrganizationMemberStatusEnum;
use App\Enums\SessionTypeEnum;
use App\Enums\TherapyPaymentTypeEnum;
use App\Exceptions\TransactionException;
use App\Models\GroupTherapy;
use App\Models\OrganizationMember;
use App\Models\Session;
use App\Models\User;
use App\Support\GroupPlaceCover;
use App\Support\OrganizationsFeature;
use App\Support\SimulatedPayments;
use Illuminate\Support\Collection;

// SCRUM-595: the organisations a member can have pay for their place in a group, pay-per-use -- what the group page
// offers as "Paid by your organisation". The rule itself is EnsureOrganizationCanPayForModelAction's (the gate every
// organisation charge goes through), asked for each of the member's active memberships, so the offer and the charge
// can't disagree; plus a card on file for the kind of charge this group takes (ChargeOrganizationForModelAction picks
// the card the same way). Nothing is offered while the group has no counsellor to share the payment
// (EnsureCanInitiateChargeAction refuses it then). SCRUM-616: a retainer never covers a group place, so this is the only
// way an organisation pays for one.
//
// SCRUM-616: for a group paid per session the offer is worked out per session, at that session's price (an in-person
// session may cost more than the organisation's cap while an online one doesn't) -- bySessionType(): a session's price
// depends only on its type (GetPayableAmountAction), so the page gets one answer per type and picks by the session's.
class GetOrganizationsPayingForGroupPlaceAction extends Action
{
    // $session: the session being paid for, when the group is paid per session -- its price is the one checked.
    /** @return Collection<int, array{id: int, name: string}> */
    public function execute(GroupTherapy $group, ?User $user, ?Session $session = null): Collection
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
            ->filter(function ($organization) use ($group, $user, $simulated, $session) {
                if (! $organization || ! $organization->paymentInstrumentFor($simulated)) {
                    return false;
                }

                try {
                    EnsureOrganizationCanPayForModelAction::new()->execute(TransactionDTO::new()->fromArray([
                        'user' => $user,
                        'for' => $session ?? $group,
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
    // $session as execute()'s.
    public function refusalToTell(GroupTherapy $group, User $user, ?Session $session = null): ?string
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
            // SCRUM-616 (decision A): a retainer's group setting and cap mean per use too.
            ->map(fn (OrganizationMember $member) => $member->currentBillingConfig())
            ->filter()
            ->map(fn ($config) => GroupPlaceCover::refusal($group, $user, $config, $session))
            ->first(fn (?string $reason) => in_array($reason, GroupPlaceCover::TOLD, true));
    }

    // SCRUM-616: for a group paid per session, the offer for a session of each type -- [type => ['payers' => [...],
    // 'refusal' => ?string]], refusal only when no organisation pays (as the group page's organizationCoverRefusal). Each
    // type is priced through an unsaved session of that type on this group (never stored), so the one rule --
    // EnsureOrganizationCanPayForModelAction, GroupPlaceCover -- prices it exactly as the charge for a real one will.
    /** @return array<string, array{payers: Collection, refusal: ?string}> */
    public function bySessionType(GroupTherapy $group, User $user): array
    {
        // IN_PERSON only when the group allows in-person sessions and prices them separately (review) -- otherwise an in-person
        // session costs the online price and the page uses the group's own answer.
        $separateInPerson = $group->allow_in_person && (string) data_get($group->payment_data, 'inPersonAmount', '') !== '';

        return collect(SessionTypeEnum::cases())
            ->reject(fn (SessionTypeEnum $type) => $type === SessionTypeEnum::in_person && ! $separateInPerson)
            ->mapWithKeys(function (SessionTypeEnum $type) use ($group, $user) {
                $session = (new Session)->forceFill([
                    'for_type' => GroupTherapy::class, 'for_id' => $group->id,
                    'type' => $type->value, 'payment_type' => TherapyPaymentTypeEnum::paid->value,
                ])
                    ->setRelation('for', $group);
                $payers = $this->execute($group, $user, $session);

                return [$type->value => [
                    'payers' => $payers->values(),
                    'refusal' => $payers->isEmpty() ? $this->refusalToTell($group, $user, $session) : null,
                ]];
            })
            ->all();
    }
}
