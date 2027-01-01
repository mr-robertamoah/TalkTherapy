<?php

namespace App\Http\Requests;

use App\Enums\OrganizationMemberBillingModeEnum;
use App\Enums\TherapyPerPaymentEnum;
use App\Http\Requests\Concerns\NormalizesMoneyInput;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CreateOrganizationMemberBillingConfigRequest extends FormRequest
{
    use NormalizesMoneyInput;

    // SCRUM-591/608: "1,500" is read as 1500, with the one ceiling.
    protected const MONEY_FIELDS = ['groupPlaceCap'];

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
            'mode' => ['required', Rule::in(OrganizationMemberBillingModeEnum::values())],
            'per' => ['nullable', Rule::requiredIf($this->get('mode') === OrganizationMemberBillingModeEnum::payPerUse->value), Rule::in(TherapyPerPaymentEnum::values())],
            'includeGroupTherapies' => ['required', 'boolean'],
            // SCRUM-595: the most paid for one member's place in a group (major units). Optional: without one, groups
            // aren't covered.
            'groupPlaceCap' => ['nullable', 'numeric', 'gt:0', 'decimal:0,2', self::maxAmountRule()],
            'groupPlaceCapCurrency' => ['nullable', 'required_with:groupPlaceCap', Rule::in(config('currencies.supported'))],
        ];
    }
}
