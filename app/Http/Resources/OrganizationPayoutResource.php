<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

// SCRUM-545 (P8-5): an organisation payout as its owners and admins see it on the dashboard -- the date, the amount and
// the status only (no reference, no failure reason, no account details).
class OrganizationPayoutResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'amount' => $this->amount,
            'currency' => $this->currency,
            // SCRUM-561: made while payments were simulated -- labelled wherever it is shown (SimulatedBadge).
            'isSimulated' => (bool) $this->is_simulated,
            'status' => $this->status,
            'createdAt' => $this->created_at,
        ];
    }
}
