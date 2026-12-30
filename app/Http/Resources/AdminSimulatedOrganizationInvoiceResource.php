<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

// SCRUM-569 (SCRUM-561 M7): one row of the organisation billing page's Simulated section
// (GetSimulatedOrganizationInvoicesForAdminAction) -- a simulated retainer invoice. Admin-only; nothing here was charged.
class AdminSimulatedOrganizationInvoiceResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'organization' => [
                'id' => $this->organization_id,
                'name' => $this->organization?->name,
                'isDeleted' => (bool) $this->organization?->trashed(),
            ],
            'periodStart' => $this->period_start,
            'periodEnd' => $this->period_end,
            'amount' => $this->amount,
            'currency' => $this->currency,
            'status' => $this->status,
            'isSimulated' => true,
            'canRetry' => $this->isFailed(),
        ];
    }
}
