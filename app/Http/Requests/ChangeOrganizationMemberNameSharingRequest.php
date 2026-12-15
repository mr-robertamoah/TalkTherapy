<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

// SCRUM-535: a member turning on or off their organisation seeing their name on what it pays for. Whose membership it
// is is checked by ChangeOrganizationMemberNameSharingAction (anyone else's is "not found").
class ChangeOrganizationMemberNameSharingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user();
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'share' => ['required', 'boolean'],
        ];
    }
}
