<?php

namespace App\Http\Requests;

use App\Enums\TherapyPaymentTypeEnum;
use App\Enums\TherapyPerPaymentEnum;
use App\Enums\TherapySessionTypeEnum;
use App\Http\Requests\Concerns\NormalizesMoneyInput;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CreateGroupTherapyRequest extends FormRequest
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
            'name' => ['required', 'string', 'max:255'],
            'about' => ['required', 'string'],
            'anonymous' => ['required', 'boolean'],
            'allowInPerson' => ['required', 'boolean'],
            'allowAnyone' => ['required', 'boolean'],
            'maxUsers' => ['nullable', 'integer', 'min:1'],
            'maxCounsellors' => ['nullable', 'integer', 'min:1'],
            'public' => ['required', 'boolean'],
            'cases' => ['nullable', 'array'],
            'counsellorId' => ['nullable', 'integer'],
            // SCRUM-358 (security review): invites now actually let a counsellor join -- only real
            // counsellors, and a bounded list.
            'counsellorIds' => ['nullable', 'array', 'max:50'],
            'counsellorIds.*' => ['integer', 'exists:counsellors,id'],
            'sessionType' => ['required', Rule::in(TherapySessionTypeEnum::values())],
            'paymentType' => ['required', Rule::in(TherapyPaymentTypeEnum::values())],
            'maxSessions' => ['nullable', Rule::requiredIf($this->get('sessionType') == TherapySessionTypeEnum::periodic->value), 'integer', 'min:1'],
            'per' => ['nullable', Rule::requiredIf($this->get('paymentType') == TherapyPaymentTypeEnum::paid->value), Rule::in(TherapyPerPaymentEnum::values())],
            'amount' => ['nullable', Rule::requiredIf($this->get('paymentType') == TherapyPaymentTypeEnum::paid->value), 'numeric'],
            'inPersonAmount' => ['nullable', Rule::requiredIf(
                $this->get('paymentType') == TherapyPaymentTypeEnum::paid->value &&
                $this->get('per') == TherapyPerPaymentEnum::session->value &&
                $this->get('allowInPerson')
            ), 'numeric'],
            'currency' => ['nullable', Rule::requiredIf($this->get('paymentType') == TherapyPaymentTypeEnum::paid->value), Rule::in(config('currencies.supported'))],
            // SCRUM-592: were read raw. The share rules themselves (40-100%, 70%+ for a client's group) stay in
            // EnsureTherapyDataIsValidAction, which judges the resulting state.
            'shareEqually' => ['nullable', 'boolean'],
            'sharePercentage' => ['nullable', 'integer', 'between:0,100'],
            // TT-7.5b-b1/SCRUM-265: same convention CreateTherapyRequest already uses.
            'strictPaymentGate' => ['nullable', 'boolean'],
            'allowFreeHistoricalAccess' => ['nullable', 'boolean'],
        ];
    }

    // SCRUM-385: name these fields in plain words in the default messages, not "the reply id".
    public function attributes(): array
    {
        return [
            'counsellorId' => 'counsellor',
            'counsellorIds' => 'counsellors',
            'counsellorIds.*' => 'counsellor',
        ];
    }
}
