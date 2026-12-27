<?php

use App\Models\Counsellor;
use App\Models\CounsellorEarning;
use App\Models\OrganizationInvoice;
use App\Models\OrganizationPayoutAccount;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use App\Traits\Simulatable;
use Illuminate\Database\UniqueConstraintViolationException;

// SCRUM-561 (TT-7.12): is_simulated on the money tables -- read through local scopes only (no global scope), cast to a
// boolean, false unless a record is made simulated. Helpers are file-local and smbl-prefixed (--parallel).

const SMBL_MODELS = [
    'App\\Models\\CounsellorEarning',
    'App\\Models\\CounsellorPayout',
    'App\\Models\\CounsellorPayoutAccount',
    'App\\Models\\OrganizationEarning',
    'App\\Models\\OrganizationInvoice',
    'App\\Models\\OrganizationPaymentInstrument',
    'App\\Models\\OrganizationPayout',
    'App\\Models\\OrganizationPayoutAccount',
    'App\\Models\\Refund',
    'App\\Models\\Transaction',
];

function smblTransaction(array $attributes = []): Transaction
{
    return Transaction::factory()->create(['for_type' => Therapy::class, 'for_id' => Therapy::factory()->create()->id, ...$attributes]);
}

test('the money models are simulatable', function () {
    $simulatable = collect(glob(app_path('Models/*.php')))
        ->map(fn (string $path) => 'App\\Models\\'.basename($path, '.php'))
        ->filter(fn (string $class) => in_array(Simulatable::class, class_uses_recursive($class), true))
        ->values()
        ->all();

    expect($simulatable)->toEqualCanonicalizing(SMBL_MODELS);
});

test('a money record is real unless made simulated, and reads as a boolean', function (string $model) {
    $record = new $model;

    expect($record->is_simulated)->toBeFalse()
        ->and($record->getCasts()['is_simulated'])->toBe('boolean')
        ->and((new $model)->forceFill(['is_simulated' => 1])->is_simulated)->toBeTrue();
})->with(SMBL_MODELS);

test('a record made real reads false before and after it is read back, and one made simulated reads true', function () {
    $real = smblTransaction();
    $simulated = smblTransaction(['is_simulated' => true]);

    expect($real->is_simulated)->toBeFalse()
        ->and($real->fresh()->is_simulated)->toBeFalse()
        ->and($simulated->fresh()->is_simulated)->toBeTrue();
});

test('the scopes split real and simulated rows, and nothing hides simulated rows by default', function () {
    $real = smblTransaction();
    $simulated = smblTransaction(['is_simulated' => true]);

    expect(Transaction::query()->whereReal()->pluck('id')->all())->toBe([$real->id])
        ->and(Transaction::query()->whereSimulated()->pluck('id')->all())->toBe([$simulated->id])
        ->and(Transaction::query()->whereSimulation(true)->pluck('id')->all())->toBe([$simulated->id])
        ->and(Transaction::query()->whereSimulation(false)->pluck('id')->all())->toBe([$real->id])
        ->and(Transaction::query()->count())->toBe(2)
        ->and(Transaction::find($simulated->id))->not->toBeNull();
});

test('the scopes qualify the column, so they work across a join', function () {
    $earning = CounsellorEarning::factory()->create(['transaction_id' => smblTransaction()->id, 'counsellor_id' => Counsellor::factory()->create(['user_id' => User::factory()])->id]);

    $found = CounsellorEarning::query()
        ->join('transactions', 'transactions.id', '=', 'counsellor_earnings.transaction_id')
        ->whereReal()
        ->pluck('counsellor_earnings.id')
        ->all();

    expect($found)->toBe([$earning->id]);
});

test('a guarded-only model keeps every other attribute mass-assignable', function () {
    $account = new OrganizationPayoutAccount(['bank_name' => 'Smbl Bank', 'is_simulated' => true]);

    expect($account->bank_name)->toBe('Smbl Bank')
        ->and($account->is_simulated)->toBeTrue()
        ->and($account->getFillable())->toBe([]);
});

test('a period can have a real and a simulated invoice, but never two of either', function () {
    $real = OrganizationInvoice::factory()->create();
    $key = ['organization_id' => $real->organization_id, 'currency' => $real->currency, 'period_start' => $real->period_start->toDateString(), 'period_end' => $real->period_end->toDateString()];

    OrganizationInvoice::factory()->create([...$key, 'is_simulated' => true]);
    expect(OrganizationInvoice::query()->count())->toBe(2);

    expect(fn () => OrganizationInvoice::factory()->create([...$key, 'is_simulated' => true]))->toThrow(UniqueConstraintViolationException::class);
    expect(fn () => OrganizationInvoice::factory()->create($key))->toThrow(UniqueConstraintViolationException::class);
});
