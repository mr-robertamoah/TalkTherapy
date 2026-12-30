<?php

use App\Actions\AccountSetup\SendAccountInviteAction;
use App\Http\Controllers\Auth\AcceptInviteController;
use App\Models\User;
use App\Notifications\AccountInviteNotification;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

// SCRUM-574 (SCRUM-573 M1): the invite's link -- its owner sets the account's password, which also verifies the email.

function acs2Invited(): User
{
    return User::factory()->unverified()->create(['email' => 'kofi@example.test', 'username' => 'kofi_b', 'password' => null])->fresh();
}

// Sends the invite and returns the token it carried.
function acs2Token(User $user): string
{
    Notification::fake();
    SendAccountInviteAction::new()->execute($user);

    $token = null;
    Notification::assertSentTo($user, AccountInviteNotification::class, function ($notification) use (&$token) {
        $token = $notification->token;

        return true;
    });

    return $token;
}

function acs2Set(string $token, array $overrides = []): array
{
    return ['email' => 'kofi@example.test', 'password' => 'quiet-harbour-2026', 'password_confirmation' => 'quiet-harbour-2026', ...$overrides];
}

test('the link opens the set-password page', function () {
    $user = acs2Invited();
    $token = acs2Token($user);

    $this->get(route('invite.show', ['token' => $token, 'email' => $user->email]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('Auth/AcceptInvite')->where('problem', null)->where('email', $user->email))
        // The token is in the URL: never sent on as a referrer.
        ->assertHeader('Referrer-Policy', 'no-referrer');
});

test('setting the password verifies the email, uses up the link and sends them to sign in', function () {
    $user = acs2Invited();
    $token = acs2Token($user);

    $this->post(route('invite.store', ['token' => $token]), acs2Set($token))
        ->assertRedirect(route('login'))
        ->assertSessionHas('status', __(AcceptInviteController::DONE));

    $user->refresh();
    expect($user->hasPassword())->toBeTrue()
        ->and(Hash::check('quiet-harbour-2026', $user->password))->toBeTrue()
        ->and($user->hasVerifiedEmail())->toBeTrue()
        ->and(DB::table('account_invite_tokens')->count())->toBe(0);
    $this->assertGuest();

    // Used once only.
    $this->post(route('invite.store', ['token' => $token]), acs2Set($token, ['password' => 'other-harbour-2027', 'password_confirmation' => 'other-harbour-2027']))
        ->assertSessionHasErrors('email');
    expect(Hash::check('quiet-harbour-2026', $user->fresh()->password))->toBeTrue();
});

test('an expired link says to ask the administrator for a new one, and sets nothing', function () {
    $user = acs2Invited();
    $token = acs2Token($user);
    $this->travel(7)->days();
    $this->travel(1)->minutes();

    $this->get(route('invite.show', ['token' => $token, 'email' => $user->email]))
        ->assertInertia(fn ($page) => $page->where('problem', __(AcceptInviteController::INVALID)));
    $this->post(route('invite.store', ['token' => $token]), acs2Set($token))
        ->assertSessionHasErrors(['email' => __(AcceptInviteController::INVALID)]);

    expect($user->fresh()->hasPassword())->toBeFalse()
        ->and($user->fresh()->hasVerifiedEmail())->toBeFalse();
});

test('a link still lasts on its sixth day', function () {
    $user = acs2Invited();
    $token = acs2Token($user);
    $this->travel(6)->days();

    $this->post(route('invite.store', ['token' => $token]), acs2Set($token))->assertRedirect(route('login'));
    expect($user->fresh()->hasPassword())->toBeTrue();
});

test('a wrong token, a wrong address, or a password-reset token is refused', function () {
    $user = acs2Invited();
    $token = acs2Token($user);
    $resetToken = Password::broker('users')->createToken($user);

    $this->get(route('invite.show', ['token' => 'nope', 'email' => $user->email]))
        ->assertInertia(fn ($page) => $page->where('problem', __(AcceptInviteController::INVALID)));
    $this->get(route('invite.show', ['token' => $token, 'email' => 'someone@example.test']))
        ->assertInertia(fn ($page) => $page->where('problem', __(AcceptInviteController::INVALID)));
    $this->post(route('invite.store', ['token' => $resetToken]), acs2Set($resetToken))
        ->assertSessionHasErrors(['email' => __(AcceptInviteController::INVALID)]);

    expect($user->fresh()->hasPassword())->toBeFalse();
});

test('an account that already has a password is refused, and keeps it', function () {
    $user = acs2Invited();
    $token = acs2Token($user);
    $user->forceFill(['password' => Hash::make('first-harbour-2026')])->save();

    $this->get(route('invite.show', ['token' => $token, 'email' => $user->email]))
        ->assertInertia(fn ($page) => $page->where('problem', __(AcceptInviteController::ALREADY_SET_UP)));
    $this->post(route('invite.store', ['token' => $token]), acs2Set($token))
        ->assertSessionHasErrors(['email' => __(AcceptInviteController::ALREADY_SET_UP)]);

    expect(Hash::check('first-harbour-2026', $user->fresh()->password))->toBeTrue()
        ->and($user->fresh()->hasVerifiedEmail())->toBeFalse();
});

test('the password policy applies -- one containing the username is refused and the link stays usable', function () {
    $user = acs2Invited();
    $token = acs2Token($user);

    $this->post(route('invite.store', ['token' => $token]), acs2Set($token, ['password' => 'kofi_b-harbour-2026', 'password_confirmation' => 'kofi_b-harbour-2026']))
        ->assertSessionHasErrors('password');
    $this->post(route('invite.store', ['token' => $token]), acs2Set($token, ['password' => 'short', 'password_confirmation' => 'short']))
        ->assertSessionHasErrors('password');

    expect($user->fresh()->hasPassword())->toBeFalse();
    $this->post(route('invite.store', ['token' => $token]), acs2Set($token))->assertRedirect(route('login'));
});

test('a signed-in visitor is not shown the page', function () {
    $user = acs2Invited();
    $token = acs2Token($user);

    $this->actingAs(User::factory()->create())
        ->get(route('invite.show', ['token' => $token, 'email' => $user->email]))
        ->assertRedirect();
});

test('a password set through a password reset ends an invite still waiting', function () {
    $user = acs2Invited();
    $token = acs2Token($user);
    $resetToken = Password::broker('users')->createToken($user);

    $this->post(route('password.store'), ['token' => $resetToken, ...acs2Set($resetToken)])->assertRedirect(route('login'));

    expect(DB::table('account_invite_tokens')->count())->toBe(0);
    $this->get(route('invite.show', ['token' => $token, 'email' => $user->email]))
        ->assertInertia(fn ($page) => $page->where('problem', __(AcceptInviteController::INVALID)));
});

test('expired reset and invite tokens are cleared daily', function () {
    $commands = collect(app(Schedule::class)->events())
        ->filter(fn ($event) => $event->expression === '0 0 * * *')
        ->map(fn ($event) => trim(str_replace("'", '', Str::after((string) $event->command, 'artisan'))));

    expect($commands)->toContain('auth:clear-resets')->toContain('auth:clear-resets invites');
});
