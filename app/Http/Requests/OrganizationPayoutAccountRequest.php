<?php

namespace App\Http\Requests;

// SCRUM-544 (P8-4): shape only -- the same account fields as a counsellor's payout destination (PayoutDestinationRequest),
// plus the optional tax number. Who may set it (an owner of a verified provider) is EnsureCanSetOrganizationPayoutAccountAction,
// and the account itself is checked by Paystack.
class OrganizationPayoutAccountRequest extends PayoutDestinationRequest
{
    public const TAX_IDENTIFICATION_NUMBER_MAX = 32;

    public function rules(): array
    {
        return [
            ...parent::rules(),
            // Optional, for statements: letters, digits and hyphens (Ghana's GRA TIN is e.g. P0012345678).
            'taxIdentificationNumber' => ['nullable', 'string', 'max:'.self::TAX_IDENTIFICATION_NUMBER_MAX, 'regex:/^[A-Za-z0-9-]+$/'],
        ];
    }
}
