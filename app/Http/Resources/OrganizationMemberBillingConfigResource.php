<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class OrganizationMemberBillingConfigResource extends JsonResource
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
            'organizationMemberId' => $this->organization_member_id,
            'mode' => $this->mode,
            'per' => $this->per,
            'includeGroupTherapies' => $this->include_group_therapies,
            // SCRUM-595: the group place cap in minor units (the form shows major units), or null.
            'groupPlaceCapAmount' => $this->group_place_cap_amount,
            'groupPlaceCapCurrency' => $this->group_place_cap_currency,
            'effectiveFrom' => $this->effective_from,
        ];
    }
}
