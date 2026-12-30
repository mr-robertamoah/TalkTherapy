<?php

namespace App\Http\Requests;

use App\Support\CounsellorVerification;
use Illuminate\Foundation\Http\FormRequest;

// SCRUM-576 (SCRUM-573 M3): a super administrator's "Verify now" on a counsellor who isn't currently verified, with a
// reason (admin-only). Refused with a 403 before anything is validated unless the user is a super administrator;
// AdminAccountSetupService and EnsureCanSetUpCounsellorAction check again.
class AdminVerifyCounsellorRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->isSuperAdmin();
    }

    public function rules(): array
    {
        return [
            'reason' => CounsellorVerification::reasonRules(),
            // User decision A (2026-12-30): lifting a revocation must be acknowledged explicitly
            // (VerifyCounsellorDirectlyAction refuses a revoked counsellor without it).
            'liftRevocation' => ['sometimes', 'boolean'],
        ];
    }

    public function liftRevocation(): bool
    {
        return $this->boolean('liftRevocation');
    }

    public function reason(): string
    {
        return trim((string) $this->validated('reason'));
    }
}
