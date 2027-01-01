<?php

use App\Enums\AdministratorTypeEnum;
use App\Enums\SessionStatusEnum;
use App\Models\AdminContentAccess;
use App\Models\Administrator;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\User;
use App\Services\SessionService;
use App\Support\YourDataScope;

// SCRUM-559: L1 (the user's decision, 2027-01-01) -- a started session can't be abandoned once half its booked time has
// passed (now >= start + (end - start) / 2): from then on it is ended, and billed as usual. L2 -- an administrator
// closing someone else's session leaves a row in the admin audit (admin_content_accesses), as their reads do.

/** @return array{0: User, 1: Counsellor, 2: Therapy} */
function sahTherapy(?User $client = null): array
{
    $client ??= User::factory()->adult()->create();
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
    $therapy = Therapy::factory()->create([
        'addedby_type' => User::class, 'addedby_id' => $client->id, 'counsellor_id' => $counsellor->id, 'payment_type' => 'FREE',
    ]);

    return [$client, $counsellor, $therapy];
}

// A 60-minute session that started $minutesIn minutes ago.
function sahSession(Therapy $therapy, Counsellor $counsellor, string $status, int $minutesIn): Session
{
    return Session::factory()->create([
        'for_type' => Therapy::class, 'for_id' => $therapy->id, 'addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id,
        'status' => $status, 'payment_type' => 'FREE', 'type' => 'ONLINE',
        'start_time' => now()->subMinutes($minutesIn), 'end_time' => now()->subMinutes($minutesIn)->addHour(),
    ]);
}

function sahAbandon($test, User $who, Session $session)
{
    return $test->actingAs($who)->postJson(route('api.sessions.abandon', ['sessionId' => $session->id]));
}

function sahAdmin(): User
{
    return User::factory()->adult()->has(Administrator::factory())->create();
}

test('a running session is abandoned before halfway, and refused from halfway on', function (int $minutesIn, bool $allowed) {
    [$client, $counsellor, $therapy] = sahTherapy();
    $session = sahSession($therapy, $counsellor, SessionStatusEnum::in_session->value, $minutesIn);

    $response = sahAbandon($this, $client, $session);

    if ($allowed) {
        $response->assertSuccessful();
        expect($session->fresh()->status)->toBe(SessionStatusEnum::abandoned->value);
    } else {
        $response->assertStatus(422)->assertJsonPath('message', __('sessions.errors.abandon_after_halfway'));
        expect($session->fresh()->status)->toBe(SessionStatusEnum::in_session->value);
    }
})->with([
    '29 of 60 minutes in' => [29, true],
    'exactly halfway' => [30, false],
    '59 of 60 minutes in' => [59, false],
]);

test('the halfway rule holds for the counsellor too', function () {
    [, $counsellor, $therapy] = sahTherapy();
    $running = sahSession($therapy, $counsellor, SessionStatusEnum::in_session->value, 40);

    sahAbandon($this, $counsellor->user, $running)->assertStatus(422)->assertJsonPath('message', __('sessions.errors.abandon_after_halfway'));
});

test('a session not yet running can still be abandoned after halfway -- nothing happened to bill', function (string $status) {
    [$client, $counsellor, $therapy] = sahTherapy();
    $session = sahSession($therapy, $counsellor, $status, 45);

    sahAbandon($this, $client, $session)->assertSuccessful();
    expect($session->fresh()->status)->toBe(SessionStatusEnum::abandoned->value);
})->with([
    'nobody started it' => SessionStatusEnum::pending->value,
    'its start only asked for' => SessionStatusEnum::in_session_confirmation->value,
]);

test('halfway is start plus half the booked time, whatever its length', function () {
    $session = new Session(['start_time' => now()->subMinutes(10), 'end_time' => now()->addMinutes(10)]);
    expect(SessionService::isPastHalfway($session))->toBeTrue();

    $session = new Session(['start_time' => now()->subMinutes(10), 'end_time' => now()->addMinutes(11)]);
    expect(SessionService::isPastHalfway($session))->toBeFalse();

    expect(SessionService::isPastHalfway(new Session))->toBeFalse();
});

test('an administrator overseeing it still closes a session after halfway, and the close is audited', function () {
    [$client, $counsellor, $therapy] = sahTherapy();
    $session = sahSession($therapy, $counsellor, SessionStatusEnum::in_session->value, 45);
    $admin = sahAdmin();

    sahAbandon($this, $admin, $session)->assertSuccessful();

    expect($session->fresh()->status)->toBe(SessionStatusEnum::abandoned->value);
    $row = AdminContentAccess::query()->where('resource', AdminContentAccess::SESSION_CLOSED)->sole();
    expect($row->admin_user_id)->toBe($admin->id)
        ->and($row->subject_type)->toBe($session->getMorphClass())
        ->and($row->subject_id)->toBe($session->id);
});

