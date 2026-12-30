<?php

namespace App\Http\Requests;

use App\Actions\AccountSetup\SearchPeopleForSetupAction;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// SCRUM-575: the account setup people picker. Refused with a 403 before anything is validated unless the user is a
// super administrator, so an ordinary administrator learns nothing from it.
class SearchPeopleForSetupRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->isSuperAdmin();
    }

    public function rules(): array
    {
        return [
            'role' => ['nullable', 'string', Rule::in(SearchPeopleForSetupAction::ROLES)],
        ];
    }
}
