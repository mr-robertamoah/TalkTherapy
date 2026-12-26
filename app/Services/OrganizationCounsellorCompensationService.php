<?php

namespace App\Services;

use App\Actions\Organization\CounterOfferOrganizationCounsellorCompensationChangeAction;
use App\Actions\Organization\EnsureNoPendingOrganizationCounsellorCompensationRequestAction;
use App\Actions\Organization\EnsureOrganizationCounsellorCompensationDataIsValidAction;
use App\Actions\Organization\EnsureOrganizationCounsellorExistsAction;
use App\Actions\Organization\EnsureRevenueShareTermsAreAllowedAction;
use App\Actions\Organization\EnsureUserCanSetOrganizationCounsellorCompensationAction;
use App\Actions\Organization\EnsureUserCanViewOrganizationCounsellorCompensationsAction;
use App\Actions\Organization\ProposeOrganizationCounsellorCompensationChangeAction;
use App\Actions\Request\EnsureRequestExistsAction;
use App\Actions\Request\EnsureUserCanRespondToRequestAction;
use App\DTOs\OrganizationCounsellorCompensationDTO;
use App\DTOs\RequestResponseDTO;
use App\Enums\RequestTypeEnum;
use App\Exceptions\OrganizationException;
use App\Exceptions\RequestNotFoundException;
use App\Models\OrganizationCounsellor;
use App\Models\Request;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class OrganizationCounsellorCompensationService extends Service
{
    // SCRUM-146 (TT-6.4c): was setCompensation() -- an org admin's write was previously
    // unilateral and immediately effective. Now creates a proposal the counsellor must accept
    // (SCRUM-147) before organization_counsellor_compensations ever sees a new row.
    public function proposeCompensationChange(OrganizationCounsellorCompensationDTO $dto): Request
    {
        EnsureOrganizationCounsellorExistsAction::new()->execute($dto);

        EnsureUserCanSetOrganizationCounsellorCompensationAction::new()->execute($dto);

        // SCRUM-519: terms are proposed on a pending or active affiliation only -- an ended one could never accept them.
        if ($dto->organizationCounsellor->isEnded()) {
            throw new OrganizationException('This affiliation has ended. Invite the counsellor again to agree new terms.', 422);
        }

        EnsureOrganizationCounsellorCompensationDataIsValidAction::new()->execute($dto);

        $this->normaliseRevenueShare($dto);

        // SCRUM-541 (P8-1): an organisation that can't take a share is refused before any lock.
        EnsureRevenueShareTermsAreAllowedAction::ensureOrganizationCanTakeShare($dto->organizationCounsellor, $dto->revenueShareBps);

        // SCRUM-147 review: EnsureNoPendingOrganizationCounsellorCompensationRequestAction's
        // check-then-create was a TOCTOU race -- two concurrent proposals for the same
        // affiliation could both pass the "no pending" check before either committed. Locking
        // the affiliation row for the duration of the check+create serializes proposal creation
        // per affiliation, so at most one pending request can ever exist for it at a time.
        return DB::transaction(function () use ($dto) {
            // SCRUM-541 (P8-1): a share is checked against the counsellor's OTHER affiliations too, so the counsellor row
            // is locked as well -- as the transaction's first statement, before any plain read (REPEATABLE READ fixes the
            // snapshot at the first one) and before the affiliation lock, the same order as every revenue-share path.
            if (! is_null($dto->revenueShareBps)) {
                EnsureRevenueShareTermsAreAllowedAction::lockCounsellor($dto->organizationCounsellor->counsellor_id);
            }

            OrganizationCounsellor::query()->lockForUpdate()->findOrFail($dto->organizationCounsellor->id);

            EnsureNoPendingOrganizationCounsellorCompensationRequestAction::new()->execute($dto);

            EnsureRevenueShareTermsAreAllowedAction::new()->execute($dto->organizationCounsellor, $dto->revenueShareBps, offeredByOrganization: true);

            return ProposeOrganizationCounsellorCompensationChangeAction::new()->execute($dto);
        });
    }

    // SCRUM-148 (TT-6.4c): the party currently addressed `to` the pending request can counter
    // rather than just accept/reject -- reuses the same generic to-party authorization as
    // accept/reject (EnsureUserCanRespondToRequestAction), since counter-offering is just another
    // way of responding to a pending request, not a distinct capability needing its own gate.
    public function counterOffer(OrganizationCounsellorCompensationDTO $dto): Request
    {
        EnsureRequestExistsAction::new()->execute(RequestResponseDTO::new()->fromArray(['request' => $dto->request]));

        // Security review (PR #86): EnsureUserCanRespondToRequestAction is type-agnostic (it
        // only checks the `to`-party) -- unlike accept/reject, which is only ever reached via
        // RespondToRequestAction's own per-type dispatch, this endpoint is reached directly by
        // requestId with no such filtering. Without this check, a user legitimately `to` on some
        // unrelated pending request (a group-therapy invite, a guardianship request, ...) could
        // have it force-rejected and mutated as if it were a compensation negotiation. Reuses
        // EnsureRequestExistsAction's exact "not found" message -- the wrong type should be
        // indistinguishable from a non-existent request to whoever's asking.
        if ($dto->request->type !== RequestTypeEnum::organizationCounsellorCompensationChange->value) {
            throw new RequestNotFoundException('Request was not found.', 422);
        }

        EnsureUserCanRespondToRequestAction::new()->execute(
            RequestResponseDTO::new()->fromArray(['user' => $dto->user, 'request' => $dto->request])
        );

        EnsureOrganizationCounsellorCompensationDataIsValidAction::new()->execute($dto);

        $this->normaliseRevenueShare($dto);

        return CounterOfferOrganizationCounsellorCompensationChangeAction::new()->execute($dto);
    }

    // SCRUM-541 (P8-1): "0%" means no share -- stored as null, so the one-share-per-counsellor rule only ever counts
    // real shares.
    private function normaliseRevenueShare(OrganizationCounsellorCompensationDTO $dto): void
    {
        if ($dto->revenueShareBps === 0) {
            $dto->revenueShareBps = null;
        }
    }

    public function getCompensations(OrganizationCounsellorCompensationDTO $dto): Collection
    {
        EnsureOrganizationCounsellorExistsAction::new()->execute($dto);

        EnsureUserCanViewOrganizationCounsellorCompensationsAction::new()->execute($dto);

        return $dto->organizationCounsellor->compensations()
            ->with('setBy')
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->get();
    }

    // SCRUM-150 (TT-6.4c, 5/5): the current negotiation state for an affiliation -- the latest
    // organizationCounsellorCompensationChange Request regardless of status, or null if none has
    // ever existed. A wholly separate, additive read from getCompensations() above (SCRUM-123's
    // accepted-terms history) -- this only ever reads `requests`, never
    // organization_counsellor_compensations.
    public function getNegotiationState(OrganizationCounsellorCompensationDTO $dto): ?Request
    {
        EnsureOrganizationCounsellorExistsAction::new()->execute($dto);

        EnsureUserCanViewOrganizationCounsellorCompensationsAction::new()->execute($dto);

        // Review fix (PR #89): `round` only increases within one negotiation chain -- once a
        // chain resolves, a fresh proposal restarts at round 1, so ordering by round first could
        // surface an older, already-resolved higher-round chain instead of a genuinely newer
        // pending one. `id` is a strictly increasing PK regardless of chain/round, so it alone
        // is the correct "most recent" ordering.
        return Request::query()
            ->whereType(RequestTypeEnum::organizationCounsellorCompensationChange->value)
            ->whereFor($dto->organizationCounsellor)
            ->with(['from', 'to'])
            ->orderByDesc('id')
            ->first();
    }
}
