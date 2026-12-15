<?php

namespace App\Http\Resources;

use App\Enums\RequestStatusEnum;
use App\Enums\RequestTypeEnum;
use App\Http\Resources\Concerns\PresentsCompensationProposal;
use App\Http\Resources\Concerns\ResolvesOrganizationOrCounsellorParty;
use App\Models\OrganizationCounsellor;
use App\Models\Request as RequestModel;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

// Covers RequestTypeEnum::organization/organizationCounsellorInvite/organizationCounsellorApplication/
// organizationMemberInvite/organizationMemberApplication/organizationCounsellorCompensationChange --
// these are the only types where `from`/`to` can be an Organization, which the generic
// RequestResource's getFrom()/getTo() don't account for (they assume any non-User `from`/`to` is
// a Counsellor).
class OrganizationRequestResource extends JsonResource
{
    use PresentsCompensationProposal, ResolvesOrganizationOrCounsellorParty;

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'status' => $this->status,
            // SCRUM-513: whether rejecting it needs a reason ('required'), may carry one ('optional') or keeps none (null)
            // -- Request::rejectionReasonPolicy(), so the confirmation dialog asks for exactly what the server wants.
            'rejectReason' => $this->resource->rejectionReasonPolicy(),
            // SCRUM-526: why it was rejected, as the one who rejected it gave it (RequestResource's own rule) -- e.g. an
            // organisation's verification, shown to its admins.
            'rejectionReason' => $this->when(
                $this->status === RequestStatusEnum::rejected->value && in_array($this->type, RequestModel::REJECTION_REASON_TYPES, true),
                fn () => $this->data['rejectionReason'] ?? null,
            ),
            'from' => $this->partyResource($this->from_type, $this->from),
            // SCRUM-387 security re-check: an organisation verification is addressed to the first
            // super administrator, but any admin answers it -- never send that person's profile.
            'to' => $this->type === RequestTypeEnum::organization->value ? null : $this->partyResource($this->to_type, $this->to),
            // SCRUM-146 (TT-6.4c): `for` is an OrganizationCounsellor affiliation for the new
            // compensation-change type, not the Organization directly -- resolve through it so
            // this field stays a stable Organization regardless of which type is being rendered.
            'organization' => new OrganizationMiniResource(
                $this->for_type === OrganizationCounsellor::class ? $this->for->organization : $this->for
            ),
            // SCRUM-146 (TT-6.4c): only meaningful for the compensation-change type -- every
            // other type in this resource has no proposal terms/expiry/round to show. Whitelisted
            // (PresentsCompensationProposal): `data` also carries `proposedById`, which must never reach
            // either negotiating party -- this resource is returned to the counterparty too (see
            // documentation/decision-log.md, SCRUM-150/PR #89).
            'proposedTerms' => $this->when($this->isCompensationProposal(), fn () => $this->proposedCompensationTerms()),
            // SCRUM-541 (P8-1): whether a counter-offer here may carry a revenue share.
            'revenueShareAllowed' => $this->when($this->isCompensationProposal(), fn () => $this->revenueShareAllowed()),
            'expiresAt' => $this->when(! is_null($this->expires_at), fn () => $this->expires_at?->diffForHumans()),
            'round' => $this->when(! is_null($this->round), $this->round),
            'createdAt' => $this->created_at->diffForHumans(),
        ];
    }
}
