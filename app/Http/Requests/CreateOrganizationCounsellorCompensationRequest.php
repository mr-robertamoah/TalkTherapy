<?php

namespace App\Http\Requests;

use App\Enums\OrganizationCounsellorCompensationBasisEnum;
use App\Enums\OrganizationCounsellorCompensationTypeEnum;
use App\Http\Requests\Concerns\NormalizesMoneyInput;
use App\Support\Money;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CreateOrganizationCounsellorCompensationRequest extends FormRequest
{
    use NormalizesMoneyInput;

    // SCRUM-591: "1,500" is read as 1500. SCRUM-607: both are typed in major units (cedis) and saved in minor units
    // (pesewas) like every other money column -- converted once validated (passedValidation()).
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
            // SCRUM-607/608: as typed, in major units, up to two decimals -- above 0 and at most the one ceiling.
            'amount' => ['nullable', Rule::requiredIf($this->get('type') === OrganizationCounsellorCompensationTypeEnum::fixed->value), 'numeric', 'decimal:0,2', 'gt:0', self::maxAmountRule()],
            // Matches CreateTherapyRequest's own currency validation -- previously just
            // 'string','size:3', which let any 3-letter code through regardless of whether the
            // app actually supports it.
            'currency' => ['nullable', Rule::requiredIf($this->get('type') === OrganizationCounsellorCompensationTypeEnum::fixed->value), 'string', Rule::in(config('currencies.supported'))],
            'percentage' => ['nullable', Rule::requiredIf($this->get('type') === OrganizationCounsellorCompensationTypeEnum::percentage->value), 'integer', 'between:1,100'],
            'basis' => ['nullable', Rule::requiredIf($this->get('type') === OrganizationCounsellorCompensationTypeEnum::percentage->value), Rule::in(OrganizationCounsellorCompensationBasisEnum::values())],
            // TT-7.3b-b0/SCRUM-232: only meaningful (and required) for basis=NEGOTIATED_RATE --
            // "percentage of what" other than the counsellor's own listed rate. This value feeds directly into
            // ComputeCounsellorCompensationShareAction's percentage math -- the ceiling (SCRUM-608, was
            // max:999999999999) keeps it far below PHP_INT_MAX / 10000 (the largest basis-points multiplier) even in
            // minor units, so it can never silently overflow into float territory (security-engineer finding;
            // ComputeCounsellorCompensationShareAction itself also guards against this defensively).
            'negotiatedRateAmount' => ['nullable', Rule::requiredIf($this->get('basis') === OrganizationCounsellorCompensationBasisEnum::negotiatedRate->value), 'numeric', 'decimal:0,2', 'gt:0', self::maxAmountRule()],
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

    // SCRUM-607: what was typed in major units (500) is what the controller reads in minor units (50000).
    protected function passedValidation(): void
    {
        foreach (self::MONEY_FIELDS as $field) {
            if (is_numeric($this->input($field))) {
                $this->merge([$field => Money::toMinor($this->input($field))]);
            }
        }
    }
}
