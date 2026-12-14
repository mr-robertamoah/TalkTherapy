<?php

namespace App\Http\Requests;

use App\Actions\PaymentHistory\ApplyPaymentHistoryFiltersAction;
use App\DTOs\PaymentHistoryDTO;
use App\Enums\OrganizationReconciliationStatusEnum;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// SCRUM-533: the organisation reconciliation page's filters, shared by the page, its two JSON lists and the CSV export,
// so each reads the same rows -- inclusive days (Y-m-d), one status code (OrganizationReconciliationStatusEnum) and a
// counsellor id. Who may see the rows is decided by the actions (this organisation's admins only); the counsellor is a
// filter on those rows, never an access check. A bad filter sends a browser visit to the page without its filters, with
// the error (a JSON request gets a 422).
class OrganizationReconciliationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $date = ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.ApplyPaymentHistoryFiltersAction::MIN_YEAR.'-01-01', 'before_or_equal:'.ApplyPaymentHistoryFiltersAction::MAX_YEAR.'-12-31'];

        return [
            'from' => $date,
            'to' => [...$date, Rule::when((bool) $this->query('from'), 'after_or_equal:from')],
            'status' => ['nullable', 'string', Rule::in(OrganizationReconciliationStatusEnum::values())],
            'counsellor' => ['nullable', 'integer', 'min:1', 'max:2147483647'],
            'page' => ['nullable', 'integer', 'min:1', 'max:100000'],
        ];
    }

    public function messages(): array
    {
        return [
            'from.date_format' => __('organizations.reconciliation.filters.invalid_date'),
            'to.date_format' => __('organizations.reconciliation.filters.invalid_date'),
            'to.after_or_equal' => __('organizations.reconciliation.filters.to_before_from'),
            'status.in' => __('organizations.reconciliation.filters.invalid_status'),
            'counsellor.integer' => __('organizations.reconciliation.filters.invalid_counsellor'),
            'counsellor.min' => __('organizations.reconciliation.filters.invalid_counsellor'),
            'counsellor.max' => __('organizations.reconciliation.filters.invalid_counsellor'),
        ];
    }

    // The filters as the page shows them back, and as paging links carry them (only the ones given).
    public function filters(): array
    {
        return array_filter($this->safe()->only(['from', 'to', 'status', 'counsellor']), fn ($value) => ! is_null($value) && $value !== '');
    }

    public function chargeFilters(): PaymentHistoryDTO
    {
        return $this->dto($this->statusCode()?->transactionStatuses());
    }

    public function invoiceFilters(): PaymentHistoryDTO
    {
        return $this->dto($this->statusCode()?->invoiceStatuses());
    }

    private function statusCode(): ?OrganizationReconciliationStatusEnum
    {
        return OrganizationReconciliationStatusEnum::tryFrom((string) ($this->filters()['status'] ?? ''));
    }

    private function dto(?array $statuses): PaymentHistoryDTO
    {
        $filters = $this->filters();

        return PaymentHistoryDTO::new()->fromArray([
            'from' => $filters['from'] ?? null,
            'to' => $filters['to'] ?? null,
            'statuses' => $statuses,
            'counsellorId' => isset($filters['counsellor']) ? (int) $filters['counsellor'] : null,
            'page' => $this->validated('page') ? (int) $this->validated('page') : null,
        ]);
    }

    protected function getRedirectUrl()
    {
        return route('organizations.reconciliation', ['organizationId' => $this->route('organizationId')]);
    }
}
