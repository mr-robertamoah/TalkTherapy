<?php

use App\Models\GroupTherapy;
use App\Models\Organization;
use App\Models\Session;
use App\Models\Therapy;
use App\Providers\AppServiceProvider;
use App\Support\SimulatedPayments;

// SCRUM-561 (TT-7.12): the "payments off" switch -- allowed only when APP_ENV is local, testing or staging and the
// Paystack key isn't live (an allow-list, the user's 2026-12-27 decision); the app refuses to boot otherwise. Helpers are
// file-local and spay-prefixed (--parallel).

function spaySwitch(bool $on, string $environment = 'testing', ?string $secretKey = 'sk_test_spay'): void
{
    app()->detectEnvironment(fn () => $environment);
    config(['payments.simulated' => $on, 'services.paystack.secret_key' => $secretKey, 'services.paystack.public_key' => 'pk_test_spay']);
}

// ---- The boot guard, pure ----

test('the switch may be on in local, testing and staging with test keys or none', function (string $environment, ?string $key) {
    SimulatedPayments::assertAllowed($environment, true, $key);

    expect(true)->toBeTrue();
})->with([
    ['local', 'sk_test_abc'],
    ['testing', null],
    ['staging', 'sk_test_abc'],
    ['staging', ''],
]);

test('the switch is refused on in any other environment -- an allow-list, not a production block-list', function (string $environment) {
    expect(fn () => SimulatedPayments::assertAllowed($environment, true, 'sk_test_abc'))
        ->toThrow(RuntimeException::class, 'only allowed when APP_ENV is local, testing, staging');
})->with(['production', 'prod', 'Production', 'STAGING', 'staging ', 'live', '']);

test('the switch is refused with a live Paystack key, whatever the environment', function (string $environment, string $key) {
    expect(fn () => SimulatedPayments::assertAllowed($environment, true, $key))
        ->toThrow(RuntimeException::class, 'live key');
})->with([
    ['staging', 'sk_live_abc'],
    ['local', 'SK_LIVE_abc'],
    ['testing', '  sk_live_abc'],
]);

test('the switch is refused with a live Paystack public key, whatever the environment', function (string $environment, string $key) {
    expect(fn () => SimulatedPayments::assertAllowed($environment, true, 'sk_test_abc', $key))
        ->toThrow(RuntimeException::class, 'public key is a live key');
})->with([
    ['staging', 'pk_live_abc'],
    ['local', 'PK_LIVE_abc'],
]);

test('a test public key is fine', function () {
    SimulatedPayments::assertAllowed('staging', true, 'sk_test_abc', 'pk_test_abc');

    expect(true)->toBeTrue();
});

test('the refusal never repeats the key', function () {
    try {
        SimulatedPayments::assertAllowed('staging', true, 'sk_live_secret123');
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->not->toContain('secret123')
            ->and($exception->getMessage())->toContain('production-checklist.md');

        return;
    }

    $this->fail('Expected the switch to be refused.');
});

test('with the switch off anything goes: production and live keys are the normal case', function () {
    SimulatedPayments::assertAllowed('production', false, 'sk_live_abc');

    expect(true)->toBeTrue();
});

// ---- The boot guard, in the provider ----

test('the app refuses to boot with the switch on in production', function () {
    spaySwitch(true, 'production');

    expect(fn () => (new AppServiceProvider(app()))->boot())
        ->toThrow(RuntimeException::class, 'PAYMENTS_SIMULATED is on');
});

test('the app refuses to boot with the switch on and live keys on staging', function () {
    spaySwitch(true, 'staging', 'sk_live_spay');

    expect(fn () => (new AppServiceProvider(app()))->boot())
        ->toThrow(RuntimeException::class, 'live key');
});

test('the app boots in production with the switch off', function () {
    spaySwitch(false, 'production', 'sk_live_spay');

    (new AppServiceProvider(app()))->boot();

    expect(SimulatedPayments::isOn())->toBeFalse();
});

// ---- isOn() ----

