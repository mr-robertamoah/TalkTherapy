<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

// SCRUM-574 (SCRUM-573): an account-setup action with no fields of its own (sending an invite again). Refused with a 403
// unless the user is a super administrator; AdminAccountSetupService checks again (EnsureIsSuperAdminAction).
class ManageAccountSetupRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->isSuperAdmin();
    }

    public function rules(): array
    {
        return [];
    }
}
