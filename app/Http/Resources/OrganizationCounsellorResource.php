<?php

namespace App\Http\Resources;

use App\Models\Counsellor;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class OrganizationCounsellorResource extends JsonResource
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
            'counsellor' => new CounsellorMiniResource($this->whenLoaded('counsellor')),
            'compensation' => $this->when(
                $this->relationLoaded('latestCompensation'),
                fn () => $this->latestCompensation ? new OrganizationCounsellorCompensationResource($this->latestCompensation) : null
            ),
            // SCRUM-519: a compensation negotiation still waiting -- on the counsellor (the organisation proposed) or on
            // the organisation (the counsellor countered). Only whose turn it is: the terms are in the request queue.
            'pendingTerms' => $this->when(
                $this->relationLoaded('pendingCompensationRequest'),
                fn () => $this->pendingCompensationRequest ? [
                    'awaiting' => $this->pendingCompensationRequest->to_type === Counsellor::class ? 'COUNSELLOR' : 'ORGANIZATION',
                ] : null
            ),
            'endedAt' => $this->ended_at,
            // The admin's own note, shown to the organisation's admins (this resource is admin-only) and the counsellor.
            'endReason' => $this->end_reason,
        ];
    }
}
