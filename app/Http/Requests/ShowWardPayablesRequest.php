<?php

namespace App\Http\Requests;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;

// SCRUM-622 (SCRUM-593 M4): the Guardian Hub's "Pay for <ward>" list. Only one of the ward's guardians that count, while the
// ward is a minor (User::isActiveGuardianOfMinor -- the same rule a guardian's payment passes, SCRUM-620). Anyone else --
// the ward themselves, a stranger, a guardianship that has ended, an adult ward -- gets the same 404 a missing account
// gets (as guardian.wards.payments, ShowPaymentHistoryRequest), so it never says whether a guardianship exists.
class ShowWardPayablesRequest extends FormRequest
{
    public function authorize(): bool
    {
        $ward = $this->route('ward');

        abort_unless($ward instanceof User && $this->user()?->isActiveGuardianOfMinor($ward), 404);

        return true;
    }

    public function rules(): array
    {
        return [];
    }
}
