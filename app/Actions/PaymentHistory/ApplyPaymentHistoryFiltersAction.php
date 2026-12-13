<?php

namespace App\Actions\PaymentHistory;

use App\Actions\Action;
use App\DTOs\PaymentHistoryDTO;
use App\Enums\PaginationEnum;
use App\Exceptions\PaymentHistoryException;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Throwable;

// SCRUM-529: the filters and paging every payment-history list shares (client, counsellor, organisation) -- one place,
// so a date range or status means the same thing on every screen. Newest first, id as the tie-break so paging is
// stable when rows share a timestamp.
class ApplyPaymentHistoryFiltersAction extends Action
{
    public const MAX_PER_PAGE = 50;

    /**
     * @param  array<int, string>  $statuses  the statuses this list's rows can have -- anything else is refused
     */
    public function execute(Builder $query, ?PaymentHistoryDTO $dto, array $statuses): LengthAwarePaginator
    {
        $table = $query->getModel()->getTable();
        $from = $this->date($dto?->from, 'from')?->startOfDay();
        $to = $this->date($dto?->to, 'to')?->endOfDay();

        if ($from && $to && $from->gt($to)) {
            throw new PaymentHistoryException('The start date must be on or before the end date.', 422);
        }

        if (! is_null($dto?->status) && ! in_array($dto->status, $statuses, true)) {
            throw new PaymentHistoryException('That is not a status these payments can have.', 422);
        }

        $currency = is_null($dto?->currency) ? null : strtoupper($dto->currency);

        if (! is_null($currency) && ! preg_match('/^[A-Z]{3}$/', $currency)) {
            throw new PaymentHistoryException('A currency is a three-letter code, like GHS.', 422);
        }

        $perPage = min(max($dto?->perPage ?? PaginationEnum::preferencesPagination->value, 1), self::MAX_PER_PAGE);

        return $query
            ->when($from, fn ($query) => $query->where("{$table}.created_at", '>=', $from))
            ->when($to, fn ($query) => $query->where("{$table}.created_at", '<=', $to))
            ->when($dto?->status, fn ($query) => $query->where("{$table}.status", $dto->status))
            ->when($currency, fn ($query) => $query->where("{$table}.currency", $currency))
            ->orderByDesc("{$table}.created_at")
            ->orderByDesc("{$table}.id")
            ->paginate($perPage, ['*'], 'page', $dto?->page);
    }

    private function date(CarbonInterface|string|null $value, string $name): ?CarbonInterface
    {
        if (is_null($value) || $value === '') {
            return null;
        }

        if ($value instanceof CarbonInterface) {
            return $value->copy();
        }

        try {
            return Carbon::parse($value);
        } catch (Throwable) {
            throw new PaymentHistoryException("The {$name} date is not a date.", 422);
        }
    }
}
