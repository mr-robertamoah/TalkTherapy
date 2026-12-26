<?php

use App\Enums\SessionStatusEnum;
use App\Models\Administrator;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\Organization;
use App\Models\OrganizationCounsellor;
use App\Models\Report;
use App\Models\Request;
use App\Models\Session;
use App\Models\Star;
use App\Models\Suspension;
use App\Models\Therapy;
use App\Models\User;
use App\Notifications\SessionStatusChangedNotification;
use App\Services\SessionService;
use Database\Seeders\SessionAndRevenueShareGuardsDemoSeeder;
use Illuminate\Support\Facades\Notification;

// SCRUM-556: a client or member can't undo a session that really happened -- not by abandoning it once it is waiting
// for its end to be confirmed or past its end time while running, and not by "starting" it again from HELD_CONFIRMATION
// (which used to move it back to IN_SESSION_CONFIRMATION, from where it could only fail). Only an administrator can --
// and an administrator can close (abandon) a 1:1 session whose counsellor was suspended mid-way, which nobody can end.

function sugTherapy(): array
{
    $client = User::factory()->adult()->create();
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
    $therapy = Therapy::factory()->create([
        'addedby_type' => User::class, 'addedby_id' => $client->id, 'counsellor_id' => $counsellor->id,
        'payment_type' => 'FREE',
    ]);

    return [$client, $counsellor, $therapy];
}

function sugSession(Therapy|GroupTherapy $for, Counsellor $counsellor, string $status, bool $pastEnd, array $attributes = []): Session
{
    return Session::factory()->create([
        'for_type' => $for::class, 'for_id' => $for->id, 'addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id,
        'status' => $status, 'payment_type' => 'FREE', 'type' => 'ONLINE',
        'start_time' => $pastEnd ? now()->subHours(2) : now()->subMinutes(5),
        'end_time' => $pastEnd ? now()->subHour() : now()->addMinutes(55),
        ...$attributes,
    ]);
}

function sugAdmin(): User
{
    return User::factory()->adult()->has(Administrator::factory())->create();
}

function sugSuspendCounsellor(User $user): void
{
    $report = new Report(['description' => 'Seeded for the test.', 'data' => []]);
    $report->addedby()->associate(User::factory()->create());
    $report->save();
    Suspension::create(['user_id' => $user->id, 'report_id' => $report->id, 'scope' => 'counsellor', 'starts_at' => now()->subMinute(), 'public_reason' => 'Seeded for the test.']);
}

function sugPost($test, User $who, string $action, Session $session)
{
    return $test->actingAs($who)->postJson(route("api.sessions.{$action}", ['sessionId' => $session->id]));
}

// --- abandon ------------------------------------------------------------------------------------

test('no participant can abandon a session waiting for its end to be confirmed, before or after its end time', function (bool $pastEnd) {
    [$client, $counsellor, $therapy] = sugTherapy();
    $session = sugSession($therapy, $counsellor, SessionStatusEnum::held_confirmation->value, $pastEnd, [
        'updatedby_type' => Counsellor::class, 'updatedby_id' => $counsellor->id,
    ]);

    foreach ([$client, $counsellor->user] as $who) {
        sugPost($this, $who, 'abandon', $session)
            ->assertStatus(422)->assertJsonPath('message', __('sessions.errors.abandon_waiting_to_end'));
    }

    expect($session->fresh())->status->toBe(SessionStatusEnum::held_confirmation->value)->ended_at->toBeNull();
})->with(['before its end' => false, 'after its end' => true]);

test('no participant can abandon a running session once its end time has passed', function () {
    [$client, $counsellor, $therapy] = sugTherapy();
    $session = sugSession($therapy, $counsellor, SessionStatusEnum::in_session->value, pastEnd: true);

    foreach ([$client, $counsellor->user] as $who) {
        sugPost($this, $who, 'abandon', $session)
            ->assertStatus(422)->assertJsonPath('message', __('sessions.errors.abandon_after_end'));
    }

    expect($session->fresh())->status->toBe(SessionStatusEnum::in_session->value)->ended_at->toBeNull();

    // Ending it is what's left: one side ends, the other confirms, and it is held.
    sugPost($this, $client, 'end', $session)->assertSuccessful();
    sugPost($this, $counsellor->user, 'end', $session)->assertSuccessful();
    expect($session->fresh()->status)->toBe(SessionStatusEnum::held->value);
});

