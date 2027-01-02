<?php

namespace App\Actions\Transaction;

use App\Actions\Action;
use App\DTOs\TransactionDTO;
use App\Enums\OrganizationCounsellorStatusEnum;
use App\Enums\OrganizationMemberBillingModeEnum;
use App\Exceptions\TransactionException;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\Session;
use App\Models\Therapy;
use App\Support\GroupPlaceCover;
use App\Support\OrganizationsFeature;

class EnsureOrganizationCanPayForModelAction extends Action
{
    // Deliberately ONE generic message for "not eligible via this org" -- mirrors
    // EnsureOrganizationCanReceiveMemberApplicationsAction's own anti-enumeration convention: a
    // wrong/nonexistent organizationId, a member not affiliated with it, an org that isn't
    // verified, or a counsellor it doesn't cover must all be indistinguishable, otherwise this
    // check becomes an oracle for probing arbitrary organizationId values against a real
    // member/counsellor pair.
    private const NOT_ELIGIBLE_MESSAGE = 'You are not authorised to pay for this through this organisation.';

    // SCRUM-48 (TT-7.3a): the org-as-payer checks. A no-op for personal-pay (organizationId
    // absent) -- that path never reaches anything below the guard, so it's structurally, not just
    // behaviorally, unaffected by this action.
    public function execute(TransactionDTO $dto)
    {
        if (is_null($dto->organizationId)) {
            return;
        }

        // SCRUM-620 (SCRUM-593): an organisation pays only for its member's own place, chosen by the member -- never for a
        // place someone else (a guardian) is paying for. EnsureCanPayForModelAction refuses that first; this is the
        // organisation path's own guard.
        if (! $dto->beneficiary()?->is($dto->user)) {
            throw new TransactionException(self::NOT_ELIGIBLE_MESSAGE, 403);
        }

        // SCRUM-600: no organisation pays for anything while organisations are switched off -- the member pays as an
        // individual. The same answer as every other "not through this organisation" reason.
        if (! OrganizationsFeature::enabled()) {
            throw new TransactionException(self::NOT_ELIGIBLE_MESSAGE, 403);
        }

        // organizationId was supplied but didn't resolve to a real, verified, consumer-capable
        // Organization -- kept indistinguishable from every other "not eligible" reason below, not
        // a separate 404. is_consumer is re-checked here (not just at membership-creation time via
        // EnsureOrganizationIsConsumerAction) since an org can have that flag toggled off later
        // without its existing members being removed.
        if (is_null($dto->organization) || ! $dto->organization->isVerified() || ! $dto->organization->is_consumer) {
            throw new TransactionException(self::NOT_ELIGIBLE_MESSAGE, 403);
        }

        $member = $dto->user->organizationMemberships()
            ->where('organization_id', $dto->organization->id)
            ->first();

        if (is_null($member) || ! $member->isActive()) {
            throw new TransactionException(self::NOT_ELIGIBLE_MESSAGE, 403);
        }

        $for = ResolveTransactionSubjectAction::new()->execute($dto->for);

        // SCRUM-595: a group's place is paid at its listed price and split among its counsellors, so no counsellor's
        // terms come into it -- a counsellor who joins later is covered with none. A one-to-one therapy still needs its
        // counsellor to have terms with the organisation.
        if ($for instanceof Therapy && ! $this->coversCounsellor($dto, $for->counsellor)) {
            throw new TransactionException(self::NOT_ELIGIBLE_MESSAGE, 403);
        }

        // From here on, every rejection discloses only the requester's own membership/billing
        // status back to themselves -- safe to be specific, unlike the checks above.
        $billingConfig = $member->currentBillingConfig();

        // A one-to-one therapy is paid per use only on pay-per-use billing; on a retainer it is covered (or, SCRUM-616, its
        // client chose to pay for it themselves -- told so). SCRUM-616 (the product owner's decision A): a group place may
        // be paid per use on either mode -- a retainer never covers one automatically, but its group setting and cap mean
        // "paid per use, when the member chooses" -- so a group goes on to GroupPlaceCover whatever the mode.
        if ($for instanceof Therapy && (is_null($billingConfig) || $billingConfig->mode !== OrganizationMemberBillingModeEnum::payPerUse->value)) {
            throw new TransactionException($for->organizationCoverDeclined()
                ? __('therapy.org_cover.opt_out.already')
                : 'Your organisation covers this on a retainer basis -- no per-transaction payment is needed here.', 422);
        }

        // SCRUM-595: a group place only as GroupPlaceCover allows -- the group accepts organisation-sponsored members (shown
        // on its page, so saying so reveals nothing a member can't see), group therapy is included, the member didn't
        // create the group, and its price is within the organisation's group place cap. Each reason is the member's own.
        if ($for instanceof GroupTherapy) {
            // SCRUM-616 (security N2): an organisation whose retainer invoice is overdue (billing suspended) pays for no group
            // place per use either -- the same generic refusal, so the offer list leaves it out too.
            if ($dto->organization->isBillingSuspended()) {
                throw new TransactionException(self::NOT_ELIGIBLE_MESSAGE, 403);
            }

            $reason = GroupPlaceCover::refusal($for, $dto->beneficiary(), $billingConfig, $dto->for instanceof Session ? $dto->for : null);

            if ($reason !== null) {
                throw new TransactionException(self::groupRefusalMessage($reason), 422);
            }
        }
    }

    // SCRUM-595: each GroupPlaceCover reason, worded for the member (the group page shows the same words).
    public static function groupRefusalMessage(string $reason): string
    {
        return match ($reason) {
            'not_accepted' => __('payments.organisation_pays.group_not_accepting'),
            'groups_excluded' => "Your organisation's billing doesn't cover group therapies.",
            'own_group' => __('payments.organisation_pays.own_group'),
            'no_cap' => __('payments.organisation_pays.no_cap'),
            default => __('payments.organisation_pays.over_cap'),
        };
    }

    // Whether the organisation has an active relationship with the therapy's counsellor.
    private function coversCounsellor(TransactionDTO $dto, ?Counsellor $counsellor): bool
    {
        return $counsellor !== null && $counsellor->organizationCounsellors()
            ->where('organization_id', $dto->organization->id)
            ->where('status', OrganizationCounsellorStatusEnum::active->value)
            ->exists();
    }
}
