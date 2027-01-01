<?php

namespace App\Http\Requests;

use App\Enums\TherapyPaymentTypeEnum;
use App\Enums\TherapyPerPaymentEnum;
use App\Enums\TherapySessionTypeEnum;
use App\Http\Requests\Concerns\NormalizesMoneyInput;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CreateTherapyRequest extends FormRequest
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
            'backgroundStory' => ['required', 'string'],
            'anonymous' => ['required', 'boolean'],
            'allowInPerson' => ['required', 'boolean'],
            'public' => ['required', 'boolean'],
            'cases' => ['nullable', 'array'],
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
            'strictPaymentGate' => ['nullable', 'boolean'],
            // SCRUM-500: who may turn it on is checked in EnsureCanOpenTherapyToOffersAction.
            'openToOffers' => ['nullable', 'boolean'],
            'offersShowStory' => ['nullable', 'boolean'],
        ];
    }
}
