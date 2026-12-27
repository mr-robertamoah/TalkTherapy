<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

// SCRUM-545 (P8-5): an organisation payout on the admin payouts page (platform administrators only): who started it, the
// reference (to find it at Paystack) and why it failed. Needs `organization` and `initiatedBy` loaded.
class AdminOrganizationPayoutResource extends JsonResource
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
            'amount' => $this->amount,
            'currency' => $this->currency,
            // SCRUM-561: made while payments were simulated -- labelled wherever it is shown (SimulatedBadge).
            'isSimulated' => (bool) $this->is_simulated,
            'status' => $this->status,
            'initiatedBy' => $this->initiatedBy?->name,
            'reference' => $this->reference,
            'failureReason' => $this->failure_reason,
            'createdAt' => $this->created_at,
        ];
    }
}
