<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CounsellorEarningResource extends JsonResource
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
            // Minor units (pesewas/cents), same as Transaction::amount it derives from -- unlike
            // CounsellorPricing/paymentData amounts (already major units at the source), this
            // genuinely needs /100 on the frontend for display.
            'grossAmount' => $this->gross_amount,
            'feeAmount' => $this->fee_amount,
            'netAmount' => $this->net_amount,
            // TT-7.10b/SCRUM-468: made during a commission-free period -- no fee taken, waivedFeeAmount is what it would
            // have been. Never which period, nor its reason.
            'commissionFree' => $this->platform_fee_waiver_id !== null,
            'waivedFeeAmount' => (int) $this->waived_fee_amount,
            // SCRUM-542 (P8-2): a provider organisation's revenue share taken from this earning (0: none) and the
            // organisation's name, when loaded. gross = fee + organisation share + net.
            'organizationShareAmount' => (int) $this->organization_share_amount,
            'organizationName' => $this->organization_share_amount > 0 && $this->relationLoaded('revenueShareOrganization')
                ? $this->revenueShareOrganization?->name
                : null,
            'currency' => $this->currency,
            // SCRUM-561: made while payments were simulated -- labelled wherever it is shown (SimulatedBadge).
            'isSimulated' => (bool) $this->is_simulated,
            'shareBasis' => $this->share_basis,
            'sharePercentage' => $this->share_percentage,
            'status' => $this->status,
            'createdAt' => $this->created_at,
        ];
    }
}
