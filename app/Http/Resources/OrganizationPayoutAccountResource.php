<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

// SCRUM-544 (P8-4): an organisation's payout account as its owners and admins see it on the dashboard. The account
// number is only ever the masked one (the full number is never stored). The tax identification number is included only
// when the caller says the viewer may see it -- an owner (OrganizationPayoutAccountService::getDashboardSection()); an
// organisation admin gets no key at all.
class OrganizationPayoutAccountResource extends JsonResource
{
    private bool $withTaxIdentificationNumber = false;

    public function withTaxIdentificationNumber(bool $show = true): static
    {
        $this->withTaxIdentificationNumber = $show;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'type' => $this->type,
            'bankName' => $this->bank_name,
            'accountName' => $this->account_name,
            'maskedAccountNumber' => $this->masked_account_number,
            'currency' => $this->currency,
            // SCRUM-561: made while payments were simulated -- labelled wherever it is shown (SimulatedBadge).
            'isSimulated' => (bool) $this->is_simulated,
            'status' => $this->status,
            'rejectionReason' => $this->rejection_reason,
            'reviewedAt' => $this->reviewed_at,
            'usableFrom' => $this->usable_from,
            'isUsableForPayouts' => $this->isUsableForPayouts(),
            'submittedAt' => $this->updated_at,
            ...($this->withTaxIdentificationNumber ? ['taxIdentificationNumber' => $this->tax_identification_number] : []),
        ];
    }
}
