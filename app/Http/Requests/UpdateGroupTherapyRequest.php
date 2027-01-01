<?php

namespace App\Http\Requests;

use App\Enums\TherapyPaymentTypeEnum;
use App\Enums\TherapyPerPaymentEnum;
use App\Enums\TherapySessionTypeEnum;
use App\Http\Requests\Concerns\NormalizesMoneyInput;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateGroupTherapyRequest extends FormRequest
{
    use NormalizesMoneyInput;

    // SCRUM-591: "1,500" is read as 1500.
    protected const MONEY_FIELDS = ['amount', 'inPersonAmount'];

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
            'name' => ['nullable', 'string', 'max:255'],
            'backgroundStory' => ['nullable', 'string'],
            'anonymous' => ['nullable', 'boolean'],
            'allowInPerson' => ['nullable', 'boolean'],
            'public' => ['nullable', 'boolean'],
            'cases' => ['nullable', 'array'],
            'sessionType' => ['nullable', Rule::in(TherapySessionTypeEnum::values())],
            'paymentType' => ['nullable', Rule::in(TherapyPaymentTypeEnum::values())],
            'maxSessions' => ['nullable', 'integer', 'min:1'],
            'maxUsers' => ['nullable', 'integer', 'min:1'],
            'maxCounsellors' => ['nullable', 'integer', 'min:1'],
            'allowAnyone' => ['nullable', 'boolean'],
            'per' => ['nullable', Rule::in(TherapyPerPaymentEnum::values())], // SCRUM-592: as UpdateTherapyRequest
            // SCRUM-608: never below 0 nor above the one ceiling; a paid therapy's price above 0 is checked against what
            // it will be after this change (EnsureTherapyDataIsValidAction), which this request doesn't know.
            'amount' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', self::maxAmountRule()],
            'inPersonAmount' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', self::maxAmountRule()],
            'currency' => ['nullable', Rule::in(config('currencies.supported'))],
            'counsellorIds' => ['nullable', 'array'],
            // SCRUM-592: were read raw. The share rules themselves (40-100%, 70%+ for a client's group) stay in
            // EnsureTherapyDataIsValidAction, which judges the resulting state.
            'shareEqually' => ['nullable', 'boolean'],
            'sharePercentage' => ['nullable', 'integer', 'between:0,100'],
            // TT-7.5b-b1/SCRUM-265: same convention UpdateTherapyRequest already uses. Actual
            // authorization for CHANGING these once the group exists is
            // EnsureCanSetGroupTherapyPaymentGateAction's job (called from GroupTherapyService),
            // not this request class's.
            'strictPaymentGate' => ['nullable', 'boolean'],
            'allowFreeHistoricalAccess' => ['nullable', 'boolean'],
        ];
    }

    // SCRUM-385: name these fields in plain words in the default messages, not "the reply id".
    public function attributes(): array
    {
        return [
            'counsellorIds' => 'counsellors',
        ];
    }
}
