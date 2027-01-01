<?php

use App\Enums\TherapyPaymentTypeEnum;
use App\Enums\TherapyPerPaymentEnum;
use App\Enums\TherapySessionTypeEnum;
use App\Http\Requests\CreateGroupTherapyRequest;
use App\Http\Requests\CreateOrganizationCounsellorCompensationRequest;
use App\Http\Requests\CreateTherapyRequest;
use App\Http\Requests\SetCounsellorPricingRequest;
use App\Http\Requests\UpdateGroupTherapyRequest;
use App\Http\Requests\UpdateMinimumPayoutAmountsRequest;
use App\Http\Requests\UpdateTherapyRequest;
use App\Models\Therapy;
use App\Models\User;
use Illuminate\Support\Facades\Validator;

// SCRUM-608: every amount people type -- a therapy's or group's price, a counsellor's listed rate, compensation terms, a
// minimum payout -- is refused below 0 (below or at 0 where a price is needed), past two decimals and above the one ceiling,
// config('limits.max_price_major'), in plain words. A free therapy still needs no price.

beforeEach(function () {
    config(['limits.max_price_major' => 1000000]);
});

/** The field errors $class gives $input, as the request would validate it. */
function milErrors(string $class, array $input): array
{
    $request = $class::create('/', 'POST', $input);
    (new ReflectionMethod($request, 'prepareForValidation'))->invoke($request);

    return Validator::make($request->all(), $request->rules(), $request->messages())->errors()->toArray();
}

function milPaidTherapy(array $overrides = []): array
{
    return [
        'name' => 'Priced therapy',
        'backgroundStory' => 'Some background.',
        'anonymous' => 0,
        'allowInPerson' => 0,
        'public' => 1,
        'sessionType' => TherapySessionTypeEnum::once->value,
        'paymentType' => TherapyPaymentTypeEnum::paid->value,
        'per' => TherapyPerPaymentEnum::therapy->value,
        'currency' => 'GHS',
        'amount' => 150,
        'maxSessions' => 1,
        ...$overrides,
    ];
}

const MIL_ABOVE_ZERO = 'Enter an amount above 0.';
const MIL_NOT_NEGATIVE = 'The amount can\'t be below 0.';
const MIL_TOO_LARGE = 'Enter an amount of 1,000,000 or less.';
const MIL_TOO_MANY_DECIMALS = 'Use at most two decimal places.';

test('a paid therapy\'s price must be above 0 and at most the ceiling', function (mixed $amount, ?string $message) {
    $user = User::factory()->adult()->create();

    $response = $this->actingAs($user)->postJson(route('api.therapies.create'), milPaidTherapy(['amount' => $amount]));

    if ($message) {
        $response->assertUnprocessable()->assertJsonValidationErrors(['amount' => $message]);
        expect(Therapy::where('name', 'Priced therapy')->exists())->toBeFalse();
    } else {
        $response->assertSuccessful();
        expect(Therapy::where('name', 'Priced therapy')->sole()->payment_data['amount'])->toEqual(1000000);
    }
})->with([
    'negative' => [-10, MIL_ABOVE_ZERO],
    'a fraction of a pesewa' => [0.001, MIL_TOO_MANY_DECIMALS],
    'zero' => [0, MIL_ABOVE_ZERO],
    'too large' => ['1,000,000.01', MIL_TOO_LARGE],
    'at the ceiling' => ['1,000,000', null],
]);

test('a free therapy still needs no price, and its 0 is fine', function () {
    $user = User::factory()->adult()->create();

    $this->actingAs($user)->postJson(route('api.therapies.create'), milPaidTherapy([
        'paymentType' => TherapyPaymentTypeEnum::free->value, 'per' => null, 'currency' => null, 'amount' => 0, 'inPersonAmount' => 0,
    ]))->assertSuccessful();

    expect(milErrors(CreateTherapyRequest::class, milPaidTherapy(['paymentType' => TherapyPaymentTypeEnum::free->value, 'amount' => null])))
        ->not->toHaveKey('amount');
});

test('the create requests check the price and the in-person price', function (string $class) {
    $perSession = ['per' => TherapyPerPaymentEnum::session->value, 'allowInPerson' => 1, 'sessionType' => TherapySessionTypeEnum::periodic->value];

    expect(milErrors($class, milPaidTherapy(['amount' => -1])))->toHaveKey('amount', [MIL_ABOVE_ZERO])
        ->and(milErrors($class, milPaidTherapy(['amount' => 0.001])))->toHaveKey('amount', [MIL_TOO_MANY_DECIMALS])
        ->and(milErrors($class, milPaidTherapy(['paymentType' => TherapyPaymentTypeEnum::free->value, 'amount' => -1])))->toHaveKey('amount', [MIL_NOT_NEGATIVE])
        ->and(milErrors($class, milPaidTherapy(['amount' => 0])))->toHaveKey('amount', [MIL_ABOVE_ZERO])
        ->and(milErrors($class, milPaidTherapy(['amount' => 1000001])))->toHaveKey('amount', [MIL_TOO_LARGE])
        ->and(milErrors($class, milPaidTherapy(['amount' => '1,500.50'])))->not->toHaveKey('amount')
        ->and(milErrors($class, milPaidTherapy([...$perSession, 'inPersonAmount' => 0])))->toHaveKey('inPersonAmount', [MIL_ABOVE_ZERO])
        ->and(milErrors($class, milPaidTherapy([...$perSession, 'inPersonAmount' => 2000000])))->toHaveKey('inPersonAmount', [MIL_TOO_LARGE])
        ->and(milErrors($class, milPaidTherapy([...$perSession, 'inPersonAmount' => 200])))->not->toHaveKey('inPersonAmount')
        // Paid per therapy, the form sends an in-person price of 0: it isn't asked for, so that's fine.
        ->and(milErrors($class, milPaidTherapy(['inPersonAmount' => 0])))->not->toHaveKey('inPersonAmount');
})->with(['therapy' => [CreateTherapyRequest::class], 'group' => [CreateGroupTherapyRequest::class]]);

