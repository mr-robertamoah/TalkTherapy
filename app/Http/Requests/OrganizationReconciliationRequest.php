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
//
// SCRUM-566 (SCRUM-561): `simulated` picks which of the page's sections a JSON list pages through -- the real rows
// (default) or the simulated ones. It isn't one of the filters: the page always shows both sections.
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
            'simulated' => ['nullable', 'boolean'],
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

    // What a section's paging links carry: the filters, and `simulated` for the simulated section's.
    public function pagingQuery(?bool $simulated = null): array
    {
        return $this->filters() + (($simulated ?? $this->boolean('simulated')) ? ['simulated' => 1] : []);
    }

    // $simulated: which section's rows (null: the one the request asks for -- real unless `simulated` is given).
    public function chargeFilters(?bool $simulated = null): PaymentHistoryDTO
    {
        return $this->dto($this->statusCode()?->transactionStatuses(), $simulated);
    }

    public function invoiceFilters(?bool $simulated = null): PaymentHistoryDTO
    {
        return $this->dto($this->statusCode()?->invoiceStatuses(), $simulated);
    }

    private function statusCode(): ?OrganizationReconciliationStatusEnum
    {
        return OrganizationReconciliationStatusEnum::tryFrom((string) ($this->filters()['status'] ?? ''));
    }

    private function dto(?array $statuses, ?bool $simulated): PaymentHistoryDTO
    {
        $filters = $this->filters();

        return PaymentHistoryDTO::new()->fromArray([
            'from' => $filters['from'] ?? null,
            'to' => $filters['to'] ?? null,
            'statuses' => $statuses,
            'counsellorId' => isset($filters['counsellor']) ? (int) $filters['counsellor'] : null,
            'page' => $this->validated('page') ? (int) $this->validated('page') : null,
            'simulated' => $simulated ?? $this->boolean('simulated'),
        ]);
    }

    protected function getRedirectUrl()
    {
        return route('organizations.reconciliation', ['organizationId' => $this->route('organizationId')]);
    }
}