test('a participant still abandons a session before its end time, running or not yet started', function (string $status, string $who) {
    [$client, $counsellor, $therapy] = sugTherapy();
    $session = sugSession($therapy, $counsellor, $status, pastEnd: false);

    sugPost($this, $who === 'client' ? $client : $counsellor->user, 'abandon', $session)->assertSuccessful();

    expect($session->fresh())->status->toBe(SessionStatusEnum::abandoned->value)->ended_at->not->toBeNull();
})->with([
    'pending' => SessionStatusEnum::pending->value,
    'in session' => SessionStatusEnum::in_session->value,
    'waiting to start' => SessionStatusEnum::in_session_confirmation->value,
])->with(['client', 'counsellor']);

test('a session that never started can still be abandoned past its end time -- nothing happened to undo', function () {
    [$client, $counsellor, $therapy] = sugTherapy();
    $session = sugSession($therapy, $counsellor, SessionStatusEnum::in_session_confirmation->value, pastEnd: true, attributes: [
        'updatedby_type' => User::class, 'updatedby_id' => $client->id,
    ]);

    sugPost($this, $client, 'abandon', $session)->assertSuccessful();

    expect($session->fresh()->status)->toBe(SessionStatusEnum::abandoned->value);
});

test('an administrator abandons a session past its end time, or waiting for its end, and it is not billed', function (string $status) {
    [, $counsellor, $therapy] = sugTherapy();
    $session = sugSession($therapy, $counsellor, $status, pastEnd: true, attributes: [
        'updatedby_type' => Counsellor::class, 'updatedby_id' => $counsellor->id,
    ]);

    sugPost($this, sugAdmin(), 'abandon', $session)->assertSuccessful();

    expect($session->fresh())->status->toBe(SessionStatusEnum::abandoned->value)->ended_at->not->toBeNull()
        ->and(Star::query()->count())->toBe(0);
})->with([
    'running' => SessionStatusEnum::in_session->value,
    'waiting to end' => SessionStatusEnum::held_confirmation->value,
]);

test('an administrator closes a 1:1 session whose counsellor was suspended mid-way, which nobody can end', function (string $status) {
    [$client, $counsellor, $therapy] = sugTherapy();
    $session = sugSession($therapy, $counsellor, $status, pastEnd: true, attributes: [
        'updatedby_type' => Counsellor::class, 'updatedby_id' => $counsellor->id,
    ]);
    sugSuspendCounsellor($counsellor->user);

    // Nobody can end it while the counsellor is suspended -- administrators included -- and the client can't abandon it.
    sugPost($this, $client, 'end', $session)->assertStatus(403);
    sugPost($this, sugAdmin(), 'end', $session)->assertStatus(403);
    sugPost($this, $client, 'abandon', $session)->assertStatus(422);
    expect($session->fresh()->status)->toBe($status);

    sugPost($this, sugAdmin(), 'abandon', $session)->assertSuccessful();

    expect($session->fresh())->status->toBe(SessionStatusEnum::abandoned->value)->ended_at->not->toBeNull()
        ->and(Star::query()->count())->toBe(0);
})->with([
    'running' => SessionStatusEnum::in_session->value,
    'waiting to end' => SessionStatusEnum::held_confirmation->value,
]);

test('no participant can abandon a session that has already finished as failed or abandoned', function (string $status) {
    [$client, $counsellor, $therapy] = sugTherapy();
    $session = sugSession($therapy, $counsellor, $status, pastEnd: false, attributes: ['ended_at' => now()->subMinute()]);

    foreach ([$client, $counsellor->user] as $who) {
        sugPost($this, $who, 'abandon', $session)
            ->assertStatus(422)->assertJsonPath('message', __('sessions.errors.abandon_finished'));
    }

    expect($session->fresh()->status)->toBe($status);
})->with([
    'failed' => SessionStatusEnum::failed->value,
    'abandoned' => SessionStatusEnum::abandoned->value,
]);

