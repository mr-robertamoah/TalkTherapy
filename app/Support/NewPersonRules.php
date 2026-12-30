<?php

namespace App\Support;

use App\Models\User;
use Closure;
use Illuminate\Validation\Rule;

// SCRUM-577, moved out of AdminCreateUserRequest in SCRUM-578: the one set of rules for a new person's account in the
// super administrator's account-setup forms -- "Create user" (AdminCreateUserRequest), "Add counsellor"'s new person
// (AdminAddCounsellorRequest) and "Link guardian"'s child and guardian (AdminLinkGuardianRequest, under `minor.` /
// `guardian.`, with $first -- e.g. an exclude_unless -- ahead of each field's rules). $adult: a date of birth (18 or
// over, else $notAdult) and a country too; a child's date of birth is asked separately. The unique rules name their
// column (under a prefix it would be guessed as `minor.username`). The validated values: TakesNewPerson.
final class NewPersonRules
{
    public const NOT_ADULT = 'This person must be 18 or over. A child\'s account is made when linking them to a guardian.';

    public static function for(string $prefix = '', bool $adult = true, array $first = [], string $notAdult = self::NOT_ADULT): array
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
}
