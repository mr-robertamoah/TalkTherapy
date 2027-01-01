<?php

namespace App\Support;

// SCRUM-591: the one way the server writes an amount of money for a person to read -- emails, notifications, receipts
// and the words in an export -- the same as resources/js/Support/format.js formatMoney() shows it in English: the
// currency code in front, two decimals, thousands grouped ("GHS 1,500.00").
//
// A machine-readable CSV amount column is never formatted here: it stays a plain number a spreadsheet can add up
// (Csv::minorToMajor, "1500.00").
final class Money
{
    // An amount in minor units (pesewas, cents): 150000, 'GHS' -> "GHS 1,500.00".
    public static function format(int|float|string $minor, string $currency): string
    {
        return trim($currency.' '.self::amount($minor));
    }

    // As format(), or $none when the amount or the currency is missing.
    public static function formatOrNone(int|float|string|null $minor, ?string $currency, string $none = '--'): string
    {
        return is_null($minor) || ! is_numeric($minor) || ! $currency ? $none : self::format($minor, $currency);
    }

    // An amount kept in major units (a therapy's or group's price, a counsellor's listed rate): 1500, 'GHS' ->
    // "GHS 1,500.00".
    public static function formatMajor(int|float|string $major, string $currency): string
    {
        return self::format(self::toMinor($major), $currency);
    }

    // SCRUM-607: an amount typed in major units (500, 1500.5) as minor units (50000, 150050) -- how an amount that is
    // entered in cedis but stored like every other money column (compensation terms) is saved.
    public static function toMinor(int|float|string $major): int
    {
        return (int) round(((float) $major) * 100);
    }

    // SCRUM-608: the largest amount anyone may type into a money field, in major units (config('limits.max_price_major')).
    public static function maxMajor(): int
    {
        return (int) config('limits.max_price_major');
    }

    // The number alone, in minor units: 150000 -> "1,500.00" (format.js formatMoneyAmount()).
    public static function amount(int|float|string $minor): string
    {
        $major = ((float) $minor) / 100;

        // -0.0 (a zero refund) would otherwise show as "-0.00".
        return number_format($major == 0 ? 0 : $major, 2, '.', ',');
    }

    // What someone typed into an amount field: "1,500" and "1500" are the same amount (format.js parseMoneyInput()).
    // Only thousands grouped by commas is undone; anything else is returned as it came, for validation to refuse.
    public const GROUPED_AMOUNT = '/^-?\d{1,3}(,\d{3})+(\.\d*)?$/';

    // A plain number then becomes an int or a float (review: stored amounts stay numbers, as they always were -- never a
    // JSON string).
    public static function parseInput(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        $trimmed = trim($value);
        $plain = preg_match(self::GROUPED_AMOUNT, $trimmed) ? str_replace(',', '', $trimmed) : $trimmed;

        if (! preg_match('/^-?\d+(\.\d*)?$/', $plain)) {
            return $plain;
        }

        return str_contains($plain, '.') ? (float) $plain : (int) $plain;
    }
}
