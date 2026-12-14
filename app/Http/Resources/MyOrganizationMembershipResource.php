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
            // SCRUM-535: whether they let the organisation see their name on what it pays for, and since when.
            'nameSharedWithOrganization' => $this->sharesNameWithOrganization(),
            'nameSharedSince' => $this->name_shared_with_org_at,
            'billingConfig' => $this->when(
                $this->relationLoaded('latestBillingConfig'),
                fn () => $this->latestBillingConfig ? new OrganizationMemberBillingConfigResource($this->latestBillingConfig) : null
            ),
        ];
    }
}
