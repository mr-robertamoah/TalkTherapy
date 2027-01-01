<?php

namespace App\Http\Requests\Concerns;

use App\Support\Money;

// SCRUM-591: an amount typed as "1,500" is the same as "1500" -- undone before validation (Money::parseInput), so the
// numeric/integer rules see the plain number and the same value is saved. A FormRequest lists its amount fields in
// MONEY_FIELDS; `list.*.field` reaches each row of a list.
trait NormalizesMoneyInput
{
    protected function prepareForValidation(): void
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