test('the participants are told an administrator closed it, not that one of them ended it early', function () {
    Notification::fake();
    [$client, $counsellor, $therapy] = sugTherapy();
    $session = sugSession($therapy, $counsellor, SessionStatusEnum::held_confirmation->value, pastEnd: true, attributes: [
        'updatedby_type' => Counsellor::class, 'updatedby_id' => $counsellor->id,
    ]);

    sugPost($this, sugAdmin(), 'abandon', $session)->assertSuccessful();

    Notification::assertSentTo($client, SessionStatusChangedNotification::class, function ($notification, $channels, $notifiable) {
        return str_contains(implode(' ', $notification->toMail($notifiable)->introLines), 'closed by an administrator');
    });

    // A participant abandoning before the end keeps the old wording.
    $other = sugSession($therapy, $counsellor, SessionStatusEnum::in_session->value, pastEnd: false);
    sugPost($this, $counsellor->user, 'abandon', $other)->assertSuccessful();
    Notification::assertSentTo($client, SessionStatusChangedNotification::class, function ($notification, $channels, $notifiable) use ($other) {
        return $notification->session->is($other)
            && str_contains(implode(' ', $notification->toMail($notifiable)->introLines), 'ended the session before its end time');
    });
});

// --- ending or deleting the therapy (security M1) ------------------------------------------------

// A periodic 1:1 with a held session (so its client may end it), plus a session in $status past or before its end.
function sugEndableTherapy(string $status, bool $pastEnd): array
{
    [$client, $counsellor, $therapy] = sugTherapy();
    $therapy->update(['session_type' => 'PERIODIC']);
    sugSession($therapy, $counsellor, SessionStatusEnum::held->value, pastEnd: true, attributes: ['start_time' => now()->subDays(8), 'end_time' => now()->subDays(8)->addHour()]);
    $session = sugSession($therapy, $counsellor, $status, pastEnd: $pastEnd, attributes: [
        'updatedby_type' => Counsellor::class, 'updatedby_id' => $counsellor->id,
    ]);

    return [$client, $counsellor, $therapy->fresh(), $session];
}

