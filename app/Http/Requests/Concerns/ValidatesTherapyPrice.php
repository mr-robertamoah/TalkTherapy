<?php

namespace App\Http\Requests\Concerns;

use App\Enums\TherapyPaymentTypeEnum;
use App\Enums\TherapyPerPaymentEnum;
use Illuminate\Validation\Rule;

// SCRUM-608: a new therapy's or group's price, shared by CreateTherapyRequest and CreateGroupTherapyRequest (with
// NormalizesMoneyInput). A paid one's price is above 0; a free one's may be 0 (the form sends one) but never below. The
// in-person price is asked for only when paid per session with in-person sessions -- paid per therapy, the individual
// form sends 0. At most two decimals (a pesewa), and never above the one ceiling. One error per refusal: above 0 where a
// price is needed, otherwise not below 0.
trait ValidatesTherapyPrice
{
    protected function therapyPriceRules(): array
    {
        return [
            'amount' => ['nullable', Rule::requiredIf($this->isPaid()), 'numeric', 'decimal:0,2', Rule::when($this->isPaid(), ['gt:0'], ['min:0']), self::maxAmountRule()],
            'inPersonAmount' => ['nullable', Rule::requiredIf($this->needsInPersonAmount()), 'numeric', 'decimal:0,2', Rule::when($this->needsInPersonAmount(), ['gt:0'], ['min:0']), self::maxAmountRule()],
        ];
    }

    private function isPaid(): bool
    {
        return $this->get('paymentType') == TherapyPaymentTypeEnum::paid->value;
    }

    private function needsInPersonAmount(): bool
    {
        return $this->isPaid()
            && $this->get('per') == TherapyPerPaymentEnum::session->value
            && $this->get('allowInPerson');
    }
}
