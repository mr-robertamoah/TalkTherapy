<?php

use App\Actions\AccountSetup\CreateInvitedAccountAction;
use App\Actions\AccountSetup\SendAccountInviteAction;
use App\Enums\AdminAccountSetupEventActionEnum;
use App\Enums\AdministratorTypeEnum;
use App\Http\Requests\AdminCreateUserRequest;
use App\Models\AdminAccountSetupEvent;
use App\Models\Administrator;
use App\Models\User;
use App\Notifications\AccountInviteNotification;
use App\Notifications\VerifyEmailNotification;
use Illuminate\Auth\Events\Registered;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;

// SCRUM-574 (SCRUM-573 M1): a super administrator creates an adult's account -- no password, an unverified email, one
// invite email to set the password -- and can send the invite again. Every change is in the account-setup log.

function acs1Admin(bool $super = true): User
{
    return User::factory()->adult()->has(Administrator::factory()->state(['type' => $super ? AdministratorTypeEnum::super->value : AdministratorTypeEnum::normal->value]))->create();
}

function acs1Payload(array $overrides = []): array
{
    return [
        'firstName' => 'Ama',
        'lastName' => 'Mensah',
        'email' => 'ama.mensah@example.test',
        'username' => null,
        'dob' => now()->subYears(30)->toDateString(),
        'country' => 'Ghana',
        ...$overrides,
    ];
}

// An account made through the tool, still waiting for its owner.
function acs1Invited(string $email = 'invited@example.test'): User
{
    $user = User::factory()->unverified()->create(['email' => $email, 'password' => null, 'dob' => now()->subYears(25)->toDateString()]);

    return $user->fresh();
}

test('only a super administrator can use the account-setup routes', function (?string $who) {
    Notification::fake();
    $invited = acs1Invited();
    $actor = match ($who) {
        'normal admin' => acs1Admin(super: false),
        'user' => User::factory()->adult()->create(),
        default => null,
    };

    $request = $actor ? $this->actingAs($actor) : $this;
    $request->postJson(route('admin.account_setup.users.store'), acs1Payload())->assertStatus($actor ? 403 : 401);
    $request->postJson(route('admin.account_setup.invites.resend', ['userId' => $invited->id]))->assertStatus($actor ? 403 : 401);

    expect(User::query()->where('email', 'ama.mensah@example.test')->exists())->toBeFalse()
        ->and(AdminAccountSetupEvent::query()->count())->toBe(0);
    Notification::assertNothingSent();
})->with(['normal admin', 'user', 'guest' => [null]]);

test('a normal administrator is refused before validation, so learns nothing from "already taken"', function () {
    $taken = User::factory()->create(['email' => 'taken@example.test']);

    $this->actingAs(acs1Admin(super: false))
        ->postJson(route('admin.account_setup.users.store'), acs1Payload(['email' => $taken->email]))
        ->assertForbidden()
        ->assertJsonMissingPath('errors');
});

test('a super administrator creates an adult\'s account: no password, unverified, one invite email, no Registered event, logged', function () {
    Notification::fake();
    Event::fake([Registered::class]);
    $admin = acs1Admin();

    $response = $this->actingAs($admin)
        ->withHeader('User-Agent', str_repeat('a', 400))
        ->postJson(route('admin.account_setup.users.store'), acs1Payload())
        ->assertOk()
        ->assertJsonPath('user.email', 'ama.mensah@example.test')
        ->assertJsonPath('user.invitePending', true)
        ->assertJsonPath('user.emailVerified', false);

    $user = User::query()->where('email', 'ama.mensah@example.test')->sole();
    expect($user->hasPassword())->toBeFalse()
        ->and($user->hasVerifiedEmail())->toBeFalse()
        ->and($user->firstName)->toBe('Ama')
        ->and($user->lastName)->toBe('Mensah')
        ->and($user->country)->toBe('Ghana')
        ->and($user->isAdult())->toBeTrue()
        ->and($user->username)->toMatch('/^ama_mensah_\d{4}$/')
        ->and($response->json('user.username'))->toBe($user->username);

    Event::assertNotDispatched(Registered::class);
    Notification::assertSentToTimes($user, AccountInviteNotification::class, 1);
    Notification::assertNotSentTo($user, VerifyEmailNotification::class);
    Notification::assertCount(1);

    $event = AdminAccountSetupEvent::query()->sole();
    expect($event->action)->toBe(AdminAccountSetupEventActionEnum::userCreated)
        ->and($event->admin_user_id)->toBe($admin->id)
        ->and($event->subject_user_id)->toBe($user->id)
        ->and($event->new_dob->toDateString())->toBe(now()->subYears(30)->toDateString())
        ->and($event->ip)->toBe('127.0.0.1')
        ->and(mb_strlen($event->user_agent))->toBe(255);

    // The administrator never sees a token or password.
    expect($response->getContent())->not->toContain('token')->not->toContain('password');
});

test('a username given is used as typed', function () {
    Notification::fake();

    $this->actingAs(acs1Admin())
        ->postJson(route('admin.account_setup.users.store'), acs1Payload(['username' => 'ama_m']))
        ->assertOk()->assertJsonPath('user.username', 'ama_m');
});

