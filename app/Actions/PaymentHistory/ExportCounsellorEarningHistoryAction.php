<?php

namespace App\Actions\PaymentHistory;

use App\Actions\Action;
use App\DTOs\PaymentHistoryDTO;
use App\Enums\CounsellorEarningStatusEnum;
use App\Enums\CounsellorPayoutStatusEnum;
use App\Http\Resources\PaymentHistoryRowResource;
use App\Support\Csv;
use Generator;
use Illuminate\Pagination\Cursor;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Support\Carbon;

// SCRUM-532: a counsellor's own earnings or payouts as CSV rows -- the same rows (GetCounsellorEarningHistoryAction,
// with its access check) and the same fields, in the same order, as the earnings history page shows: the page takes
// its columns from columns() below, so the two can't drift apart. Amounts are major units ("90.00") with their own
// currency column, so a spreadsheet can add them up; the page shows them as "GHS 90.00".
//
// Every text cell is guarded against spreadsheet formula injection by App\Support\Csv::cell (shared with the organisation
// exports, SCRUM-533). Labels are built from system data only, but one cell is text a person typed: the organisation
// name (`organisation`, SCRUM-542), entered by an organisation admin. It goes through Csv::cell like every text cell and
// must never be added to NUMERIC_COLUMNS, which skip the guard.
//
// SCRUM-565 (SCRUM-561 M3): real rows first, exactly as before. Rows made while payments were simulated follow in their
// own section -- a blank line, a line saying no real money moved, then the header again -- never among the real ones,
// so a spreadsheet's total of the first section is real money only (the user, 2026-12-27). With none, the file is
// unchanged. In that section a succeeded payout reads "Simulated: not sent" and a paid-out earning "Simulated: not paid".
class ExportCounsellorEarningHistoryAction extends Action
{
    // SCRUM-542: `organisation_share` and `organisation` -- a provider organisation's revenue share of the earning and who
    // took it; empty when none was taken (the page leaves them out then).
    public const EARNING_COLUMNS = ['date', 'description', 'paid_by', 'currency', 'gross', 'fee', 'fee_waived', 'organisation_share', 'organisation', 'net', 'status'];

    public const PAYOUT_COLUMNS = ['date', 'reference', 'currency', 'amount', 'status', 'earnings'];

    // Built here from integers or a date only -- never text a person typed -- so left as they are (S3: numbers stay numbers).
    private const NUMERIC_COLUMNS = ['date', 'gross', 'fee', 'fee_waived', 'organisation_share', 'net', 'amount', 'earnings'];

    // A UTF-8 byte order mark, written first so spreadsheet programs read the file as UTF-8 (names with accents).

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
        $chunk = $this->chunk($dto, $kind, null, simulated: false);

        yield $this->header($kind);

        yield from $this->rows($dto, $kind, $chunk, simulated: false);

        $chunk = $this->chunk($dto, $kind, null, simulated: true);

        if ($chunk->isEmpty()) {
            return;
        }

        yield [];
        yield [self::safe(__('earnings.simulated.csv_section'))];
        yield $this->header($kind);

        yield from $this->rows($dto, $kind, $chunk, simulated: true);
    }

    /**
     * @return array<int, string>
     */
    private function header(string $kind): array
    {
        return array_map(fn (string $column) => self::safe(__("earnings.columns.{$column}")), self::columns($kind));
    }

    // Every row of one section, from its first chunk on.
    private function rows(PaymentHistoryDTO $dto, string $kind, CursorPaginator $chunk, bool $simulated): Generator
    {
        while (true) {
            foreach ($chunk->items() as $model) {
                yield self::cells((new PaymentHistoryRowResource($model))->resolve(), $kind);
            }

            if (! $chunk->hasMorePages()) {
                return;
            }

            $chunk = $this->chunk($dto, $kind, $chunk->nextCursor(), $simulated);
        }
    }

    // SCRUM-532 review: walked by keyset (created_at desc, id desc -- the list's own order), not by offset: no COUNT per
    // chunk, and a row added or changed while the file streams can't shift the rest into a duplicate or a gap.
    private function chunk(PaymentHistoryDTO $dto, string $kind, ?Cursor $cursor, bool $simulated): CursorPaginator
    {
        $chunk = GetCounsellorEarningHistoryAction::new()->query($dto, $simulated)->cursorPaginate(self::CHUNK, ['*'], 'cursor', $cursor);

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
            'organisation_share' => self::hasOrganisationShare($row) ? self::money($row['organizationShareAmount']) : '',
            'organisation' => self::hasOrganisationShare($row) ? (string) ($row['organizationName'] ?? '') : '',
            'net' => self::money($row['amount']),
            'amount' => self::money($row['amount']),
            'reference' => (string) ($row['reference'] ?? ''),
            'earnings' => (string) ($row['earningsCount'] ?? ''),
            'status' => self::status($row['status'], $kind, (bool) ($row['isSimulated'] ?? false)),
        ];

        // Amounts, dates and counts stay plain numbers a spreadsheet can add up; only text is guarded.
        return array_map(fn (string $column) => in_array($column, self::NUMERIC_COLUMNS, true) ? $values[$column] : self::safe($values[$column]), self::columns($kind));
    }

    // A cell a spreadsheet would read as a formula is prefixed with a quote, so it shows as text (OWASP's CSV injection
    // advice), including when the formula hides behind leading spaces or a byte order mark, starts with a full-width
    // = + - @ (some spreadsheets fold them), or follows a tab, carriage return or line feed.
    public static function safe(string $value): string
    {
        return Csv::cell($value);
    }

    private static function hasOrganisationShare(array $row): bool
    {
        return ($row['organizationShareAmount'] ?? 0) > 0;
    }

    private static function money(?int $minor): string
    {
        return Csv::minorToMajor($minor);
    }

    private static function status(string $status, string $kind, bool $simulated = false): string
    {
        // SCRUM-565: never "Succeeded" or "Paid out" for money that never moved.
        if ($simulated && $kind === GetCounsellorEarningHistoryAction::KIND_PAYOUTS && $status === CounsellorPayoutStatusEnum::succeeded->value) {
            return __('earnings.simulated.payout');
        }

        if ($simulated && $kind !== GetCounsellorEarningHistoryAction::KIND_PAYOUTS && $status === CounsellorEarningStatusEnum::paidOut->value) {
            return __('earnings.simulated.paid_out');
        }

        $key = ($kind === GetCounsellorEarningHistoryAction::KIND_PAYOUTS ? 'earnings.payout_status.' : 'earnings.status.').$status;
        $label = __($key);

        return $label === $key ? $status : $label;
    }
}
