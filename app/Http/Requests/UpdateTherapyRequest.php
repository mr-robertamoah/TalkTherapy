<?php

namespace App\Http\Requests;

use App\Enums\TherapyPaymentTypeEnum;
use App\Enums\TherapyPerPaymentEnum;
use App\Enums\TherapySessionTypeEnum;
use App\Http\Requests\Concerns\NormalizesMoneyInput;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateTherapyRequest extends FormRequest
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
            'per' => ['nullable', Rule::in(TherapyPerPaymentEnum::values())],
            // SCRUM-608: never below 0 nor above the one ceiling; a paid therapy's price above 0 is checked against what
            // it will be after this change (EnsureTherapyDataIsValidAction), which this request doesn't know.
            'amount' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', self::maxAmountRule()],
            'inPersonAmount' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', self::maxAmountRule()],
            'currency' => ['nullable', Rule::in(config('currencies.supported'))],
            'strictPaymentGate' => ['nullable', 'boolean'],
            // SCRUM-500: who may turn it on is checked in EnsureCanOpenTherapyToOffersAction.
            'openToOffers' => ['nullable', 'boolean'],
            'offersShowStory' => ['nullable', 'boolean'],
        ];
    }
}
