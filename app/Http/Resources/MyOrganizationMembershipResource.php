<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class MyOrganizationMembershipResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status,
            'source' => $this->source,
            'organization' => new OrganizationMiniResource($this->whenLoaded('organization')),
            // SCRUM-535: whether they let the organisation see their name on what it pays for, and whether they could
            // turn it on (an active membership of an organisation that still exists, and an adult); off is always possible.
            'nameSharedWithOrganization' => $this->sharesNameWithOrganization(),
            'canShareName' => $this->canTurnOnNameSharing() && (bool) $request->user()?->isAdult(),
            // Only adults can turn it on: the page says why the box is missing.
            'nameSharingMinor' => ! $request->user()?->isAdult(),
            'billingConfig' => $this->when(
                $this->relationLoaded('latestBillingConfig'),
                fn () => $this->latestBillingConfig ? new OrganizationMemberBillingConfigResource($this->latestBillingConfig) : null
            ),
        ];
    }
}
