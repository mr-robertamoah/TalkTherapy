<?php

use App\Models\Counsellor;
use App\Models\User;
use App\Support\TwoFactorCodes;
use PragmaRX\Google2FA\Google2FA;

// SCRUM-518: signing in lands a verified counsellor on their dashboard; everyone else where they always did, and a
// link opened while signed out (the intended URL) still wins. Helpers are file-local and sid-prefixed (--parallel).

function sidCounsellorUser(array $counsellor = []): User
{
    $user = User::factory()->adult()->create();
    Counsellor::factory()->create(['user_id' => $user->id, ...$counsellor]);

    return $user->fresh();
}

function sidSignIn($test, User $user)
{
    return $test->post('/login', ['username' => $user->username, 'password' => 'password']);
}

test('a verified counsellor lands on their dashboard', function () {
    $user = sidCounsellorUser();

    sidSignIn($this, $user)->assertRedirect(route('counsellor.dashboard', absolute: false));
    $this->assertAuthenticatedAs($user);
});

test('an unverified or lapsed counsellor, and a client, land on the home page as before', function (?array $counsellor) {
    $user = $counsellor === null ? User::factory()->adult()->create() : sidCounsellorUser($counsellor);

    sidSignIn($this, $user)->assertRedirect(route('home', absolute: false));
    $this->assertAuthenticatedAs($user);
})->with([
    'client' => [null],
    'unverified counsellor' => [['verified_at' => null, 'verification_expires_at' => null]],
    'lapsed counsellor' => [['verified_at' => now()->subYear(), 'verification_expires_at' => now()->subDay()]],
]);

test('a link opened while signed out still wins for a verified counsellor', function () {
    $user = sidCounsellorUser();

    $this->get(route('therapies'))->assertRedirect(route('login'));

    sidSignIn($this, $user)->assertRedirect(route('therapies'));
});

test('with two-factor on, the code step lands a verified counsellor on their dashboard too', function () {
    $user = sidCounsellorUser();
    $secret = TwoFactorCodes::newSecret();
    [, $hashes] = TwoFactorCodes::newRecoveryCodes();
    $user->forceFill(['two_factor_secret' => $secret, 'two_factor_recovery_codes' => $hashes, 'two_factor_confirmed_at' => now()])->save();

    sidSignIn($this, $user)->assertRedirect(route('two_factor.challenge'));

    $google2fa = new Google2FA;
    $this->post(route('two_factor.challenge.store'), ['code' => $google2fa->oathTotp($secret, $google2fa->getTimestamp())])
        ->assertRedirect(route('counsellor.dashboard', absolute: false));
    $this->assertAuthenticatedAs($user);
});
