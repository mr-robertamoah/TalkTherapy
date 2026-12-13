<?php

use App\Enums\ChatEnterKeyEnum;
use App\Models\TherapyCase;
use App\Models\User;

// SCRUM-516 follow-up: what Enter does in the chat message box is a per-user setting (users.settings.chat_enter),
// saved with the other preferences. Helpers are file-local and cep-prefixed (--parallel).

function cepUser(?array $settings = null): User
{
    return User::factory()->adult()->create(['settings' => $settings]);
}

test('saving the Enter setting stores it, and the chosen value comes back on the page and in the shared user', function () {
    $user = cepUser();

    $this->actingAs($user)->post(route('preferences.set'), ['chatEnter' => 'newline'])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('preferences'));

    expect($user->refresh()->settings)->toBe(['chat_enter' => 'newline']);

    $this->actingAs($user)->get(route('preferences'))->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('chatEnter', 'newline')
            ->where('auth.user.settings.chat_enter', 'newline'));

    $this->actingAs($user)->post(route('preferences.set'), ['chatEnter' => 'send'])->assertSessionHasNoErrors();
    expect($user->refresh()->settings['chat_enter'])->toBe('send');
});

test('only "send" or "newline" is accepted, and a rejected value changes nothing', function ($value) {
    $user = cepUser(['anonymous' => true]);

    $this->actingAs($user)->post(route('preferences.set'), ['chatEnter' => $value])
        ->assertSessionHasErrors('chatEnter');

    expect($user->refresh()->settings)->toBe(['anonymous' => true]);
})->with([
    'unknown word' => 'enter',
    'wrong case' => 'NEWLINE',
    'a number' => 1,
    'a boolean' => true,
    'an array' => [['newline']],
]);

test('saving the Enter setting keeps the other settings, and saving the others keeps it', function () {
    $case = TherapyCase::query()->create(['name' => 'Case '.uniqid()]);
    $user = cepUser(['anonymous' => true, 'cases' => [$case->id]]);

    $this->actingAs($user)->post(route('preferences.set'), ['chatEnter' => 'newline'])->assertSessionHasNoErrors();

    expect($user->refresh()->settings)->toMatchArray(['anonymous' => true, 'cases' => [$case->id], 'chat_enter' => 'newline']);

    $this->actingAs($user)->post(route('preferences.set'), ['anonymous' => false])->assertSessionHasNoErrors();

    expect($user->refresh()->settings)->toMatchArray(['anonymous' => false, 'cases' => [$case->id], 'chat_enter' => 'newline']);
});

test('without a saved choice -- or with a broken one -- Enter sends', function ($settings) {
    $user = cepUser($settings);

    expect(ChatEnterKeyEnum::forSettings($user->settings))->toBe(ChatEnterKeyEnum::send);

    $this->actingAs($user)->get(route('preferences'))->assertOk()
        ->assertInertia(fn ($page) => $page->where('chatEnter', 'send'));
})->with([
    'no settings' => [null],
    'other settings only' => [['anonymous' => true]],
    'unknown value' => [['chat_enter' => 'shout']],
    'not a string' => [['chat_enter' => ['newline']]],
]);

test('guests cannot save it', function () {
    $this->post(route('preferences.set'), ['chatEnter' => 'newline'])->assertRedirect(route('login'));
});
