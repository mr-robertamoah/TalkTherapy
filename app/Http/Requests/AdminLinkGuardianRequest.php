<?php

namespace App\Http\Requests;

use App\Models\User;
use App\Support\Countries;
use App\Support\UsernameRules;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// SCRUM-577 (SCRUM-573 M4): a super administrator linking a guardian to a child (LinkGuardianDirectlyAction). Each party
// is `existing` (an id from the people picker -- re-checked by the action, never trusted) or `new` (an account made
// here, with an invite): the child's name and email (their date of birth is minorDob), the guardian's the "Create user"
// fields. minorDob (always asked, saved as verified, under 18) and a reason are required. Refused with a 403 before
// anything is validated unless the user is a super administrator; AdminAccountSetupService checks again.
class AdminLinkGuardianRequest extends FormRequest
{
    public const MODES = ['existing', 'new'];

    public const REASON_MAX = 1000;

    public const MINOR_NOT_UNDER_18 = 'The child must be under 18 on this date of birth.';

    public const GUARDIAN_NOT_ADULT = 'A guardian must be 18 or over.';

    public const SAME_EMAIL = 'The child and the guardian need different email addresses.';

    public const SAME_USERNAME = 'The child and the guardian need different usernames.';

    public function authorize(): bool
    {
        return (bool) $this->user()?->isSuperAdmin();
    }

    public function rules(): array
    {
        // Nested fields: the unique rules name their column (it would otherwise be guessed as `minor.username`).
        $username = array_map(
            fn ($rule) => $rule === 'unique:'.User::class ? Rule::unique(User::class, 'username') : $rule,
            array_values(array_diff(UsernameRules::for(), ['required'])),
        );
        $newName = fn (string $party) => ["exclude_unless:{$party}.mode,new", 'required', 'string', 'max:255'];

        return [
            'minor' => ['required', 'array'],
            'minor.mode' => ['required', 'string', Rule::in(self::MODES)],
            'minor.id' => ['exclude_unless:minor.mode,existing', 'required', 'integer'],
            'minor.firstName' => $newName('minor'),
            'minor.lastName' => $newName('minor'),
            'minor.email' => ['exclude_unless:minor.mode,new', 'required', 'string', 'email', 'max:255', Rule::unique(User::class, 'email'), $this->differentFromNewGuardian('email', self::SAME_EMAIL)],
            'minor.username' => ['exclude_unless:minor.mode,new', 'nullable', ...$username, $this->differentFromNewGuardian('username', self::SAME_USERNAME)],

            'guardian' => ['required', 'array'],
            'guardian.mode' => ['required', 'string', Rule::in(self::MODES)],
            'guardian.id' => ['exclude_unless:guardian.mode,existing', 'required', 'integer'],
            'guardian.firstName' => $newName('guardian'),
            'guardian.lastName' => $newName('guardian'),
            'guardian.email' => ['exclude_unless:guardian.mode,new', 'required', 'string', 'email', 'max:255', Rule::unique(User::class, 'email')],
            'guardian.username' => ['exclude_unless:guardian.mode,new', 'nullable', ...$username],
            // `bail`: the age check parses the value (User::ageForDob), which throws on something that isn't a date.
            'guardian.dob' => ['exclude_unless:guardian.mode,new', 'required', 'bail', 'date', 'before:today', function (string $attribute, mixed $value, Closure $fail) {
                if (! User::isAdultForDob((string) $value)) {
                    $fail(self::GUARDIAN_NOT_ADULT);
                }
            }],
            'guardian.country' => ['exclude_unless:guardian.mode,new', 'nullable', 'string', Rule::in(array_column(Countries::all(), 'name'))],

            'minorDob' => ['required', 'bail', 'date', 'before:today', function (string $attribute, mixed $value, Closure $fail) {
                if (User::isAdultForDob((string) $value)) {
                    $fail(self::MINOR_NOT_UNDER_18);
                }
            }],
            'reason' => ['required', 'string', 'max:'.self::REASON_MAX],
            // Safeguarding confirmations for an existing child, required by LinkGuardianDirectlyAction only when they apply:
            // the account has no date of birth (the administrator confirms they are under 18), or its date of birth was
            // already verified and the one entered differs.
            'confirmNoDobIsMinor' => ['sometimes', 'boolean'],
            'replaceVerifiedDob' => ['sometimes', 'boolean'],
        ];
    }

    // Both people new, with the same value (any case): the second account would clash with the first at insert.
    private function differentFromNewGuardian(string $field, string $message): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($field, $message) {
            $guardians = $this->input("guardian.{$field}");

            if ($this->input('guardian.mode') === 'new' && is_string($guardians) && is_string($value) && trim($value) !== ''
                && mb_strtolower(trim($guardians)) === mb_strtolower(trim($value))) {
                $fail($message);
            }
        };
    }

    public function attributes(): array
    {
        return [
            'minor.id' => 'child',
            'minor.firstName' => 'child\'s first name',
            'minor.lastName' => 'child\'s last name',
            'minor.email' => 'child\'s email',
            'minor.username' => 'child\'s username',
            'guardian.id' => 'guardian',
            'guardian.firstName' => 'guardian\'s first name',
            'guardian.lastName' => 'guardian\'s last name',
            'guardian.email' => 'guardian\'s email',
            'guardian.username' => 'guardian\'s username',
            'guardian.dob' => 'guardian\'s date of birth',
            'guardian.country' => 'guardian\'s country',
            'minorDob' => 'child\'s date of birth',
        ];
    }

    /** @return array{minor: array, guardian: array, minorDob: string, reason: string, confirmNoDobIsMinor: bool, replaceVerifiedDob: bool} */
    public function values(): array
    {
        return [
            'minor' => $this->party('minor'),
            'guardian' => [
                ...$this->party('guardian'),
                ...($this->validated('guardian.mode') === 'new' ? [
                    'dob' => (string) $this->date('guardian.dob')?->toDateString(),
                    'country' => $this->validated('guardian.country') ?: null,
                ] : []),
            ],
            'minorDob' => (string) $this->date('minorDob')?->toDateString(),
            'reason' => trim((string) $this->validated('reason')),
            'confirmNoDobIsMinor' => $this->boolean('confirmNoDobIsMinor'),
            'replaceVerifiedDob' => $this->boolean('replaceVerifiedDob'),
        ];
    }

    // An existing party's id, or a new one's name, email and username (null: made from the name).
    private function party(string $party): array
    {
        if ($this->validated("{$party}.mode") === 'existing') {
            return ['mode' => 'existing', 'id' => (int) $this->validated("{$party}.id")];
        }

        return [
            'mode' => 'new',
            'firstName' => trim((string) $this->validated("{$party}.firstName")),
            'lastName' => trim((string) $this->validated("{$party}.lastName")),
            'email' => trim((string) $this->validated("{$party}.email")),
            'username' => $this->validated("{$party}.username") ?: null,
        ];
    }
}
