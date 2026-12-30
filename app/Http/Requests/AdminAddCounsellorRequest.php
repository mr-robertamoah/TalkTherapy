<?php

namespace App\Http\Requests;

use App\Support\CounsellorVerification;
use Illuminate\Validation\Rule;

// SCRUM-576 (SCRUM-573 M3): a super administrator's "Add counsellor" -- an existing person (`userId`, from the people
// picker) or a new one (the "Create user" fields: AdminCreateUserRequest's, NewPersonRules), with a profession, an
// optional phone and a reason (admin-only). Refused with a 403 before anything is validated unless the user is a super
// administrator (the parent's authorize()); AdminAccountSetupService and EnsureCanSetUpCounsellorAction check again.
class AdminAddCounsellorRequest extends AdminCreateUserRequest
{
    public const EXISTING = 'existing';

    public const NEW = 'new';

    public function rules(): array
    {
        return [
            'mode' => ['required', 'string', Rule::in([self::EXISTING, self::NEW])],
            ...($this->isNewPerson() ? parent::rules() : ['userId' => ['required', 'integer']]),
            'professionId' => ['required', 'integer', 'exists:professions,id'],
            'phone' => ['nullable', 'string', 'max:13'],
            'reason' => CounsellorVerification::reasonRules(),
        ];
    }

    public function attributes(): array
    {
        return ['professionId' => 'profession', 'userId' => 'person'];
    }

    public function isNewPerson(): bool
    {
        return $this->input('mode') === self::NEW;
    }

    /** @return array{professionId: int, phone: ?string, reason: string} */
    public function counsellorValues(): array
    {
        return [
            'professionId' => (int) $this->validated('professionId'),
            'phone' => filled($phone = trim((string) $this->validated('phone'))) ? $phone : null,
            'reason' => trim((string) $this->validated('reason')),
        ];
    }
}