test('the update requests refuse below 0 and above the ceiling', function (string $class) {
    foreach (['amount', 'inPersonAmount'] as $field) {
        expect(milErrors($class, [$field => -1]))->toHaveKey($field, [MIL_NOT_NEGATIVE])
            ->and(milErrors($class, [$field => 1000001]))->toHaveKey($field, [MIL_TOO_LARGE])
            ->and(milErrors($class, [$field => 0.001]))->toHaveKey($field, [MIL_TOO_MANY_DECIMALS])
            ->and(milErrors($class, [$field => 250]))->not->toHaveKey($field);
    }
})->with(['therapy' => [UpdateTherapyRequest::class], 'group' => [UpdateGroupTherapyRequest::class]]);

test('updating a paid therapy\'s price never leaves it at 0 or below, and a normal price is saved', function () {
    $client = User::factory()->adult()->create();
    $therapy = Therapy::factory()->create([
        'addedby_type' => User::class,
        'addedby_id' => $client->id,
        'public' => true,
        'session_type' => TherapySessionTypeEnum::once->value,
        'payment_type' => TherapyPaymentTypeEnum::paid->value,
        'payment_data' => ['per' => TherapyPerPaymentEnum::therapy->value, 'amount' => 100, 'currency' => 'GHS'],
    ]);

    $this->actingAs($client)->patchJson(route('api.therapies.update', ['therapyId' => $therapy->id]), ['amount' => -5])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['amount' => MIL_NOT_NEGATIVE]);
    // An empty or 0 price on an edit means "unchanged" (TherapyController::updateTherapy) -- it is never saved.
    $this->actingAs($client)->patchJson(route('api.therapies.update', ['therapyId' => $therapy->id]), ['amount' => 0]);
    expect($therapy->refresh()->payment_data['amount'])->toEqual(100);

    $this->actingAs($client)->patchJson(route('api.therapies.update', ['therapyId' => $therapy->id]), ['amount' => '1,200'])
        ->assertSuccessful();
    expect($therapy->refresh()->payment_data['amount'])->toEqual(1200);
});

test('a counsellor\'s listed rate must be above 0 and at most the ceiling', function () {
    $row = fn ($amount) => ['pricings' => [['amount' => $amount, 'currency' => 'GHS']]];

    expect(milErrors(SetCounsellorPricingRequest::class, $row(-5)))->toHaveKey('pricings.0.amount', [MIL_ABOVE_ZERO])
        ->and(milErrors(SetCounsellorPricingRequest::class, $row(0)))->toHaveKey('pricings.0.amount', [MIL_ABOVE_ZERO])
        ->and(milErrors(SetCounsellorPricingRequest::class, $row('1,000,001')))->toHaveKey('pricings.0.amount', [MIL_TOO_LARGE])
        ->and(milErrors(SetCounsellorPricingRequest::class, $row('1,500')))->not->toHaveKey('pricings.0.amount');
});

test('compensation terms must be above 0 and at most the ceiling', function () {
    $fixed = fn ($amount) => ['type' => 'FIXED', 'amount' => $amount, 'currency' => 'GHS'];

    expect(milErrors(CreateOrganizationCounsellorCompensationRequest::class, $fixed(-5)))->toHaveKey('amount', [MIL_ABOVE_ZERO])
        ->and(milErrors(CreateOrganizationCounsellorCompensationRequest::class, $fixed(0)))->toHaveKey('amount', [MIL_ABOVE_ZERO])
        ->and(milErrors(CreateOrganizationCounsellorCompensationRequest::class, $fixed(1000001)))->toHaveKey('amount', [MIL_TOO_LARGE])
        ->and(milErrors(CreateOrganizationCounsellorCompensationRequest::class, $fixed('500')))->not->toHaveKey('amount');
});

test('a minimum payout may be 0 but not below it, nor above the ceiling', function () {
    $amounts = fn ($amount) => ['amounts' => collect(config('currencies.supported'))->map(fn ($currency) => ['currency' => $currency, 'amount' => $amount])->all()];

    expect(milErrors(UpdateMinimumPayoutAmountsRequest::class, $amounts(-1)))->toHaveKey('amounts.0.amount', [MIL_NOT_NEGATIVE])
        ->and(milErrors(UpdateMinimumPayoutAmountsRequest::class, $amounts(1000001)))->toHaveKey('amounts.0.amount', [MIL_TOO_LARGE])
        ->and(milErrors(UpdateMinimumPayoutAmountsRequest::class, $amounts(0.001)))->toHaveKey('amounts.0.amount', [MIL_TOO_MANY_DECIMALS])
        ->and(milErrors(UpdateMinimumPayoutAmountsRequest::class, $amounts(0)))->not->toHaveKey('amounts.0.amount')
        ->and(milErrors(UpdateMinimumPayoutAmountsRequest::class, $amounts('50')))->not->toHaveKey('amounts.0.amount');
});

test('the ceiling comes from config', function () {
    config(['limits.max_price_major' => 500]);

    expect(milErrors(CreateTherapyRequest::class, milPaidTherapy(['amount' => 501])))->toHaveKey('amount', ['Enter an amount of 500 or less.'])
        ->and(milErrors(CreateTherapyRequest::class, milPaidTherapy(['amount' => 500])))->not->toHaveKey('amount');
});
