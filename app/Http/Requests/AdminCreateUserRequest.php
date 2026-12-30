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
        return self::personRules();
    }

    // SCRUM-577: the one set of rules for a new person's account in the account-setup forms -- "Create user", "Add
    // counsellor"'s new person (AdminAddCounsellorRequest, through rules()) and "Link guardian"'s child and guardian
    // (AdminLinkGuardianRequest, under `minor.` / `guardian.`, with $first -- e.g. an exclude_unless -- ahead of each
    // field's rules). $adult: a date of birth (18 or over, else $notAdult) and a country too; a child's date of birth is
    // asked separately. The unique rules name their column (under a prefix it would be guessed as `minor.username`).
    public static function personRules(string $prefix = '', bool $adult = true, array $first = [], string $notAdult = self::NOT_ADULT): array
    {
        $rules = [
            'firstName' => ['required', 'string', 'max:255'],
            'lastName' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique(User::class, 'email')],
            // Optional: one is made from the name when it is left out (CreateInvitedAccountAction).
            'username' => ['nullable', ...array_map(
                fn ($rule) => $rule === 'unique:'.User::class ? Rule::unique(User::class, 'username') : $rule,
                array_values(array_diff(UsernameRules::for(), ['required'])),
            )],
            ...($adult ? [
                // `bail`: the age check parses the value (User::ageForDob), which throws on something that isn't a date.
                'dob' => ['required', 'bail', 'date', 'before:today', function (string $attribute, mixed $value, Closure $fail) use ($notAdult) {
                    if (! User::isAdultForDob((string) $value)) {
                        $fail($notAdult);
                    }
                }],
                // The name, as the profile's country picker saves it.
                'country' => ['nullable', 'string', Rule::in(array_column(Countries::all(), 'name'))],
            ] : []),
        ];

        return collect($rules)->mapWithKeys(fn (array $fieldRules, string $field) => [$prefix.$field => [...$first, ...$fieldRules]])->all();
    }

    /** @return array{firstName: string, lastName: string, email: string, username: ?string, dob: string, country: ?string} */
    public function values(): array
    {
        return $this->personValues();
    }

    // SCRUM-577: a new person's validated values (personRules()), under $prefix; without $adult, no dob or country.
    protected function personValues(string $prefix = '', bool $adult = true): array
    {
        return [
            'firstName' => trim((string) $this->validated("{$prefix}firstName")),
            'lastName' => trim((string) $this->validated("{$prefix}lastName")),
            'email' => (string) $this->validated("{$prefix}email"),
            'username' => $this->validated("{$prefix}username") ?: null,
            ...($adult ? [
                'dob' => (string) $this->date("{$prefix}dob")?->toDateString(),
                'country' => $this->validated("{$prefix}country") ?: null,
            ] : []),
        ];
    }
}
