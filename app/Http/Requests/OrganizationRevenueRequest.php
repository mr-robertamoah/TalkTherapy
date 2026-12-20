<?php

namespace App\Http\Requests;

use App\Actions\Organization\GetOrganizationEarningHistoryAction;
use App\Actions\PaymentHistory\ApplyPaymentHistoryFiltersAction;
use App\DTOs\PaymentHistoryDTO;
use App\Http\Requests\Concerns\ValidatesPaymentHistoryDates;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

// SCRUM-546 (P8-6): the organisation revenue page's filters -- which list (`kind`: earnings or payouts), dates, a status
// of that list's own, and (earnings only) a counsellor id. Who may see the rows is decided by the actions (this
// organisation's owners and admins only); the counsellor is a filter on those rows, never an access check. A bad filter
// sends the visit back to the page without its filters, with the error.
//
// Review fix (blocker): the earnings list is monthly totals, so its dates are whole MONTHS (`Y-m`) -- a one-day range
// plus a counsellor would otherwise rebuild a per-payment ledger. A day (`Y-m-d`) sent for earnings is snapped to its
// month before validation; the snapped months are what the page and its paging links get back, and the list reads from
// the first day of `from`'s month to the last day of `to`'s. Payouts keep inclusive days.
class OrganizationRevenueRequest extends FormRequest
{
    use ValidatesPaymentHistoryDates;

    private const MONTH = '/^\d{4}-(0[1-9]|1[0-2])$/';

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->requestedKind() !== GetOrganizationEarningHistoryAction::KIND_EARNINGS) {
            return;
        }

        foreach (['from', 'to'] as $key) {
            $value = $this->input($key);

            if (is_string($value) && preg_match('/^(\d{4}-\d{2})-\d{2}$/', $value, $match)) {
                $this->merge([$key => $match[1]]);
            }
        }
    }

    public function rules(): array
    {
        return [
            'kind' => ['nullable', 'string', Rule::in(GetOrganizationEarningHistoryAction::KINDS)],
            ...($this->isEarnings() ? $this->monthFilterRules() : $this->dateFilterRules()),
            'status' => ['nullable', 'string', Rule::in(GetOrganizationEarningHistoryAction::statuses($this->requestedKind()))],
            'counsellor' => ['nullable', 'integer', 'min:1', 'max:2147483647'],
            'page' => ['nullable', 'integer', 'min:1', 'max:100000'],
        ];
    }

    public function messages(): array
    {
        return [
            ...$this->dateFilterMessages(),
            'status.in' => __('organizations.revenue.filters.invalid_status'),
            'counsellor.integer' => __('organizations.revenue.filters.invalid_counsellor'),
            'counsellor.min' => __('organizations.revenue.filters.invalid_counsellor'),
            'counsellor.max' => __('organizations.revenue.filters.invalid_counsellor'),
        ];
    }

    public function kind(): string
    {
        return $this->validated('kind') ?? GetOrganizationEarningHistoryAction::KIND_EARNINGS;
    }

    // The filters as the page shows them back, and as paging links carry them (only the ones given; the counsellor
    // only for earnings; earnings dates as months).
    public function filters(): array
    {
        $filters = $this->givenFilters(['from', 'to', 'status', 'counsellor']);

        if ($this->kind() === GetOrganizationEarningHistoryAction::KIND_PAYOUTS) {
            unset($filters['counsellor']);
        }

        return $filters;
    }

    // What paging links carry: the filters, and the list only when it isn't the default.
    public function linkQuery(): array
    {
        return $this->kind() === GetOrganizationEarningHistoryAction::KIND_PAYOUTS
            ? [...$this->filters(), 'kind' => GetOrganizationEarningHistoryAction::KIND_PAYOUTS]
            : $this->filters();
    }

    public function historyFilters(): PaymentHistoryDTO
    {
        $filters = $this->filters();
        $from = $filters['from'] ?? null;
        $to = $filters['to'] ?? null;

        if ($this->kind() === GetOrganizationEarningHistoryAction::KIND_EARNINGS) {
            $from = $from ? Carbon::createFromFormat('!Y-m', $from)->startOfMonth()->toDateString() : null;
            $to = $to ? Carbon::createFromFormat('!Y-m', $to)->endOfMonth()->toDateString() : null;
        }

        return PaymentHistoryDTO::new()->fromArray([
            'kind' => $this->kind(),
            'from' => $from,
            'to' => $to,
            'status' => $filters['status'] ?? null,
            'counsellorId' => isset($filters['counsellor']) ? (int) $filters['counsellor'] : null,
            'page' => $this->validated('page') ? (int) $this->validated('page') : null,
        ]);
    }

    // Earnings: whole months (Y-m) within ApplyPaymentHistoryFiltersAction's years, `to` not before `from`.
    private function monthFilterRules(): array
    {
        $month = function (string $attribute, mixed $value, Closure $fail) {
            $year = is_string($value) && preg_match(self::MONTH, $value) ? (int) substr($value, 0, 4) : null;

            if (is_null($year) || $year < ApplyPaymentHistoryFiltersAction::MIN_YEAR || $year > ApplyPaymentHistoryFiltersAction::MAX_YEAR) {
                $fail(__('organizations.revenue.filters.invalid_month'));
            }
        };
        $notBeforeFrom = function (string $attribute, mixed $value, Closure $fail) {
            $from = $this->input('from');

            if (is_string($from) && preg_match(self::MONTH, $from) && is_string($value) && preg_match(self::MONTH, $value) && $value < $from) {
                $fail(__('payments.filters.to_before_from'));
            }
        };

        return [
            'from' => ['nullable', $month],
            'to' => ['nullable', $month, $notBeforeFrom],
        ];
    }

    private function isEarnings(): bool
    {
        return $this->requestedKind() === GetOrganizationEarningHistoryAction::KIND_EARNINGS;
    }

    // The kind asked for, before validation (the status and date rules depend on it; an unknown kind fails its own rule).
    // Read from input(), the same source as validated('kind') and the dates, so a JSON body can't make the rules and kind() disagree.
    private function requestedKind(): string
    {
        return $this->input('kind') === GetOrganizationEarningHistoryAction::KIND_PAYOUTS
            ? GetOrganizationEarningHistoryAction::KIND_PAYOUTS
            : GetOrganizationEarningHistoryAction::KIND_EARNINGS;
    }

    protected function getRedirectUrl()
    {
        return route('organizations.revenue', array_filter([
            'organizationId' => $this->route('organizationId'),
            'kind' => $this->requestedKind() === GetOrganizationEarningHistoryAction::KIND_PAYOUTS ? GetOrganizationEarningHistoryAction::KIND_PAYOUTS : null,
        ]));
    }
}
