<?php

namespace App\Http\Requests\Concerns;

use App\Actions\PaymentHistory\ApplyPaymentHistoryFiltersAction;
use Illuminate\Validation\Rule;

// SCRUM-532: the date filter every payment-history page takes (a client's or a ward's payments, a counsellor's earnings
// and payouts) -- inclusive days, strict Y-m-d within ApplyPaymentHistoryFiltersAction's years, `to` on or after
// `from` -- with one set of messages, and the filters as the page shows them back.
trait ValidatesPaymentHistoryDates
{
    protected function dateFilterRules(): array
    {
        $date = ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.ApplyPaymentHistoryFiltersAction::MIN_YEAR.'-01-01', 'before_or_equal:'.ApplyPaymentHistoryFiltersAction::MAX_YEAR.'-12-31'];

        return [
            'from' => $date,
            'to' => [...$date, Rule::when((bool) $this->query('from'), 'after_or_equal:from')],
        ];
    }

    protected function dateFilterMessages(): array
    {
        return [
            'from.date_format' => __('payments.filters.invalid_date'),
            'to.date_format' => __('payments.filters.invalid_date'),
            'to.after_or_equal' => __('payments.filters.to_before_from'),
        ];
    }

    // The given filters as the page shows them back -- only the ones set.
    protected function givenFilters(array $keys): array
    {
        return array_filter($this->safe()->only($keys), fn ($value) => ! is_null($value) && $value !== '');
    }
}
