<?php

namespace App\Http\Requests;

use App\Enums\OrganizationCounsellorCompensationBasisEnum;
use App\Enums\OrganizationCounsellorCompensationTypeEnum;
use App\Http\Requests\Concerns\NormalizesMoneyInput;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CreateOrganizationCounsellorCompensationRequest extends FormRequest
{
    use NormalizesMoneyInput;

    // SCRUM-591: "1,500" is read as 1500.
    protected const MONEY_FIELDS = ['amount', 'negotiatedRateAmount'];

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'type' => ['required', Rule::in(OrganizationCounsellorCompensationTypeEnum::values())],
            'amount' => ['nullable', Rule::requiredIf($this->get('type') === OrganizationCounsellorCompensationTypeEnum::fixed->value), 'integer', 'min:1'],
            // Matches CreateTherapyRequest's own currency validation -- previously just
            // 'string','size:3', which let any 3-letter code through regardless of whether the
            // app actually supports it.
            'currency' => ['nullable', Rule::requiredIf($this->get('type') === OrganizationCounsellorCompensationTypeEnum::fixed->value), 'string', Rule::in(config('currencies.supported'))],
            'percentage' => ['nullable', Rule::requiredIf($this->get('type') === OrganizationCounsellorCompensationTypeEnum::percentage->value), 'integer', 'between:1,100'],
            'basis' => ['nullable', Rule::requiredIf($this->get('type') === OrganizationCounsellorCompensationTypeEnum::percentage->value), Rule::in(OrganizationCounsellorCompensationBasisEnum::values())],
            // TT-7.3b-b0/SCRUM-232: only meaningful (and required) for basis=NEGOTIATED_RATE --
            // "percentage of what" other than the counsellor's own listed rate. Unlike `amount`
            // above (returned as-is, never multiplied), this value feeds directly into
            // ComputeCounsellorCompensationShareAction's percentage math -- capped well below
            // PHP_INT_MAX / 10000 (the largest basis-points multiplier) so a legitimate-looking
            // value can never silently overflow that multiplication into float territory
            // (security-engineer finding; ComputeCounsellorCompensationShareAction itself also
            // guards against this defensively, but rejecting an absurd value here is cheaper and
            // gives a clearer error).
            'negotiatedRateAmount' => ['nullable', Rule::requiredIf($this->get('basis') === OrganizationCounsellorCompensationBasisEnum::negotiatedRate->value), 'integer', 'min:1', 'max:999999999999'],
            // SCRUM-541 (P8-1): optional -- the organisation's share of the counsellor's personal earnings, in basis
            // points (0..10000 = 0%..100%). 0 means no share (normalised to null by the service).
            // JSON `true` would otherwise pass `integer` as 1 -- refused outright (security review).
            'revenueShareBps' => ['nullable', 'bail', function (string $attribute, mixed $value, Closure $fail) {
                if (is_bool($value)) {
                    $fail(__('organizations.revenue_share.errors.not_whole_number'));
                }
            }, 'integer', 'between:0,10000'],
            // SCRUM-146 (TT-6.4c): optional override of the configured default negotiation window.
            'expiryDays' => ['nullable', 'integer', 'between:1,30'],
        ];
    }
}
