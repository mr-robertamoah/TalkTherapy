<?php

namespace App\Actions\Organization;

use App\Actions\Action;
use App\Actions\Request\CreateRequestAction;
use App\DTOs\CreateRequestDTO;
use App\DTOs\OrganizationCounsellorCompensationDTO;
use App\Enums\RequestStatusEnum;
use App\Enums\RequestTypeEnum;
use App\Exceptions\OrganizationException;
use App\Models\Counsellor;
use App\Models\OrganizationCounsellor;
use App\Models\Request;
use App\Notifications\OrganizationCounsellorCompensationChangeProposedNotification;
use Illuminate\Support\Facades\DB;

class CounterOfferOrganizationCounsellorCompensationChangeAction extends Action
{
    // Superseding the current request and creating its reverse-direction successor happen in
    // one lock-for-update transaction (mirrors RespondToOrganizationCounsellorCompensationRequestAction)
    // so a concurrent accept/reject/counter-offer on the same request can't race this one.
    public function execute(OrganizationCounsellorCompensationDTO $dto): Request
    {
        // SCRUM-541 (P8-1): resolved before the transaction -- a request's `for` (the affiliation) and an affiliation's
        // counsellor never change -- so the counsellor lock below can be the transaction's first statement
        // (EnsureRevenueShareTermsAreAllowedAction). An organisation that can't take a share is refused before any lock.
        $affiliation = OrganizationCounsellor::query()->findOrFail($dto->request->for_id);
        EnsureRevenueShareTermsAreAllowedAction::ensureOrganizationCanTakeShare($affiliation, $dto->revenueShareBps);

        return DB::transaction(function () use ($dto, $affiliation) {
            if (! is_null($dto->revenueShareBps)) {
                EnsureRevenueShareTermsAreAllowedAction::lockCounsellor($affiliation->counsellor_id);
            }

            $current = Request::query()->lockForUpdate()->findOrFail($dto->request->id);

            if ($current->status !== RequestStatusEnum::pending->value) {
                throw new OrganizationException('This proposal is no longer pending and can no longer be countered.', 422);
            }

            $maxRounds = config('organization.compensation_negotiation_max_rounds');

            if ($current->round >= $maxRounds) {
                throw new OrganizationException('This negotiation has reached its round limit; only accept or reject are available.', 422);
            }

            // SCRUM-541 (P8-1): either side's counter may carry a revenue share -- checked under the counsellor lock taken
            // above, so a concurrent proposal or accept elsewhere can't slip a second share in. SCRUM-551: the
            // organisation's counter (answering the counsellor's terms, so the counsellor sent $current) is an offer
            // like a proposal, and waits out the organisation's cooldown; the counsellor's own counter never does.
            EnsureRevenueShareTermsAreAllowedAction::new()->execute(
                $affiliation,
                $dto->revenueShareBps,
                offeredByOrganization: $current->from_type === Counsellor::class,
            );

            // A counter-offer supersedes the current terms -- not a third status, the same
            // flat-decline semantics as an outright reject (SCRUM-131 decision: "dispute" IS
            // counter-offering, there is no separate mediation/reason-field path).
            // SCRUM-551: deliberately not through RespondToRequestAction, so it is never stamped with who answered
            // (responded_by_id) -- the counsellor countering is not turning the organisation down, and starts no
            // revenue-share cooldown (EnsureRevenueShareTermsAreAllowedAction::cooldownEndsAt).
            $current->update(['status' => RequestStatusEnum::rejected->value]);

            $organizationCounsellor = $affiliation;
            $expiryDays = $dto->expiryDays ?? config('organization.compensation_negotiation_default_expiry_days');

            $counterOffer = CreateRequestAction::new()->execute(
                CreateRequestDTO::new()->fromArray([
                    'for' => $organizationCounsellor,
                    'from' => $current->to,
                    'to' => $current->from,
                    'type' => RequestTypeEnum::organizationCounsellorCompensationChange->value,
                    'data' => [
                        'type' => $dto->type,
                        'amount' => $dto->amount,
                        'currency' => $dto->currency,
                        'percentage' => $dto->percentage,
                        'basis' => $dto->basis,
                        'negotiatedRateAmount' => $dto->negotiatedRateAmount,
                        'revenueShareBps' => $dto->revenueShareBps,
                        'proposedById' => $dto->user->id,
                    ],
                    'expiresAt' => now()->addDays($expiryDays),
                    'round' => $current->round + 1,
                ])
            );

            // SCRUM-151: the counterparty can be gone (a counsellor soft-deleted mid-negotiation, an
            // organization with no admins left). The counter-offer still stands; nobody is notified.
            NotifyCompensationRequestRecipientAction::new()->execute(
                $counterOffer,
                new OrganizationCounsellorCompensationChangeProposedNotification(
                    $organizationCounsellor->organization,
                    $counterOffer->data
                )
            );

            return $counterOffer;
        });
    }
}
