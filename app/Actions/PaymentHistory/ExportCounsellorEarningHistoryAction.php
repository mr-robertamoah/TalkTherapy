<?php

namespace App\Actions\PaymentHistory;

use App\Actions\Action;
use App\DTOs\PaymentHistoryDTO;
use App\Http\Resources\PaymentHistoryRowResource;
use Generator;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;

// SCRUM-532: a counsellor's own earnings or payouts as CSV rows -- the same rows (GetCounsellorEarningHistoryAction,
// with its access check) and the same fields, in the same order, as the earnings history page shows: the page takes
// its columns from columns() below, so the two can't drift apart. Amounts are major units ("90.00") with their own
// currency column, so a spreadsheet can add them up; the page shows them as "GHS 90.00".
//
// Every text cell is guarded against spreadsheet formula injection (safe()): nothing here is client free text, but a
// counsellor's name (in "Therapy with ...") is typed by a person.
class ExportCounsellorEarningHistoryAction extends Action
{
    public const EARNING_COLUMNS = ['date', 'description', 'paid_by', 'currency', 'gross', 'fee', 'fee_waived', 'net', 'status'];

    public const PAYOUT_COLUMNS = ['date', 'reference', 'currency', 'amount', 'status', 'earnings'];

    // Rows read per query while writing -- the history's own page cap.
    private const CHUNK = ApplyPaymentHistoryFiltersAction::MAX_PER_PAGE;

    /**
     * @return array<int, string>
     */
    public static function columns(?string $kind): array
    {
        return $kind === GetCounsellorEarningHistoryAction::KIND_PAYOUTS ? self::PAYOUT_COLUMNS : self::EARNING_COLUMNS;
    }

    /**
     * The header, then one array of cells per row, newest first.
     *
     * @return Generator<int, array<int, string>>
     */
    public function execute(PaymentHistoryDTO $dto): Generator
    {
        $kind = $dto->kind ?? GetCounsellorEarningHistoryAction::KIND_EARNINGS;
        // The first page is read (and access checked) before the header, so a refusal comes before any output.
        $paginator = $this->page($dto, 1);

        yield array_map(fn (string $column) => self::safe(__("earnings.columns.{$column}")), self::columns($kind));

        while (true) {
            foreach ($paginator->getCollection() as $model) {
                yield self::cells((new PaymentHistoryRowResource($model))->resolve(), $kind);
            }

            if ($paginator->currentPage() >= $paginator->lastPage()) {
                return;
            }

            $paginator = $this->page($dto, $paginator->currentPage() + 1);
        }
    }

    private function page(PaymentHistoryDTO $dto, int $page): LengthAwarePaginator
    {
        $dto->page = $page;
        $dto->perPage = self::CHUNK;

        return GetCounsellorEarningHistoryAction::new()->execute($dto);
    }

    /**
     * One row's cells, in columns() order -- from the row the page itself is sent (PaymentHistoryRowResource).
     *
     * @return array<int, string>
     */
    public static function cells(array $row, string $kind): array
    {
        $values = [
            'date' => Carbon::parse($row['createdAt'])->toDateString(),
            'description' => $row['subjectLabel'] ?? __('earnings.list.unknown_subject'),
            'paid_by' => ($row['paidByOrganization'] ?? false) ? __('earnings.paid_by.organisation') : __('earnings.paid_by.client'),
            'currency' => (string) $row['currency'],
            'gross' => self::money($row['grossAmount'] ?? null),
            'fee' => self::money($row['feeAmount'] ?? null),
            'fee_waived' => ($row['commissionFree'] ?? false) ? self::money($row['waivedFeeAmount'] ?? 0) : '',
            'net' => self::money($row['amount']),
            'amount' => self::money($row['amount']),
            'reference' => (string) ($row['reference'] ?? ''),
            'earnings' => (string) ($row['earningsCount'] ?? ''),
            'status' => self::status($row['status'], $kind),
        ];

        return array_map(fn (string $column) => self::safe($values[$column]), self::columns($kind));
    }

    // A cell a spreadsheet would read as a formula (= + - @, or a tab/carriage return before one) is prefixed with a
    // quote, so it shows as text (OWASP's CSV injection advice).
    public static function safe(string $value): string
    {
        return preg_match('/^[=+\-@\t\r]/', $value) ? "'".$value : $value;
    }

    private static function money(?int $minor): string
    {
        return is_null($minor) ? '' : number_format($minor / 100, 2, '.', '');
    }

    private static function status(string $status, string $kind): string
    {
        $key = ($kind === GetCounsellorEarningHistoryAction::KIND_PAYOUTS ? 'earnings.payout_status.' : 'earnings.status.').$status;
        $label = __($key);

        return $label === $key ? $status : $label;
    }
}
