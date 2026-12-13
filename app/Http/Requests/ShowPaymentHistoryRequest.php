<?php

namespace App\Http\Requests;

use App\Actions\PaymentHistory\ApplyPaymentHistoryFiltersAction;
use App\Actions\PaymentHistory\GetUserTransactionHistoryAction;
use App\Enums\TransactionStatusEnum;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// SCRUM-530/534: the filters of a client's or a guardian's payments page -- inclusive days (Y-m-d) and one payment
// status. Who may see the rows is decided by GetUserTransactionHistoryAction (a ward's page asks it up front, below). A bad filter sends the visit to
// the page without its filters, with the error, rather than "back" -- for a typed URL that is the same bad URL again.
class ShowPaymentHistoryRequest extends FormRequest
{
    // The ward's page answers anyone who may not see the ward's payments (their own id included -- that is /payments)
    // with the same 404 a missing account gets, BEFORE the filters are validated: otherwise a bad filter would redirect
    // for a real account and 404 for a missing one, and tell the two apart.
    public function authorize(): bool
    {
        $ward = $this->route('ward');

        if ($ward instanceof User) {
            abort_if($ward->is($this->user()) || ! GetUserTransactionHistoryAction::mayView($this->user(), $ward), 404);
        }

        return true;
    }

    public function rules(): array
    {
        $date = ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.ApplyPaymentHistoryFiltersAction::MIN_YEAR.'-01-01', 'before_or_equal:'.ApplyPaymentHistoryFiltersAction::MAX_YEAR.'-12-31'];

        return [
            'from' => $date,
            'to' => [...$date, Rule::when((bool) $this->query('from'), 'after_or_equal:from')],
            'status' => ['nullable', 'string', Rule::in(TransactionStatusEnum::values())],
            'page' => ['nullable', 'integer', 'min:1', 'max:100000'],
        ];
    }

    public function messages(): array
    {
        return [
            'from.date_format' => __('payments.filters.invalid_date'),
            'to.date_format' => __('payments.filters.invalid_date'),
            'to.after_or_equal' => __('payments.filters.to_before_from'),
            'status.in' => __('payments.filters.invalid_status'),
        ];
    }

    // The filters as the page shows them back (only the ones given).
    public function filters(): array
    {
        return array_filter($this->safe()->only(['from', 'to', 'status']), fn ($value) => ! is_null($value) && $value !== '');
    }

    protected function getRedirectUrl()
    {
        $ward = $this->route('ward');

        return $ward ? route('guardian.wards.payments', ['ward' => $ward]) : route('payments');
    }
}
