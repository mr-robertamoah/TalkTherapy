<?php

namespace App\Http\Requests;

use App\Actions\Counsellor\GetOwnCounsellorForSettingsAction;
use App\Actions\PaymentHistory\ApplyPaymentHistoryFiltersAction;
use App\Actions\PaymentHistory\GetCounsellorEarningHistoryAction;
use App\Exceptions\CannotUpdateCounsellorException;
use App\Models\Counsellor;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// SCRUM-532: the counsellor's earnings and payouts history (page, CSV, a payout's earnings) -- its counsellor's alone,
// refused exactly as their settings page is (GetOwnCounsellorForSettingsAction: 404 no such counsellor, 403 not yours),
// BEFORE the filters are validated, so a bad filter can't tell a stranger anything. Filters: inclusive days (Y-m-d) and
// which list (`kind`). A bad filter sends the visit to the page without its filters, with the error.
class ShowCounsellorEarningHistoryRequest extends FormRequest
{
    private ?Counsellor $ownCounsellor = null;

    public function authorize(): bool
    {
        try {
            $this->ownCounsellor = GetOwnCounsellorForSettingsAction::own($this->user(), $this->route('counsellorId'));
        } catch (CannotUpdateCounsellorException $exception) {
            abort($exception->getCode(), $exception->getMessage());
        }

        return true;
    }

    public function rules(): array
    {
        $date = ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.ApplyPaymentHistoryFiltersAction::MIN_YEAR.'-01-01', 'before_or_equal:'.ApplyPaymentHistoryFiltersAction::MAX_YEAR.'-12-31'];

        return [
            'kind' => ['nullable', 'string', Rule::in([GetCounsellorEarningHistoryAction::KIND_EARNINGS, GetCounsellorEarningHistoryAction::KIND_PAYOUTS])],
            'from' => $date,
            'to' => [...$date, Rule::when((bool) $this->query('from'), 'after_or_equal:from')],
            'page' => ['nullable', 'integer', 'min:1', 'max:100000'],
        ];
    }

    public function messages(): array
    {
        return [
            'from.date_format' => __('payments.filters.invalid_date'),
            'to.date_format' => __('payments.filters.invalid_date'),
            'to.after_or_equal' => __('payments.filters.to_before_from'),
        ];
    }

    // The signed-in counsellor's own profile, as authorize() found it.
    public function counsellor(): Counsellor
    {
        return $this->ownCounsellor;
    }

    public function kind(): string
    {
        return $this->validated('kind') ?? GetCounsellorEarningHistoryAction::KIND_EARNINGS;
    }

    // The date filters as the page shows them back (only the ones given).
    public function filters(): array
    {
        return array_filter($this->safe()->only(['from', 'to']), fn ($value) => ! is_null($value) && $value !== '');
    }

    protected function getRedirectUrl()
    {
        $kind = $this->query('kind') === GetCounsellorEarningHistoryAction::KIND_PAYOUTS ? GetCounsellorEarningHistoryAction::KIND_PAYOUTS : null;

        return route('counsellor.earnings', array_filter(['counsellorId' => $this->route('counsellorId'), 'kind' => $kind]));
    }
}
