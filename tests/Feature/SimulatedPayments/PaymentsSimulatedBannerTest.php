<?php

use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

// SCRUM-561 (TT-7.12): every page -- signed in or not -- is told whether payments are simulated on this server, so the
// layouts show the "Testing: payments are off" banner. Helpers are file-local and psb-prefixed (--parallel).

function psbSwitch(bool $on): void
{
    config(['payments.simulated' => $on, 'services.paystack.secret_key' => 'sk_test_psb', 'services.paystack.public_key' => 'pk_test_psb']);
}

test('pages are told payments are real by default, signed in or not', function () {
    $this->get(route('login'))->assertInertia(fn (Assert $page) => $page->where('paymentsSimulated', false));
    $this->actingAs(User::factory()->adult()->create())->get(route('home'))
        ->assertInertia(fn (Assert $page) => $page->where('paymentsSimulated', false));
});

test('with the switch on, every page is told, signed in or not', function () {
    psbSwitch(true);

    $this->get(route('login'))->assertInertia(fn (Assert $page) => $page->where('paymentsSimulated', true));
    $this->actingAs(User::factory()->adult()->create())->get(route('home'))
        ->assertInertia(fn (Assert $page) => $page->where('paymentsSimulated', true));
});

test('the switch configured on where it isn\'t allowed reads as off', function () {
    psbSwitch(true);
    config(['services.paystack.secret_key' => 'sk_live_psb']);

    $this->get(route('login'))->assertInertia(fn (Assert $page) => $page->where('paymentsSimulated', false));
});
