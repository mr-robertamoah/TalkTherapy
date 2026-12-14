<?php

namespace App\Actions\PaymentHistory;

use App\Actions\Action;
use App\DTOs\PaymentHistoryDTO;
use App\Http\Resources\PaymentHistoryRowResource;
use Generator;
use Illuminate\Pagination\Cursor;
use Illuminate\Pagination\CursorPaginator;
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

    // Built here from integers or a date only -- never text a person typed -- so left as they are (S3: numbers stay numbers).
    private const NUMERIC_COLUMNS = ['date', 'gross', 'fee', 'fee_waived', 'net', 'amount', 'earnings'];

    // A UTF-8 byte order mark, written first so spreadsheet programs read the file as UTF-8 (names with accents).
    public const BOM = "\xEF\xBB\xBF";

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
        // The first chunk is read (and access checked) before the header, so a refusal comes before any output.
        $chunk = $this->chunk($dto, $kind, null);

        yield array_map(fn (string $column) => self::safe(__("earnings.columns.{$column}")), self::columns($kind));

        while (true) {
            foreach ($chunk->items() as $model) {
                yield self::cells((new PaymentHistoryRowResource($model))->resolve(), $kind);
            }

            if (! $chunk->hasMorePages()) {
                return;
            }

            $chunk = $this->chunk($dto, $kind, $chunk->nextCursor());
        }
    }

    // SCRUM-532 review: walked by keyset (created_at desc, id desc -- the list's own order), not by offset: no COUNT per
    // chunk, and a row added or changed while the file streams can't shift the rest into a duplicate or a gap.
    private function chunk(PaymentHistoryDTO $dto, string $kind, ?Cursor $cursor): CursorPaginator
    {
        $chunk = GetCounsellorEarningHistoryAction::new()->query($dto)->cursorPaginate(self::CHUNK, ['*'], 'cursor', $cursor);

        if ($kind === GetCounsellorEarningHistoryAction::KIND_EARNINGS) {
            GetCounsellorEarningHistoryAction::loadSubjects($chunk->getCollection());
        }

        return $chunk;
    }

    /**
     * One row's cells, in columns() order -- from the row the page itself is sent (PaymentHistoryRowResource).
     *
     * @return array<int, string>
     */
    public static function cells(array $row, string $kind): array
    {
        $values = [
            // The day in UTC, as the page shows it and as the date filter counts it.
            'date' => Carbon::parse($row['createdAt'])->utc()->toDateString(),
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

        // Amounts, dates and counts stay plain numbers a spreadsheet can add up; only text is guarded.
        return array_map(fn (string $column) => in_array($column, self::NUMERIC_COLUMNS, true) ? $values[$column] : self::safe($values[$column]), self::columns($kind));
    }

    // A cell a spreadsheet would read as a formula is prefixed with a quote, so it shows as text (OWASP's CSV injection
    // advice), including when the formula hides behind leading spaces or a byte order mark, starts with a full-width
    // = + - @ (some spreadsheets fold them), or follows a tab, carriage return or line feed.
    public static function safe(string $value): string
    {
        return preg_match('/^[\s\x{FEFF}]*[=+\-@\x{FF1D}\x{FF0B}\x{FF0D}\x{FF20}]|^[\t\r\n]/u', $value) ? "'".$value : $value;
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
