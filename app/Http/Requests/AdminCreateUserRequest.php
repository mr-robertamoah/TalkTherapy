<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\TakesNewPerson;
use App\Support\NewPersonRules;
use Illuminate\Foundation\Http\FormRequest;

// SCRUM-574 (SCRUM-573 M1): a super administrator creating an adult's account (minors only through "Link guardian",
// SCRUM-573 M4). Refused with a 403 before anything is validated unless the user is a super administrator, so an
// ordinary administrator learns nothing from "already taken"; AdminAccountSetupService checks again
// (EnsureIsSuperAdminAction). The fields' rules: NewPersonRules (SCRUM-578: shared with the other account-setup forms).
class AdminCreateUserRequest extends FormRequest
{
    use TakesNewPerson;

    public const NOT_ADULT = NewPersonRules::NOT_ADULT;

    public function authorize(): bool
    {
        return (bool) $this->user()?->isSuperAdmin();
    }

    public function rules(): array
    {
        return NewPersonRules::for();
    }

    /** @return array{firstName: string, lastName: string, email: string, username: ?string, dob: string, country: ?string} */
    public function values(): array
    {
        return $this->personValues();
    }
}
