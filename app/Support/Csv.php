<?php

namespace App\Support;

// SCRUM-533: the one way the app writes a CSV a person will open in a spreadsheet -- UTF-8 with a byte-order mark (so
// Excel reads names that aren't ASCII), RFC 4180 quoting (no backslash escape), and every cell guarded against formula
// injection (OWASP "CSV injection"): a cell a spreadsheet would run as a formula gets a leading apostrophe, so it shows
// as text. SCRUM-532's earnings export streams through put().
class Csv
{
    // Written first, so Excel reads names that aren't ASCII.
    public const BOM = "\xEF\xBB\xBF";

    // A formula's first character, after any leading whitespace or byte-order mark -- including the fullwidth forms
    // (＝ ＋ － ＠) some spreadsheets fold to ASCII -- or a tab, carriage return or line feed first.
    private const FORMULA = '/^[\s\x{FEFF}]*[=+\-@\x{FF1D}\x{FF0B}\x{FF0D}\x{FF20}]|^[\t\r\n]/u';

    // A plain number (an amount, possibly negative) stays a number: it can't run, and a spreadsheet must still add it up.
    private const NUMBER = '/^-?\d+(\.\d+)?$/';

    public static function cell(mixed $value): string
    {
        $value = (string) ($value ?? '');

        if ($value === '' || preg_match(self::NUMBER, $value)) {
            return $value;
        }

        // A string that isn't valid UTF-8 can't be matched with /u -- guard it anyway.
        $formula = preg_match(self::FORMULA, $value);

        return $formula === 0 ? $value : "'".$value;
    }

    // Minor units (pesewas, cents) as a plain major-unit number: 12345 -> "123.45"; '' for none.
    // SCRUM-591: deliberately ungrouped (no thousands commas, no currency code) -- these are the machine-readable amount
    // columns a spreadsheet adds up: the counsellor earnings export's gross, fee, fee_waived, organisation_share, net,
    // amount and earnings (ExportCounsellorEarningHistoryAction::NUMERIC_COLUMNS), and the organisation reconciliation
    // export's total, share, fee, waived, amount and net (OrganizationReconciliationCsv), each beside its own currency
    // column. Money written as words for a person (a refunds cell) goes through App\Support\Money instead.
    public static function minorToMajor(?int $minor): string
    {
        return is_null($minor) ? '' : number_format($minor / 100, 2, '.', '');
    }

    /**
     * @param  array<int, string>  $headers
     * @param  iterable<int, array<int, mixed>>  $rows  each row's cells, in the headers' order
     */
    public static function write(array $headers, iterable $rows): string
    {
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, self::BOM);
        self::put($handle, $headers);

        foreach ($rows as $row) {
            self::put($handle, $row);
        }

        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }

    // One guarded row onto an open stream -- for an export streamed as it is read (SCRUM-532), rather than built whole.
    public static function put($handle, array $cells): void
    {
        fputcsv($handle, array_map(fn ($cell) => self::cell($cell), array_values($cells)), ',', '"', '');
    }
}
