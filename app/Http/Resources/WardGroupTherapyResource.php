<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

// SCRUM-610: a row of a guardian's list of their wards' groups (GroupTherapyService::getWardGroupTherapies). A group the
// guardian may open is the usual GroupTherapyMiniResource; one their ward only joined as a member (the user's decision,
// 2027-01-01: listed without a link) is its name only -- not its creator, description, counts or anything else a private
// group's members see, since the guardian can't open it (EnsureUserHasAccessToTherapyAction). Its id stays: the
// guardian's video consent for their ward in it (SCRUM-313) is asked by the group's id.
class WardGroupTherapyResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        if ($this->resource->guardianCanOpen) {
            return [...(new GroupTherapyMiniResource($this->resource))->toArray($request), 'guardianCanOpen' => true];
        }

        return [
            'id' => $this->id,
            'name' => $this->name,
            'guardianCanOpen' => false,
        ];
    }
}