// A counsellor-created periodic group with a held session and a member, plus a session in $status past its end.
function sugEndableGroup(string $status): array
{
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
    $group = GroupTherapy::factory()->create(['addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id, 'payment_type' => 'FREE', 'session_type' => 'PERIODIC']);
    $member = User::factory()->adult()->create();
    $group->users()->attach($member->id, ['anonymous' => false, 'background_story' => 'x']);
    sugSession($group, $counsellor, SessionStatusEnum::held->value, pastEnd: true, attributes: ['start_time' => now()->subDays(8), 'end_time' => now()->subDays(8)->addHour()]);
    $session = sugSession($group, $counsellor, $status, pastEnd: true, attributes: [
        'updatedby_type' => User::class, 'updatedby_id' => $member->id,
    ]);

    return [$counsellor, $group->fresh(), $session];
}

test('a client can\'t end or delete their therapy while a session waits for its end, or runs past it', function (string $status, string $route) {
    [$client, , $therapy, $session] = sugEndableTherapy($status, pastEnd: true);
    $method = $route === 'api.therapies.delete' ? 'deleteJson' : 'postJson';

    $this->actingAs($client)->{$method}(route($route, ['therapyId' => $therapy->id]))
        ->assertStatus(422)->assertJsonPath('message', __('sessions.errors.therapy_has_session_to_end'));

    expect($session->fresh()->status)->toBe($status)
        ->and(Therapy::query()->find($therapy->id))->not->toBeNull()
        ->and($therapy->fresh()->status)->not->toBe('ENDED');
})->with([
    'waiting to end' => SessionStatusEnum::held_confirmation->value,
    'running past its end' => SessionStatusEnum::in_session->value,
])->with(['api.therapies.end', 'api.therapies.delete']);

test('a client still ends or deletes their therapy while a session is running before its end (abandoned, as before)', function (string $route) {
    [$client, , $therapy, $session] = sugEndableTherapy(SessionStatusEnum::in_session->value, pastEnd: false);
    $method = $route === 'api.therapies.delete' ? 'deleteJson' : 'postJson';

    $this->actingAs($client)->{$method}(route($route, ['therapyId' => $therapy->id]))->assertSuccessful();

    expect(Session::withTrashed()->find($session->id)->status)->toBe(SessionStatusEnum::abandoned->value);
})->with(['api.therapies.end', 'api.therapies.delete']);

test('an administrator can still end or delete a therapy with a session waiting for its end; it closes unbilled', function (string $route) {
    [, , $therapy, $session] = sugEndableTherapy(SessionStatusEnum::held_confirmation->value, pastEnd: true);
    $method = $route === 'api.therapies.delete' ? 'deleteJson' : 'postJson';

    $this->actingAs(sugAdmin())->{$method}(route($route, ['therapyId' => $therapy->id]))->assertSuccessful();

    expect(Session::withTrashed()->find($session->id)->status)->toBe(SessionStatusEnum::abandoned->value);
})->with(['api.therapies.end', 'api.therapies.delete']);

test('a group\'s counsellor can\'t end or delete it while a session waits for its end, or runs past it; an administrator can', function (string $status, string $route) {
    [$counsellor, $group, $session] = sugEndableGroup($status);
    $method = $route === 'api.group.therapies.delete' ? 'deleteJson' : 'postJson';
    $url = route($route, ['groupTherapyId' => $group->id]);

    $this->actingAs($counsellor->user)->{$method}($url)
        ->assertStatus(422)->assertJsonPath('message', __('sessions.errors.therapy_has_session_to_end'));
    expect($session->fresh()->status)->toBe($status);

    $this->actingAs(sugAdmin())->{$method}($url)->assertSuccessful();
    expect(Session::withTrashed()->find($session->id)->status)->toBe(SessionStatusEnum::abandoned->value);
})->with([
    'waiting to end' => SessionStatusEnum::held_confirmation->value,
    'running past its end' => SessionStatusEnum::in_session->value,
])->with(['api.group.therapies.end', 'api.group.therapies.delete']);

test('a group\'s counsellor still ends it when nothing waits for its end', function () {
    [$counsellor, $group, $session] = sugEndableGroup(SessionStatusEnum::pending->value);

    $this->actingAs($counsellor->user)->postJson(route('api.group.therapies.end', ['groupTherapyId' => $group->id]))->assertSuccessful();

    expect($session->fresh()->status)->toBe(SessionStatusEnum::failed->value);
});

// --- in_session ---------------------------------------------------------------------------------

test('no participant can start a session again once it is waiting for its end, failed or abandoned', function (string $status, string $message) {
    [$client, $counsellor, $therapy] = sugTherapy();
    $session = sugSession($therapy, $counsellor, $status, pastEnd: true, attributes: [
        'updatedby_type' => Counsellor::class, 'updatedby_id' => $counsellor->id,
    ]);

    foreach ([$client, $counsellor->user] as $who) {
        sugPost($this, $who, 'in_session', $session)->assertStatus(422)->assertJsonPath('message', __($message));
    }

    expect($session->fresh()->status)->toBe($status);
})->with([
    'waiting to end' => [SessionStatusEnum::held_confirmation->value, 'sessions.errors.start_waiting_to_end'],
    'failed' => [SessionStatusEnum::failed->value, 'sessions.errors.start_finished'],
    'abandoned' => [SessionStatusEnum::abandoned->value, 'sessions.errors.start_finished'],
]);

test('a held session still refuses a participant\'s start with its own message', function () {
    [$client, $counsellor, $therapy] = sugTherapy();
    $session = sugSession($therapy, $counsellor, SessionStatusEnum::held->value, pastEnd: true);

    sugPost($this, $client, 'in_session', $session)->assertStatus(422)->assertJsonPath('message', SessionService::HELD_IS_FINAL);
});

test('an administrator can still move a session waiting for its end back to waiting to start', function () {
    [, $counsellor, $therapy] = sugTherapy();
    $session = sugSession($therapy, $counsellor, SessionStatusEnum::held_confirmation->value, pastEnd: false, attributes: [
        'updatedby_type' => Counsellor::class, 'updatedby_id' => $counsellor->id,
    ]);

    sugPost($this, sugAdmin(), 'in_session', $session)->assertSuccessful();

    expect($session->fresh()->status)->toBe(SessionStatusEnum::in_session_confirmation->value);
});

test('starting and confirming a start still work for participants', function () {
    [$client, $counsellor, $therapy] = sugTherapy();
    $session = sugSession($therapy, $counsellor, SessionStatusEnum::pending->value, pastEnd: false);

    sugPost($this, $counsellor->user, 'in_session', $session)->assertSuccessful();
    expect($session->fresh()->status)->toBe(SessionStatusEnum::in_session_confirmation->value);
    sugPost($this, $client, 'in_session', $session)->assertSuccessful();
    expect($session->fresh()->status)->toBe(SessionStatusEnum::in_session->value);
});

// --- the whole step-back route ------------------------------------------------------------------

test('a client asked to confirm the counsellor\'s end has no route back: not start, fail or abandon -- only confirm', function () {
    [$client, $counsellor, $therapy] = sugTherapy();
    $session = sugSession($therapy, $counsellor, SessionStatusEnum::in_session->value, pastEnd: true);

    sugPost($this, $counsellor->user, 'end', $session)->assertSuccessful();
    expect($session->fresh()->status)->toBe(SessionStatusEnum::held_confirmation->value);

    sugPost($this, $client, 'in_session', $session)->assertStatus(422);
    sugPost($this, $client, 'fail', $session)->assertStatus(422)->assertJsonPath('message', SessionService::CANNOT_FAIL);
    sugPost($this, $client, 'abandon', $session)->assertStatus(422);
    expect($session->fresh())->status->toBe(SessionStatusEnum::held_confirmation->value)->ended_at->toBeNull();

    sugPost($this, $client, 'end', $session)->assertSuccessful();
    expect($session->fresh()->status)->toBe(SessionStatusEnum::held->value);
});

// --- seed data ----------------------------------------------------------------------------------

test('the demo seeder makes the states the feature doc names, and runs again without duplicates', function () {
    $this->seed(SessionAndRevenueShareGuardsDemoSeeder::class);
    $this->seed(SessionAndRevenueShareGuardsDemoSeeder::class);

    $user = fn (string $username) => User::query()->where('username', $username)->sole();
    $session = fn (string $therapy) => Session::query()->whereMorphedTo('for', Therapy::query()->where('name', $therapy)->sole())->sole();
    $client = $user(SessionAndRevenueShareGuardsDemoSeeder::CLIENT);

    $running = $session(SessionAndRevenueShareGuardsDemoSeeder::RUNNING_THERAPY);
    $waiting = $session(SessionAndRevenueShareGuardsDemoSeeder::WAITING_THERAPY);
    $stuck = $session(SessionAndRevenueShareGuardsDemoSeeder::SUSPENDED_THERAPY);
    expect($running->status)->toBe(SessionStatusEnum::in_session->value)
        ->and($waiting->status)->toBe(SessionStatusEnum::held_confirmation->value)
        ->and($stuck->status)->toBe(SessionStatusEnum::held_confirmation->value)
        ->and($user(SessionAndRevenueShareGuardsDemoSeeder::SUSPENDED_COUNSELLOR)->counsellor->isSuspended())->toBeTrue()
        ->and(Suspension::query()->count())->toBe(1);

    sugPost($this, $client, 'abandon', $running)->assertStatus(422);
    sugPost($this, $client, 'in_session', $waiting)->assertStatus(422);
    sugPost($this, $client, 'end', $stuck)->assertStatus(403);

    // An administrator finds it on the therapy page's recent sessions (its card's "Close session"), and closes it.
    $admin = sugAdmin();
    $this->actingAs($admin)->get(route('therapies.get', ['therapyId' => $stuck->for_id]))
        ->assertOk()->assertInertia(fn ($page) => $page->where('recentSessions.0.id', $stuck->id)->etc());
    sugPost($this, $admin, 'abandon', $stuck)->assertSuccessful();

    // The first organisation is cooling off after the counsellor's "no"; the second can offer a share now.
    $affiliation = fn (string $organisation) => OrganizationCounsellor::query()
        ->where('organization_id', Organization::query()->where('name', $organisation)->sole()->id)
        ->where('counsellor_id', $user(SessionAndRevenueShareGuardsDemoSeeder::SHARE_COUNSELLOR)->counsellor->id)
        ->sole();
    $propose = fn (string $owner, OrganizationCounsellor $affiliation) => $this->actingAs($user($owner))->postJson(
        route('organization_counsellors.compensations.store', ['organizationCounsellorId' => $affiliation->id]),
        ['type' => 'FREE', 'revenueShareBps' => 1000],
    );

    expect(Request::query()->whereMorphedTo('for', $affiliation(SessionAndRevenueShareGuardsDemoSeeder::ORGANISATION))->count())->toBe(1);
    $propose('guards_demo_org_owner', $affiliation(SessionAndRevenueShareGuardsDemoSeeder::ORGANISATION))
        ->assertStatus(422)->assertJsonPath('message', fn (string $message) => str_contains($message, 'recently turned down'));
    $propose('guards_demo_org2_owner', $affiliation(SessionAndRevenueShareGuardsDemoSeeder::SECOND_ORGANISATION))->assertOk();
});
