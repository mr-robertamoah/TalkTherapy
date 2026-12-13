<?php

use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

// SCRUM-528 (UI-19): the leftover /testing route and Breeze's Welcome page are gone, and the public pages still render.

test('the leftover /testing route is gone', function () {
    $this->get('/testing')->assertNotFound();
});

test('the leftover /testing route is gone for a signed-in user too', function () {
    $this->actingAs(User::factory()->create())->get('/testing')->assertNotFound();
});

test('Breeze\'s Welcome page is gone', function () {
    expect(file_exists(resource_path('js/Pages/Welcome.vue')))->toBeFalse();
});

test('the guest home, about, privacy and public therapies pages still render signed out', function (string $uri, string $component) {
    $this->get($uri)
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component($component));
})->with([
    'home' => ['/', 'Home'],
    'about' => ['/about', 'About'],
    'privacy' => ['/privacy', 'Privacy'],
    'public therapies' => ['/public-therapies', 'PublicTherapies'],
]);

test('the auth pages still render signed out', function (string $uri, string $component) {
    $this->get($uri)
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component($component));
})->with([
    'login' => ['/login', 'Auth/Login'],
    'register' => ['/register', 'Auth/Register'],
    'forgot password' => ['/forgot-password', 'Auth/ForgotPassword'],
]);

test('the home page\'s new lines exist in English', function () {
    expect(__('guest.home.heading'))->toBe('A safe place to talk.')
        ->and(__('guest.home.intro'))->toStartWith('TalkTherapy connects you with verified counsellors.')
        ->and(__('guest.public_therapies.retry'))->toBe('Retry');
});
