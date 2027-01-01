<?php

use App\Support\Money;

// SCRUM-591: App\Support\Money -- the server's money text, matching resources/js/Support/format.js in English.

test('an amount in minor units reads "GHS 1,500.00": code in front, two decimals, thousands grouped', function (int|float|string $minor, string $expected) {
    expect(Money::format($minor, 'GHS'))->toBe($expected);
})->with([
    'fifty' => [5000, 'GHS 50.00'],
    'zero' => [0, 'GHS 0.00'],
    'negative zero' => [-0.0, 'GHS 0.00'],
    'a few pesewas' => [5, 'GHS 0.05'],
    'negative' => [-250, 'GHS -2.50'],
    'thousands' => [150000, 'GHS 1,500.00'],
    'thousands and pesewas' => [123456, 'GHS 1,234.56'],
    'millions' => [123456789, 'GHS 1,234,567.89'],
    'negative millions' => [-123456789, 'GHS -1,234,567.89'],
    'a numeric string' => ['150000', 'GHS 1,500.00'],
]);

test('the number alone matches format.js formatMoneyAmount', function () {
    expect(Money::amount(150000))->toBe('1,500.00')
        ->and(Money::amount(99999))->toBe('999.99');
});

test('an amount kept in major units reads the same as its minor-unit twin', function () {
    expect(Money::formatMajor(1500, 'GHS'))->toBe('GHS 1,500.00')
        ->and(Money::formatMajor('1500.5', 'USD'))->toBe('USD 1,500.50')
        ->and(Money::formatMajor(0.1 + 0.2, 'GHS'))->toBe('GHS 0.30');
});

test('formatOrNone says "--" without an amount or a currency', function () {
    expect(Money::formatOrNone(null, 'GHS'))->toBe('--')
        ->and(Money::formatOrNone(5000, null))->toBe('--')
        ->and(Money::formatOrNone(5000, ''))->toBe('--')
        ->and(Money::formatOrNone(5000, 'GHS'))->toBe('GHS 50.00');
});

test('typed amounts: "1,500" and "1500" are the same number; anything else is left for validation', function (mixed $typed, mixed $expected) {
    expect(Money::parseInput($typed))->toBe($expected);
})->with([
    'grouped' => ['1,500', 1500],
    'plain' => ['1500', 1500],
    'grouped with decimals and spaces' => [' 1,234,567.50 ', 1234567.5],
    'decimals' => ['0.5', 0.5],
    'not thousands grouping' => ['1,5', '1,5'],
    'a decimal comma' => ['15,00', '15,00'],
    'words' => ['abc', 'abc'],
    'empty' => ['', ''],
    'a number' => [1500, 1500],
    'null' => [null, null],
]);

test('formatOrNone takes its own "none" text', function () {
    expect(Money::formatOrNone(null, 'GHS', 'an unknown amount'))->toBe('an unknown amount')
        ->and(Money::formatOrNone(150000, 'GHS', 'an unknown amount'))->toBe('GHS 1,500.00');
});
