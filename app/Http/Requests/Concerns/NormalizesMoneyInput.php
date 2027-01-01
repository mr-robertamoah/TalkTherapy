<?php

namespace App\Http\Requests\Concerns;

use App\Support\Money;

// SCRUM-591: an amount typed as "1,500" is the same as "1500" -- undone before validation (Money::parseInput), so the
// numeric/integer rules see the plain number and the same value is saved. A FormRequest lists its amount fields in
// MONEY_FIELDS; `list.*.field` reaches each row of a list. A request that needs its own prepareForValidation() must
// call normalizeMoneyInput() from it (a class's method replaces the trait's) -- tests/Feature/NormalizesMoneyInputTest.php
// checks every request using this trait still reads "1,500" as 1500.
//
// SCRUM-608: each amount field also ends with maxAmountRule() (the one ceiling, config('limits.max_price_major'), in
// major units) and is refused in plain words (moneyMessages()) -- a request that needs its own messages() merges them in.
trait NormalizesMoneyInput
{
    protected function prepareForValidation(): void
    {
        $this->normalizeMoneyInput();
    }

    // SCRUM-608: no amount anyone types may be larger than this (major units: what people type).
    protected static function maxAmountRule(): string
    {
        return 'max:'.Money::maxMajor();
    }

    public function messages(): array
    {
        return $this->moneyMessages();
    }

    // SCRUM-608: the refusals an amount field can get, worded for people -- not "The pricings.0.amount field must be
    // greater than 0.".
    protected function moneyMessages(): array
    {
        $messages = [];

        foreach (static::MONEY_FIELDS as $key) {
            $messages += [
                "{$key}.numeric" => __('payments.amount_input.not_a_number'),
                "{$key}.integer" => __('payments.amount_input.whole_number'),
                "{$key}.decimal" => __('payments.amount_input.too_many_decimals'),
                "{$key}.gt" => __('payments.amount_input.above_zero'),
                "{$key}.min" => __('payments.amount_input.not_negative'),
                "{$key}.max" => __('payments.amount_input.too_large', ['max' => number_format(Money::maxMajor())]),
            ];
        }

        return $messages;
    }

    protected function normalizeMoneyInput(): void
    {
        foreach (static::MONEY_FIELDS as $key) {
            if (! str_contains($key, '.*.')) {
                if ($this->has($key)) {
                    $this->merge([$key => Money::parseInput($this->input($key))]);
                }

                continue;
            }

            [$list, $field] = explode('.*.', $key, 2);
            $rows = $this->input($list);

            if (! is_array($rows)) {
                continue;
            }

            foreach ($rows as $index => $row) {
                if (is_array($row) && array_key_exists($field, $row)) {
                    $rows[$index][$field] = Money::parseInput($row[$field]);
                }
            }

            $this->merge([$list => $rows]);
        }
    }
}
