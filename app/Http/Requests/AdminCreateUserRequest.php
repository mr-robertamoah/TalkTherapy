<?php

namespace App\Http\Requests;

use App\Models\User;
use App\Support\Countries;
use App\Support\UsernameRules;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// SCRUM-574 (SCRUM-573 M1): a super administrator creating an adult's account (minors only through "Link guardian",
// SCRUM-573 M4). Refused with a 403 before anything is validated unless the user is a super administrator, so an
// ordinary administrator learns nothing from "already taken"; AdminAccountSetupService checks again
// (EnsureIsSuperAdminAction).
class AdminCreateUserRequest extends FormRequest
{
    public const NOT_ADULT = 'This person must be 18 or over. A child\'s account is made when linking them to a guardian.';

    public function authorize(): bool
    {
        return (bool) $this->user()?->isSuperAdmin();
    }

    public function rules(): array
    {
        return [
            'firstName' => ['required', 'string', 'max:255'],
            'lastName' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:'.User::class],
            // Optional: one is made from the name when it is left out (CreateInvitedAccountAction).
            'username' => ['nullable', ...array_values(array_diff(UsernameRules::for(), ['required']))],
            // `bail`: the age check parses the value (User::ageForDob), which throws on something that isn't a date.
            'dob' => ['required', 'bail', 'date', 'before:today', function (string $attribute, mixed $value, Closure $fail) {
                if (! User::isAdultForDob((string) $value)) {
                    $fail(self::NOT_ADULT);
                }
            }],
            // The name, as the profile's country picker saves it.
            'country' => ['nullable', 'string', Rule::in(array_column(Countries::all(), 'name'))],
        ];
    }

    /** @return array{firstName: string, lastName: string, email: string, username: ?string, dob: string, country: ?string} */
    public function values(): array
    {
        return [
            'firstName' => trim((string) $this->validated('firstName')),
            'lastName' => trim((string) $this->validated('lastName')),
            'email' => (string) $this->validated('email'),
            'username' => $this->validated('username') ?: null,
            'dob' => (string) $this->date('dob')?->toDateString(),
            'country' => $this->validated('country') ?: null,
        ];
    }
}