test('a taken email or username is a field error and nothing is created', function (array $overrides, string $field) {
    Notification::fake();
    User::factory()->create(['email' => 'taken@example.test', 'username' => 'taken_name']);
    $before = User::query()->count();

    $this->actingAs(acs1Admin())
        ->postJson(route('admin.account_setup.users.store'), acs1Payload($overrides))
        ->assertUnprocessable()->assertJsonValidationErrors([$field]);

    expect(User::query()->count())->toBe($before + 1) // + the admin
        ->and(AdminAccountSetupEvent::query()->count())->toBe(0);
    Notification::assertNothingSent();
})->with([
    'email' => [['email' => 'taken@example.test'], 'email'],
    'username' => [['username' => 'taken_name'], 'username'],
    'username not ascii' => [['username' => 'ámà'], 'username'],
]);

test('a minor, or no date of birth, is refused -- a child\'s account is made only when linking a guardian', function (array $overrides) {
    Notification::fake();

    $response = $this->actingAs(acs1Admin())
        ->postJson(route('admin.account_setup.users.store'), acs1Payload($overrides))
        ->assertUnprocessable()->assertJsonValidationErrors(['dob']);

    if (($overrides['dob'] ?? null) && $overrides['dob'] < now()->toDateString()) {
        expect($response->json('errors.dob.0'))->toBe(AdminCreateUserRequest::NOT_ADULT);
    }
    expect(User::query()->where('email', 'ama.mensah@example.test')->exists())->toBeFalse();
})->with([
    'minor' => [['dob' => now()->subYears(17)->toDateString()]],
    'turns 18 tomorrow' => [['dob' => now()->subYears(18)->addDay()->toDateString()]],
    'missing' => [['dob' => null]],
    'not a date' => [['dob' => 'yesterday-ish']],
    'future' => [['dob' => now()->addDay()->toDateString()]],
]);

test('names and email are required; an unknown country is refused', function () {
    $this->actingAs(acs1Admin())
        ->postJson(route('admin.account_setup.users.store'), acs1Payload(['firstName' => '', 'lastName' => '', 'email' => 'not-an-email', 'country' => 'Atlantis']))
        ->assertUnprocessable()->assertJsonValidationErrors(['firstName', 'lastName', 'email', 'country']);
});

test('it does not use up the sign-up limit of the administrator\'s network', function () {
    Notification::fake();
    config(['user.registrations_per_hour_per_address' => 1]);
    $admin = acs1Admin();

    $this->actingAs($admin)->postJson(route('admin.account_setup.users.store'), acs1Payload(['email' => 'one@example.test']))->assertOk();
    $this->actingAs($admin)->postJson(route('admin.account_setup.users.store'), acs1Payload(['email' => 'two@example.test']))->assertOk();

    expect(AdminAccountSetupEvent::query()->count())->toBe(2);
});

test('a generated username is plain ascii from the name, with a fallback for a name with none', function () {
    $action = CreateInvitedAccountAction::new();

    expect($action->generateUsername('Ádwoa Ama', 'Mensah'))->toMatch('/^adwoa_ama_mensah_\d{4}$/')
        ->and($action->generateUsername('李', '王'))->toMatch('/^[a-z0-9_]+_\d{4}$/')
        ->and($action->generateUsername('', ''))->toMatch('/^user_\d{4}$/')
        ->and($action->generateUsername(str_repeat('long', 20), 'name'))->toMatch('/^[a-z_]{1,20}_\d{4}$/');
});

test('the invite email links to the set-password page and never names the administrator', function () {
    Notification::fake();
    $admin = acs1Admin();
    $admin->forceFill(['firstName' => 'Zebedee', 'lastName' => 'Quartermain'])->save();

    $this->actingAs($admin)->postJson(route('admin.account_setup.users.store'), acs1Payload())->assertOk();
    $user = User::query()->where('email', 'ama.mensah@example.test')->sole();

    Notification::assertSentTo($user, AccountInviteNotification::class, function (AccountInviteNotification $notification) use ($user) {
        $mail = $notification->toMail($user);
        $rendered = implode(' ', [...$mail->introLines, ...$mail->outroLines]);

        return str_starts_with($mail->actionUrl, url('/invite/'.$notification->token))
            && str_contains($mail->actionUrl, 'email='.urlencode($user->email))
            && str_contains($rendered, $user->username)
            && str_contains($rendered, '7 days')
            && ! str_contains($rendered, 'Zebedee')
            && $notification instanceof ShouldBeEncrypted;
    });
});

