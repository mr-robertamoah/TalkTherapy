<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

// SCRUM-519: ending a membership or a counsellor's affiliation -- the reason is optional, and is shown to the person.
class EndOrganizationAffiliationRequest extends FormRequest
{
    // Who may end it is decided in the service (EnsureUserCanEndOrganizationAffiliationAction).
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'reason' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
