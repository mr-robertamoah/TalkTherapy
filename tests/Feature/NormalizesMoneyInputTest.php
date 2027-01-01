<?php

use App\Http\Requests\Concerns\NormalizesMoneyInput;
use App\Http\Requests\CreateTherapyRequest;
use App\Http\Requests\SetCounsellorPricingRequest;
use App\Http\Requests\UpdateMinimumPayoutAmountsRequest;
use Illuminate\Foundation\Http\FormRequest;
use Symfony\Component\Finder\Finder;

// SCRUM-591 (review): every FormRequest using NormalizesMoneyInput reads "1,500" as 1500 in each of its MONEY_FIELDS --
// including one that defines its own prepareForValidation() (it must call normalizeMoneyInput()). Found by scanning
// app/Http/Requests, so a new request using the trait is covered without being listed here.

/** @return array<int, class-string<FormRequest>> */
function nmiRequestsUsingTheTrait(): array
{
    $classes = [];
    foreach (Finder::create()->files()->in(app_path('Http/Requests'))->name('*.php') as $file) {
        $class = 'App\\Http\\Requests\\'.str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname());
        if (class_exists($class) && in_array(NormalizesMoneyInput::class, class_uses_recursive($class), true)) {
            $classes[] = $class;
        }
    }

    return $classes;
}

test('the scan finds the requests that take amounts', function () {
    expect(nmiRequestsUsingTheTrait())->toContain(
        CreateTherapyRequest::class,
        SetCounsellorPricingRequest::class,
        UpdateMinimumPayoutAmountsRequest::class,
    );
});

test('every request using the trait reads "1,500" as 1500 in each of its money fields', function () {
    foreach (nmiRequestsUsingTheTrait() as $class) {
        $fields = (new ReflectionClassConstant($class, 'MONEY_FIELDS'))->getValue();
        $input = [];
        foreach ($fields as $field) {
            data_set($input, str_replace('.*.', '.0.', $field), '1,500');
        }

        $request = $class::create('/', 'POST', $input);
        (new ReflectionMethod($request, 'prepareForValidation'))->invoke($request);

        foreach ($fields as $field) {
            expect(data_get($request->all(), str_replace('.*.', '.0.', $field)))->toBe(1500, "{$class}: {$field}");
        }
    }
});