test('an administrator closing a session past its end is audited, once per close', function () {
    [, $counsellor, $therapy] = sahTherapy();
    $session = sahSession($therapy, $counsellor, SessionStatusEnum::in_session->value, 90);

    sahAbandon($this, sahAdmin(), $session)->assertSuccessful();

    expect(AdminContentAccess::query()->where('resource', AdminContentAccess::SESSION_CLOSED)->count())->toBe(1);
});

test('no audit row when a participant abandons, nor when an administrator abandons their own session', function () {
    [$client, $counsellor, $therapy] = sahTherapy();
    sahAbandon($this, $client, sahSession($therapy, $counsellor, SessionStatusEnum::in_session->value, 10))->assertSuccessful();

    // An administrator who is the client is a participant: the halfway rule applies to them, and nothing is audited.
    $adminClient = sahAdmin();
    [, $otherCounsellor, $ownTherapy] = sahTherapy($adminClient);
    sahAbandon($this, $adminClient, sahSession($ownTherapy, $otherCounsellor, SessionStatusEnum::in_session->value, 10))->assertSuccessful();
    sahAbandon($this, $adminClient, sahSession($ownTherapy, $otherCounsellor, SessionStatusEnum::in_session->value, 45))
        ->assertStatus(422)->assertJsonPath('message', __('sessions.errors.abandon_after_halfway'));

    expect(AdminContentAccess::query()->where('resource', AdminContentAccess::SESSION_CLOSED)->count())->toBe(0);
});

test('an administrator\'s close is listed in the admin audit under its own label', function () {
    [$client, $counsellor, $therapy] = sahTherapy();
    $session = sahSession($therapy, $counsellor, SessionStatusEnum::in_session->value, 45);
    sahAbandon($this, sahAdmin(), $session)->assertSuccessful();

    $super = User::factory()->adult()->has(Administrator::factory()->state(['type' => AdministratorTypeEnum::super->value]))->create();
    $this->actingAs($super)
        ->get(route('administrator.content-accesses', ['resource' => AdminContentAccess::SESSION_CLOSED]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('accesses.data.0.resourceLabel', 'closed a session (abandoned)'));
});

test('an administrator\'s close shows on Your data to everyone in the session: client, group members and counsellors', function () {
    [$client, $counsellor, $therapy] = sahTherapy();
    $oneToOne = sahSession($therapy, $counsellor, SessionStatusEnum::in_session->value, 45);

    $groupCounsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
    $creator = User::factory()->adult()->create();
    $member = User::factory()->adult()->create();
    $group = GroupTherapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $creator->id, 'payment_type' => 'FREE']);
    $group->counsellors()->attach($groupCounsellor->id, ['state' => 'ACTIVE', 'role' => 'NORMAL']);
    $group->users()->attach($member->id, ['anonymous' => false, 'was_minor_at_join' => false, 'created_at' => now()->subMonth()]);
    $groupSession = Session::factory()->create([
        'for_type' => GroupTherapy::class, 'for_id' => $group->id, 'addedby_type' => Counsellor::class, 'addedby_id' => $groupCounsellor->id,
        'status' => SessionStatusEnum::in_session->value, 'payment_type' => 'FREE', 'type' => 'ONLINE',
        'start_time' => now()->subMinutes(45), 'end_time' => now()->addMinutes(15),
    ]);

    $admin = sahAdmin();
    sahAbandon($this, $admin, $oneToOne)->assertSuccessful();
    sahAbandon($this, $admin, $groupSession)->assertSuccessful();

    $closes = fn (User $user) => YourDataScope::teamAccess($user, $user->counsellor)
        ->where('resource', AdminContentAccess::SESSION_CLOSED)->pluck('subject_id')->sort()->values()->all();

    expect($closes($client))->toBe([$oneToOne->id])
        ->and($closes($counsellor->user))->toBe([$oneToOne->id])
        ->and($closes($member))->toBe([$groupSession->id])
        ->and($closes($creator))->toBe([$groupSession->id])
        ->and($closes($groupCounsellor->user))->toBe([$groupSession->id])
        ->and($closes(User::factory()->adult()->create()))->toBe([]);
});
