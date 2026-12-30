<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\TakesNewPerson;
use App\Models\User;
use App\Support\NewPersonRules;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// SCRUM-577 (SCRUM-573 M4): a super administrator linking a guardian to a child (LinkGuardianDirectlyAction). Each party
// is `existing` (an id from the people picker -- re-checked by the action, never trusted) or `new` (an account made
// here, with an invite): the child's name and email (their date of birth is minorDob), the guardian's the "Create user"
// fields -- both from NewPersonRules, the one set of new-person rules. minorDob (always asked, saved as verified, under
// 18) and a reason are required. Refused with a 403 before anything is validated unless the user is a super
// administrator; AdminAccountSetupService checks again.
class AdminLinkGuardianRequest extends FormRequest
{
    use TakesNewPerson;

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
        $whenNew = fn (string $party) => ["exclude_unless:{$party}.mode,new"];
        $rules = [
            'minor' => ['required', 'array'],
            'minor.mode' => ['required', 'string', Rule::in(self::MODES)],
            'minor.id' => ['exclude_unless:minor.mode,existing', 'required', 'integer'],
            ...NewPersonRules::for('minor.', adult: false, first: $whenNew('minor')),

            'guardian' => ['required', 'array'],
            'guardian.mode' => ['required', 'string', Rule::in(self::MODES)],
            'guardian.id' => ['exclude_unless:guardian.mode,existing', 'required', 'integer'],
            ...NewPersonRules::for('guardian.', first: $whenNew('guardian'), notAdult: self::GUARDIAN_NOT_ADULT),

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

        $rules['minor.email'][] = $this->differentFromNewGuardian('email', self::SAME_EMAIL);
        $rules['minor.username'][] = $this->differentFromNewGuardian('username', self::SAME_USERNAME);

        return $rules;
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
            'minor' => $this->party('minor', adult: false),
            'guardian' => $this->party('guardian', adult: true),
            'minorDob' => (string) $this->date('minorDob')?->toDateString(),
            'reason' => trim((string) $this->validated('reason')),
            'confirmNoDobIsMinor' => $this->boolean('confirmNoDobIsMinor'),
            'replaceVerifiedDob' => $this->boolean('replaceVerifiedDob'),
        ];
    }

    // An existing party's id, or a new one's account details (personValues(): the guardian's with a date of birth and
    // country).
    private function party(string $party, bool $adult): array
    {
        if ($this->validated("{$party}.mode") === 'existing') {
            return ['mode' => 'existing', 'id' => (int) $this->validated("{$party}.id")];
        }

        return ['mode' => 'new', ...$this->personValues("{$party}.", $adult)];
    }
}
