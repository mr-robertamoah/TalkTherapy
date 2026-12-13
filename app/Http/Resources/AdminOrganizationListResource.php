<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

// SCRUM-526: one row of Admin > People > Organisations (GetOrganizationsForAdminAction) -- platform administrators only.
class AdminOrganizationListResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'legalName' => $this->legal_name,
            'registrationNumber' => $this->registration_number,
            'verifiedAt' => $this->verified_at,
            'pendingVerification' => (bool) $this->pending_verification,
            'billingSuspended' => ! is_null($this->billing_suspended_at),
            'hasFailedInvoice' => ! is_null($this->latestFailedInvoice),
            'createdAt' => $this->created_at,
            'url' => route('administrator.organizations.show', ['organization' => $this->id]),
        ];
    }
}