test('a super administrator sends an invite again: a new link, logged; again within a minute is refused', function () {
    Notification::fake();
    $admin = acs1Admin();
    $invited = acs1Invited();

    $this->actingAs($admin)->postJson(route('admin.account_setup.invites.resend', ['userId' => $invited->id]))
        ->assertOk()->assertJsonPath('user.invitePending', true);
    $this->actingAs($admin)->postJson(route('admin.account_setup.invites.resend', ['userId' => $invited->id]))
        ->assertStatus(429)->assertJsonPath('message', SendAccountInviteAction::TOO_SOON);

    Notification::assertSentToTimes($invited, AccountInviteNotification::class, 1);
    expect(AdminAccountSetupEvent::query()->where('action', AdminAccountSetupEventActionEnum::inviteResent)->where('subject_user_id', $invited->id)->count())->toBe(1);

    $this->travel(61)->seconds();
    $this->actingAs($admin)->postJson(route('admin.account_setup.invites.resend', ['userId' => $invited->id]))->assertOk();

    Notification::assertSentToTimes($invited, AccountInviteNotification::class, 2);
    expect(AdminAccountSetupEvent::query()->where('action', AdminAccountSetupEventActionEnum::inviteResent)->count())->toBe(2)
        ->and(DB::table('account_invite_tokens')->where('email', $invited->email)->count())->toBe(1);
});

test('the resend route is rate limited (10 a minute), whoever it is for', function () {
    Notification::fake();
    $admin = acs1Admin();

    foreach (range(1, 10) as $n) {
        $this->actingAs($admin)->postJson(route('admin.account_setup.invites.resend', ['userId' => acs1Invited("invited{$n}@example.test")->id]))->assertOk();
    }

    $this->actingAs($admin)->postJson(route('admin.account_setup.invites.resend', ['userId' => acs1Invited('one-more@example.test')->id]))->assertStatus(429);
    expect(AdminAccountSetupEvent::query()->count())->toBe(10);
});

test('there is no invite to send to an account already set up, a missing one, or yourself', function () {
    Notification::fake();
    $admin = acs1Admin();
    $setUp = User::factory()->unverified()->create(); // has a password

    $this->actingAs($admin)->postJson(route('admin.account_setup.invites.resend', ['userId' => $setUp->id]))
        ->assertUnprocessable()->assertJsonPath('message', SendAccountInviteAction::NOT_PENDING);
    $this->actingAs($admin)->postJson(route('admin.account_setup.invites.resend', ['userId' => 999999]))->assertNotFound();
    $this->actingAs($admin)->postJson(route('admin.account_setup.invites.resend', ['userId' => $admin->id]))->assertNotFound();

    Notification::assertNothingSent();
    expect(AdminAccountSetupEvent::query()->count())->toBe(0);
});

test('the users list marks a pending invite for super administrators only', function () {
    $invited = acs1Invited();

    $this->actingAs(acs1Admin())->get(route('administrator.users'))
        ->assertInertia(fn ($page) => $page->where('users.data', fn ($rows) => collect($rows)->firstWhere('id', $invited->id)['invitePending'] === true));
    $this->actingAs(acs1Admin(super: false))->get(route('administrator.users'))
        ->assertInertia(fn ($page) => $page->where('users.data', fn ($rows) => collect($rows)->firstWhere('id', $invited->id)['invitePending'] === null));
});

test('the account-setup log is append-only', function () {
    Notification::fake();
    $this->actingAs(acs1Admin())->postJson(route('admin.account_setup.users.store'), acs1Payload())->assertOk();
    $event = AdminAccountSetupEvent::query()->sole();

    expect(fn () => $event->update(['reason' => 'changed']))->toThrow(LogicException::class)
        ->and(fn () => $event->delete())->toThrow(LogicException::class)
        ->and(fn () => DB::table('admin_account_setup_events')->update(['reason' => 'changed']))->toThrow(QueryException::class)
        ->and(fn () => DB::table('admin_account_setup_events')->delete())->toThrow(QueryException::class);
})->group('mysql-triggers');

test('if the log row can\'t be written, nothing is left behind: no account, no invite token, no email', function () {
    Notification::fake();
    $admin = acs1Admin();
    Schema::drop('admin_account_setup_events');

    $this->actingAs($admin)->postJson(route('admin.account_setup.users.store'), acs1Payload())->assertServerError();

    expect(User::query()->where('email', 'ama.mensah@example.test')->exists())->toBeFalse()
        ->and(DB::table('account_invite_tokens')->count())->toBe(0);
    Notification::assertNothingSent();
});

test('a unique clash at insert is told apart by its index: the username\'s, or the email\'s', function () {
    $clash = fn (string $message) => new UniqueConstraintViolationException('mysql', 'insert', [], new Exception($message));

    expect(CreateInvitedAccountAction::isUsernameClash($clash("Duplicate entry 'ama_m' for key 'users.users_username_unique'")))->toBeTrue()
        ->and(CreateInvitedAccountAction::isUsernameClash($clash('UNIQUE constraint failed: users.username')))->toBeTrue()
        ->and(CreateInvitedAccountAction::isUsernameClash($clash("Duplicate entry 'a@example.test' for key 'users.users_email_unique'")))->toBeFalse()
        ->and(CreateInvitedAccountAction::isUsernameClash($clash('UNIQUE constraint failed: users.email')))->toBeFalse();
});

test('the users page tells the form how long an invite works', function () {
    config(['auth.passwords.invites.expire' => 3 * 24 * 60]);

    $this->actingAs(acs1Admin())->get(route('administrator.users'))
        ->assertInertia(fn ($page) => $page->where('inviteExpiryDays', 3));
});