test('the switch is off by default', function () {
    expect(config('payments.simulated'))->toBeFalse()
        ->and(SimulatedPayments::isOn())->toBeFalse();
});

test('the switch is on where it is allowed', function (string $environment) {
    spaySwitch(true, $environment);

    expect(SimulatedPayments::isOn())->toBeTrue();
})->with(['local', 'testing', 'staging']);

test('the switch reads as off where it isn\'t allowed, even if the boot guard were skipped', function (string $environment, string $key) {
    spaySwitch(true, $environment, $key);

    expect(SimulatedPayments::isOn())->toBeFalse();
})->with([
    ['production', 'sk_test_spay'],
    ['prod', 'sk_test_spay'],
    ['staging', 'sk_live_spay'],
]);

test('the switch reads as off, and the app refuses to boot, with a live public key', function () {
    spaySwitch(true, 'staging');
    config(['services.paystack.public_key' => 'pk_live_spay']);

    expect(SimulatedPayments::isOn())->toBeFalse()
        ->and(fn () => (new AppServiceProvider(app()))->boot())->toThrow(RuntimeException::class, 'public key is a live key');
});

// ---- appliesTo() ----

test('with the switch on, every payable is simulated', function () {
    spaySwitch(true);

    expect(SimulatedPayments::appliesTo(Therapy::factory()->create()))->toBeTrue()
        ->and(SimulatedPayments::appliesTo(Organization::factory()->create()))->toBeTrue();
});

test('with the switch off, a therapy or group started while it was on stays simulated, and so do their sessions', function () {
    spaySwitch(false);
    $therapy = Therapy::factory()->create(['payments_simulated_at' => now()->subDay()]);
    $group = GroupTherapy::factory()->create(['payments_simulated_at' => now()->subDay()]);

    expect(SimulatedPayments::appliesTo($therapy))->toBeTrue()
        ->and(SimulatedPayments::appliesTo($group))->toBeTrue()
        ->and(SimulatedPayments::appliesTo(Session::factory()->create(['for_type' => Therapy::class, 'for_id' => $therapy->id])))->toBeTrue()
        ->and(SimulatedPayments::appliesTo(Session::factory()->create(['for_type' => GroupTherapy::class, 'for_id' => $group->id])))->toBeTrue();
});

test('with the switch off, everything else is real', function () {
    spaySwitch(false);
    $therapy = Therapy::factory()->create();

    expect(SimulatedPayments::appliesTo($therapy))->toBeFalse()
        ->and(SimulatedPayments::appliesTo(GroupTherapy::factory()->create()))->toBeFalse()
        ->and(SimulatedPayments::appliesTo(Session::factory()->create(['for_type' => Therapy::class, 'for_id' => $therapy->id])))->toBeFalse()
        ->and(SimulatedPayments::appliesTo(Organization::factory()->create()))->toBeFalse();
});

// ---- Identifiers ----

test('a simulated identifier carries the marker at the start or right after the app\'s own prefix', function () {
    expect(SimulatedPayments::identifier())->toStartWith('sim_')
        ->and(SimulatedPayments::identifier('org_charge_'))->toStartWith('org_charge_sim_')
        ->and(SimulatedPayments::isSimulatedIdentifier(SimulatedPayments::identifier('payout_')))->toBeTrue()
        ->and(SimulatedPayments::isSimulatedIdentifier('sim_AUTH_abc'))->toBeTrue();
});

test('Paystack\'s own identifiers and the app\'s real references are never mistaken for simulated ones', function (int|string|null $identifier) {
    expect(SimulatedPayments::isSimulatedIdentifier($identifier))->toBeFalse();
})->with([
    'AUTH_8dfhjjdt', 'RCP_t0ya41mp35flk40', 'TRF_1ptvuv321ahaa7q', '7PVGX8MEk85tgeEpVDtD',
    'org_charge_0b6c1b4e-8f7e-4a43-9d4e-1c6b2d0e5f11', 'payout_0b6c1b4e-8f7e-4a43-9d4e-1c6b2d0e5f11', 'xsim_abc', 123456, null,
]);
