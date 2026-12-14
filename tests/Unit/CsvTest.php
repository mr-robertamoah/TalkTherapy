<?php

use App\Support\Csv;

// SCRUM-533: App\Support\Csv -- the shared CSV writer and its formula-injection guard.

test('a cell a spreadsheet would run as a formula gets a leading apostrophe', function (string $value) {
    expect(Csv::cell($value))->toBe("'".$value);
})->with([
    'equals' => ['=SUM(A1:A2)'],
    'plus' => ['+cmd'],
    'minus text' => ['-cmd|calc'],
    'at' => ['@SUM(A1)'],
    'leading space' => ['  =1+1'],
    'leading byte-order mark' => ["\u{FEFF}=1+1"],
    'fullwidth equals' => ['＝1+1'],
    'fullwidth plus' => ['＋1'],
    'fullwidth minus' => ['－1'],
    'fullwidth at' => ['＠x'],
    'tab' => ["\tx"],
    'carriage return' => ["\rx"],
    'line feed' => ["\nx"],
]);

test('plain numbers, negative ones included, stay numbers; ordinary text is untouched', function () {
    expect(Csv::cell('-12.50'))->toBe('-12.50')
        ->and(Csv::cell('-3'))->toBe('-3')
        ->and(Csv::cell('120.00'))->toBe('120.00')
        ->and(Csv::cell(42))->toBe('42')
        ->and(Csv::cell('Dr. Ama Mensah'))->toBe('Dr. Ama Mensah')
        ->and(Csv::cell('Therapy with =x'))->toBe('Therapy with =x')
        ->and(Csv::cell(null))->toBe('')
        ->and(Csv::cell(''))->toBe('');
});

test('minor units become a plain major-unit number', function () {
    expect(Csv::minorToMajor(12345))->toBe('123.45')
        ->and(Csv::minorToMajor(0))->toBe('0.00')
        ->and(Csv::minorToMajor(-150))->toBe('-1.50')
        ->and(Csv::minorToMajor(null))->toBe('');
});

test('write() starts with a byte-order mark, quotes per RFC 4180 and guards every cell, headers included', function () {
    $csv = Csv::write(['Name', '=Header'], [['Dr. "Quoted", Name', '=HYPERLINK("x")'], ['back\\slash', '-5']]);

    expect(str_starts_with($csv, "\xEF\xBB\xBF"))->toBeTrue()
        ->and(substr($csv, 3))->toBe("Name,'=Header\n\"Dr. \"\"Quoted\"\", Name\",\"'=HYPERLINK(\"\"x\"\")\"\nback\\slash,-5\n");
});
