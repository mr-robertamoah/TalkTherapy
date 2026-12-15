<?php

namespace App\Http\Resources\Concerns;

use App\Enums\RequestTypeEnum;

// A compensation-change negotiation's (RequestTypeEnum::organizationCounsellorCompensationChange) proposed terms, as
// every resource that renders one shows them -- OrganizationRequestResource (the counsellor's queue), RequestResource
// (the organisation's queue) and OrganizationCounsellorCompensationNegotiationStateResource. SCRUM-541 extracted it once
// the revenue share had to be added to all three.
//
// Security review (SCRUM-150/PR #89): explicitly whitelisted, never a raw spread of `data` -- that column also carries
// `proposedById` (an internal User id, used only for set_by_id attribution on accept), which must never reach either
// negotiating party.
trait PresentsCompensationProposal
{
    private function isCompensationProposal(): bool
    {
        return $this->type === RequestTypeEnum::organizationCounsellorCompensationChange->value;
    }

    /** @return array<string, mixed> */
    private function proposedCompensationTerms(): array
    {
        return [
            'type' => $this->data['type'] ?? null,
            'amount' => $this->data['amount'] ?? null,
            'currency' => $this->data['currency'] ?? null,
            'percentage' => $this->data['percentage'] ?? null,
            'basis' => $this->data['basis'] ?? null,
            // SCRUM-541 (P8-1): the organisation's share of the counsellor's personal earnings, in basis points (null = none).
            'revenueShareBps' => $this->data['revenueShareBps'] ?? null,
        ];
    }

    // SCRUM-541 (P8-1): whether a counter-offer on this negotiation may carry a revenue share at all -- only with a
    // verified provider organisation (the server re-checks; this only decides whether the form offers it). `for` is the
    // OrganizationCounsellor affiliation; a deleted organisation resolves to null, so false.
    private function revenueShareAllowed(): bool
    {
        return (bool) $this->for?->organization?->canTakeRevenueShare();
    }
}
