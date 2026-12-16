<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

// SCRUM-544 (P8-4): shape only -- the administrator check and the rules of a review are
// ReviewOrganizationPayoutAccountAction (it also refuses a reject without a reason).
class ReviewOrganizationPayoutAccountRequest extends FormRequest
{
    public const REASON_MAX = 1000;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'decision' => ['required', 'string', 'in:approve,reject'],
            'reason' => ['nullable', 'required_if:decision,reject', 'string', 'max:'.self::REASON_MAX],
            'revision' => ['required', 'integer', 'min:1'],
        ];
    }

    public function messages(): array
    {
        return ['reason.required_if' => 'Please give a reason for rejecting this payout account.'];
    }
}
