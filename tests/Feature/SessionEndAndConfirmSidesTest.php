<?php

use App\Actions\Session\EnsureConfirmedByAnotherPersonAction;
use App\Enums\SessionStatusEnum;
use App\Http\Resources\GroupTherapyResource;
use App\Http\Resources\TherapyResource;
use App\Models\Administrator;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\User;
use App\Services\SessionService;
use Database\Seeders\SessionSideDemoSeeder;
use Illuminate\Http\Request;

// SCRUM-539: ending is only for a session under way (or confirming someone else's end), and confirming a start or an
// end is for the other side of whoever asked -- counsellors (and administrators who aren't taking part as a client or
// member) vs clients and members. The session resource tells each viewer whether they may (viewerConfirms), by the
// server's own rule, and never who asked.

function secsTherapy(bool $anonymous = false): array
{
    $client = User::factory()->adult()->create();
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
    $therapy = Therapy::factory()->create([
        'addedby_type' => User::class, 'addedby_id' => $client->id, 'counsellor_id' => $counsellor->id,
        'payment_type' => 'FREE', 'anonymous' => $anonymous,
    ]);

    return [$client, $counsellor, $therapy];
}

// A group created by a counsellor, with two members (the second anonymous). Like CreateGroupTherapyAction, the creator
// is NOT added to the group's counsellors link table: they are its counsellor through addedby alone.
function secsGroup(): array
{
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
    $group = GroupTherapy::factory()->create(['addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id, 'payment_type' => 'FREE']);
    [$one, $two] = [User::factory()->adult()->create(), User::factory()->adult()->create()];
    $group->users()->attach($one->id, ['anonymous' => false, 'background_story' => 'x']);
    $group->users()->attach($two->id, ['anonymous' => true, 'background_story' => 'x']);

    return [$counsellor, $group, $one, $two];
}

function secsSession(Therapy|GroupTherapy $for, Counsellor $counsellor, array $attributes = []): Session
{
    return Session::factory()->create([
        'for_type' => $for::class, 'for_id' => $for->id, 'addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id,
        'status' => SessionStatusEnum::pending->value, 'payment_type' => 'FREE', 'type' => 'ONLINE',
        'start_time' => now()->subMinutes(5), 'end_time' => now()->addMinutes(55), ...$attributes,
    ]);
}

function secsAdmin(): User
{
    return User::factory()->adult()->has(Administrator::factory())->create();
}

// Whether $who is told they may confirm what waits on $session.
function secsViewerConfirms($test, User $who, Session $session): ?bool
{
    return $test->actingAs($who)->getJson(route('api.sessions.show', ['sessionId' => $session->id]))->assertSuccessful()->json('data.viewerConfirms');
}

test('a session that never started can\'t be ended past its end time -- pending or only half started', function (string $status) {
    [$client, $counsellor, $therapy] = secsTherapy();
    $session = secsSession($therapy, $counsellor, [
        'status' => $status, 'start_time' => now()->subHours(2), 'end_time' => now()->subHour(),
        'updatedby_type' => User::class, 'updatedby_id' => $client->id,
    ]);

    foreach ([$client, $counsellor->user, secsAdmin()] as $who) {
        $this->actingAs($who)->postJson(route('api.sessions.end', ['sessionId' => $session->id]))
            ->assertStatus(422)->assertJsonPath('message', __('sessions.errors.cannot_end'));
    }

    expect($session->fresh())->status->toBe($status)->ended_at->toBeNull();
})->with([
    'pending' => SessionStatusEnum::pending->value,
    'in session confirmation' => SessionStatusEnum::in_session_confirmation->value,
]);

test('a finished session can\'t be ended again, and says it has finished', function (string $status, Closure $message) {
    [$client, $counsellor, $therapy] = secsTherapy();
    $session = secsSession($therapy, $counsellor, ['status' => $status, 'start_time' => now()->subHours(2), 'end_time' => now()->subHour()]);

    $this->actingAs($client)->postJson(route('api.sessions.end', ['sessionId' => $session->id]))
        ->assertStatus(422)->assertJsonPath('message', $message());
    expect($session->fresh()->status)->toBe($status);
})->with([
    'held' => [SessionStatusEnum::held->value, fn () => SessionService::HELD_IS_FINAL],
    'failed' => [SessionStatusEnum::failed->value, fn () => __('sessions.errors.already_finished')],
    'abandoned' => [SessionStatusEnum::abandoned->value, fn () => __('sessions.errors.already_finished')],
]);

test('a running session past its end is ended by one side and confirmed by the other', function () {
    [$client, $counsellor, $therapy] = secsTherapy();
    $session = secsSession($therapy, $counsellor, ['status' => SessionStatusEnum::in_session->value, 'start_time' => now()->subHours(2), 'end_time' => now()->subHour()]);
    $end = fn (User $who) => $this->actingAs($who)->postJson(route('api.sessions.end', ['sessionId' => $session->id]));

    // Whoever asked is told they don't confirm it; the other side is told they do.
    $end($counsellor->user)->assertSuccessful()->assertJsonPath('session.viewerConfirms', false);
    expect(secsViewerConfirms($this, $client, $session))->toBeTrue();
    $end($client)->assertSuccessful();
    expect($session->fresh()->status)->toBe(SessionStatusEnum::held->value)
        ->and(secsViewerConfirms($this, $client, $session))->toBeNull();
});

test('in a group only the counsellor\'s side confirms a member\'s start and end; another member is never offered it', function () {
    [$counsellor, $group, $one, $two] = secsGroup();
    $session = secsSession($group, $counsellor);
    $start = fn (User $who) => $this->actingAs($who)->postJson(route('api.sessions.in_session', ['sessionId' => $session->id]));
    $end = fn (User $who) => $this->actingAs($who)->postJson(route('api.sessions.end', ['sessionId' => $session->id]));

    $start($one)->assertSuccessful();
    expect(secsViewerConfirms($this, $two, $session))->toBeFalse()
        ->and(secsViewerConfirms($this, $counsellor->user, $session))->toBeTrue();
    $start($two)->assertStatus(422)->assertJsonPath('message', EnsureConfirmedByAnotherPersonAction::SAME_PERSON);
    $start($counsellor->user)->assertSuccessful();
    expect($session->fresh()->status)->toBe(SessionStatusEnum::in_session->value);

    $this->travel(2)->hours();
    $end($two)->assertSuccessful();
    // The anonymous member who asked is never named to the other member.
    $this->actingAs($one)->getJson(route('api.sessions.show', ['sessionId' => $session->id]))
        ->assertJsonPath('data.updatedById', null)->assertJsonPath('data.viewerConfirms', false);
    $end($one)->assertStatus(422)->assertJsonPath('message', EnsureConfirmedByAnotherPersonAction::SAME_PERSON);
    expect($session->fresh()->status)->toBe(SessionStatusEnum::held_confirmation->value);
    $end($counsellor->user)->assertSuccessful();
    expect($session->fresh()->status)->toBe(SessionStatusEnum::held->value);
});

// Code review (HIGH): the creator of a counsellor-created group isn't in its counsellors link table -- the page used
// to work out "am I a counsellor here" from that table alone, so the creator (often the only counsellor) never got
// the confirm actions.
test('the creator of a counsellor-created group, not in its counsellors list, is offered and can confirm', function () {
    [$counsellor, $group, $one] = secsGroup();
    expect($group->counsellors()->whereKey($counsellor->id)->exists())->toBeFalse();
    $session = secsSession($group, $counsellor, ['start_time' => now()->subHours(2), 'end_time' => now()->subHour(), 'status' => SessionStatusEnum::in_session->value]);

    $this->actingAs($one)->postJson(route('api.sessions.end', ['sessionId' => $session->id]))->assertSuccessful();
    expect(secsViewerConfirms($this, $counsellor->user, $session))->toBeTrue();
    $this->actingAs($counsellor->user)->postJson(route('api.sessions.end', ['sessionId' => $session->id]))->assertSuccessful();

    expect($session->fresh()->status)->toBe(SessionStatusEnum::held->value);
});

test('in a group any member confirms the counsellor\'s start and end', function () {
    [$counsellor, $group, $one, $two] = secsGroup();
    $session = secsSession($group, $counsellor);
    $start = fn (User $who) => $this->actingAs($who)->postJson(route('api.sessions.in_session', ['sessionId' => $session->id]));
    $end = fn (User $who) => $this->actingAs($who)->postJson(route('api.sessions.end', ['sessionId' => $session->id]));

    $start($counsellor->user)->assertSuccessful();
    expect(secsViewerConfirms($this, $two, $session))->toBeTrue();
    $start($two)->assertSuccessful();
    expect($session->fresh()->status)->toBe(SessionStatusEnum::in_session->value);

    $this->travel(2)->hours();
    $end($counsellor->user)->assertSuccessful();
    $end($one)->assertSuccessful();
    expect($session->fresh()->status)->toBe(SessionStatusEnum::held->value);
});

test('an administrator not in the group stands with the counsellors: confirms a member\'s request, not a counsellor\'s', function () {
    [$counsellor, $group, $one] = secsGroup();
    $admin = secsAdmin();
    $session = secsSession($group, $counsellor);
    $start = fn (User $who) => $this->actingAs($who)->postJson(route('api.sessions.in_session', ['sessionId' => $session->id]));

    $start($counsellor->user)->assertSuccessful();
    $start($admin)->assertStatus(422)->assertJsonPath('message', EnsureConfirmedByAnotherPersonAction::SAME_PERSON);

    Session::query()->whereKey($session->id)->update(['status' => SessionStatusEnum::pending->value]);
    $start($one)->assertSuccessful();
    expect(secsViewerConfirms($this, $admin, $session))->toBeTrue();
    $start($admin)->assertSuccessful();
    expect($session->fresh()->status)->toBe(SessionStatusEnum::in_session->value);
});

// Security L4: staff who are (anonymous) members stand with the members, so nothing singles them out.
test('an administrator who is a member of the group stands with the members', function () {
    [$counsellor, $group, $one] = secsGroup();
    $adminMember = secsAdmin();
    $group->users()->attach($adminMember->id, ['anonymous' => true, 'background_story' => 'x']);
    $session = secsSession($group, $counsellor);
    $start = fn (User $who) => $this->actingAs($who)->postJson(route('api.sessions.in_session', ['sessionId' => $session->id]));

    // A member asked: the staff member is told, like any member, it isn't theirs to confirm, and is refused.
    $start($one)->assertSuccessful();
    expect(secsViewerConfirms($this, $adminMember, $session))->toBeFalse();
    $start($adminMember)->assertStatus(422)->assertJsonPath('message', EnsureConfirmedByAnotherPersonAction::SAME_PERSON);

    // The staff member asked: the other member is told it isn't theirs either; the counsellor confirms it.
    Session::query()->whereKey($session->id)->update(['status' => SessionStatusEnum::pending->value, 'updatedby_type' => null, 'updatedby_id' => null]);
    $start($adminMember)->assertSuccessful();
    expect(secsViewerConfirms($this, $one, $session))->toBeFalse()
        ->and(secsViewerConfirms($this, $counsellor->user, $session))->toBeTrue();
    $start($counsellor->user)->assertSuccessful();
    expect($session->fresh()->status)->toBe(SessionStatusEnum::in_session->value);
});

// Security L1: in a confirmation status whose asker no longer resolves, only an administrator can confirm.
test('when whoever asked no longer exists, only an administrator can confirm', function () {
    [$client, $counsellor, $therapy] = secsTherapy();
    $admin = secsAdmin();
    $session = secsSession($therapy, $counsellor, [
        'status' => SessionStatusEnum::in_session_confirmation->value, 'updatedby_type' => User::class, 'updatedby_id' => 999999,
    ]);
    $start = fn (User $who) => $this->actingAs($who)->postJson(route('api.sessions.in_session', ['sessionId' => $session->id]));

    expect(secsViewerConfirms($this, $client, $session))->toBeFalse()
        ->and(secsViewerConfirms($this, $counsellor->user, $session))->toBeFalse()
        ->and(secsViewerConfirms($this, $admin, $session))->toBeTrue();
    $start($client)->assertStatus(422)->assertJsonPath('message', __('sessions.errors.asker_gone'));
    $start($counsellor->user)->assertStatus(422)->assertJsonPath('message', __('sessions.errors.asker_gone'));
    expect($session->fresh()->status)->toBe(SessionStatusEnum::in_session_confirmation->value);

    $start($admin)->assertSuccessful();
    expect($session->fresh()->status)->toBe(SessionStatusEnum::in_session->value);
});

test('in an anonymous therapy the counsellor may confirm the client\'s request without being told who asked', function () {
    [$client, $counsellor, $therapy] = secsTherapy(anonymous: true);
    $session = secsSession($therapy, $counsellor);

    $this->actingAs($client)->postJson(route('api.sessions.in_session', ['sessionId' => $session->id]))->assertSuccessful();
    $this->actingAs($counsellor->user)->getJson(route('api.sessions.show', ['sessionId' => $session->id]))
        ->assertJsonPath('data.updatedById', null)->assertJsonPath('data.viewerConfirms', true);
    expect(secsViewerConfirms($this, $client, $session))->toBeFalse();
    $this->actingAs($client)->postJson(route('api.sessions.in_session', ['sessionId' => $session->id]))
        ->assertStatus(422)->assertJsonPath('message', EnsureConfirmedByAnotherPersonAction::SAME_PERSON);
    $this->actingAs($counsellor->user)->postJson(route('api.sessions.in_session', ['sessionId' => $session->id]))->assertSuccessful();

    expect($session->fresh()->status)->toBe(SessionStatusEnum::in_session->value);
});

test('a group member may end a session but still not mark one failed', function () {
    [$counsellor, $group, $one] = secsGroup();
    $session = secsSession($group, $counsellor, ['start_time' => now()->subHours(2), 'end_time' => now()->subHour()]);

    $this->actingAs($one)->postJson(route('api.sessions.fail', ['sessionId' => $session->id]))
        ->assertStatus(422)->assertJsonPath('message', 'You are not allowed to do that with this session.');
    expect($session->fresh()->status)->toBe(SessionStatusEnum::pending->value);
});

test('the demo seeder gives a group session to start and one past its end to end, and resets them on a re-run', function () {
    $this->seed(SessionSideDemoSeeder::class);

    $starting = Session::query()->where('name', SessionSideDemoSeeder::STARTING_SESSION)->sole();
    $ending = Session::query()->where('name', SessionSideDemoSeeder::ENDING_SESSION)->sole();
    $user = fn (string $username) => User::query()->where('username', $username)->sole();
    [$ama, $kofi, $counsellor] = [$user('sessionside_demo_ama'), $user('sessionside_demo_kofi'), $user(SessionSideDemoSeeder::COUNSELLOR)];

    expect($starting->status)->toBe(SessionStatusEnum::pending->value)->and($starting->end_time->isFuture())->toBeTrue()
        ->and($ending->status)->toBe(SessionStatusEnum::in_session->value)->and($ending->end_time->isPast())->toBeTrue()
        // Like a group made through the app, the creator counsellor isn't in the counsellors link table.
        ->and(GroupTherapy::query()->where('name', SessionSideDemoSeeder::STARTING_GROUP)->sole()->counsellors()->count())->toBe(0);

    $this->actingAs($ama)->postJson(route('api.sessions.in_session', ['sessionId' => $starting->id]))->assertSuccessful();
    $this->actingAs($kofi)->postJson(route('api.sessions.in_session', ['sessionId' => $starting->id]))->assertStatus(422);
    expect(secsViewerConfirms($this, $counsellor, $starting))->toBeTrue();
    $this->actingAs($ama)->postJson(route('api.sessions.end', ['sessionId' => $ending->id]))->assertSuccessful();
    $this->actingAs($kofi)->postJson(route('api.sessions.end', ['sessionId' => $ending->id]))->assertStatus(422);
    $this->actingAs($counsellor)->postJson(route('api.sessions.end', ['sessionId' => $ending->id]))->assertSuccessful();
    expect($ending->fresh()->status)->toBe(SessionStatusEnum::held->value);

    $this->seed(SessionSideDemoSeeder::class);
    expect($starting->fresh())->status->toBe(SessionStatusEnum::pending->value)->updatedby_id->toBeNull()
        ->and($ending->fresh()->status)->toBe(SessionStatusEnum::held->value)
        ->and(Session::query()->where('name', SessionSideDemoSeeder::ENDING_SESSION)->latest('id')->first()->status)->toBe(SessionStatusEnum::in_session->value)
        ->and(GroupTherapy::query()->where('name', 'like', 'Session Side Demo Group%')->count())->toBe(2);
});

// The page's active session for $who, as the therapy or group resource gives it.
function secsActiveSessionFor($test, User $who, Therapy|GroupTherapy $for): ?int
{
    $test->actingAs($who);
    $request = Request::create('/');
    $request->setUserResolver(fn () => $who);
    $resource = $for instanceof Therapy ? new TherapyResource($for->fresh()) : new GroupTherapyResource($for->fresh());

    return $resource->toArray($request)['activeSession']?->resource?->id;
}

// Browser QA: only an administrator ends a session before its end time, so one waiting for the other side's end
// confirmation (HELD_CONFIRMATION) is always past its window -- whereActive() never found it, and nobody was ever offered
// "End session for you". The page's lookup (getActiveSession) falls back to it; nothing else changes.
test('in a 1:1 the other side gets a session waiting for their end confirmation as the active session; the asker doesn\'t', function () {
    [$client, $counsellor, $therapy] = secsTherapy();
    $session = secsSession($therapy, $counsellor, ['status' => SessionStatusEnum::in_session->value, 'start_time' => now()->subHours(2), 'end_time' => now()->subHour()]);

    $this->actingAs($counsellor->user)->postJson(route('api.sessions.end', ['sessionId' => $session->id]))->assertSuccessful();
    expect($session->fresh()->status)->toBe(SessionStatusEnum::held_confirmation->value)
        ->and(secsActiveSessionFor($this, $client, $therapy))->toBe($session->id)
        ->and(secsActiveSessionFor($this, $counsellor->user, $therapy))->toBeNull()
        // Only the page's lookup: the attribute that gates new sessions still ignores it.
        ->and($therapy->fresh()->activeSession)->toBeNull();

    // And the other way round: the client asked, the counsellor is offered it.
    Session::query()->whereKey($session->id)->update(['status' => SessionStatusEnum::in_session->value]);
    $this->actingAs($client)->postJson(route('api.sessions.end', ['sessionId' => $session->id]))->assertSuccessful();
    expect(secsActiveSessionFor($this, $counsellor->user, $therapy))->toBe($session->id)
        ->and(secsActiveSessionFor($this, $client, $therapy))->toBeNull();
});

test('in a group only the other side gets it: every member for the counsellor\'s end, the counsellor for a member\'s', function () {
    [$counsellor, $group, $one, $two] = secsGroup();
    $session = secsSession($group, $counsellor, ['status' => SessionStatusEnum::in_session->value, 'start_time' => now()->subHours(2), 'end_time' => now()->subHour()]);

    // The counsellor asked: every member, the anonymous one included, is offered it; the counsellor isn't.
    $this->actingAs($counsellor->user)->postJson(route('api.sessions.end', ['sessionId' => $session->id]))->assertSuccessful();
    expect(secsActiveSessionFor($this, $two, $group))->toBe($session->id)
        ->and(secsActiveSessionFor($this, $one, $group))->toBe($session->id)
        ->and(secsActiveSessionFor($this, $counsellor->user, $group))->toBeNull();
    $this->actingAs($two)->getJson(route('api.sessions.show', ['sessionId' => $session->id]))->assertJsonPath('data.viewerConfirms', true);

    // A member asked: neither they nor another member (same side, can't confirm it) gets it -- it would hide their own
    // actions for good, since nothing closes it. The counsellor does.
    Session::query()->whereKey($session->id)->update(['status' => SessionStatusEnum::in_session->value]);
    $this->actingAs($one)->postJson(route('api.sessions.end', ['sessionId' => $session->id]))->assertSuccessful();
    expect(secsActiveSessionFor($this, $one, $group))->toBeNull()
        ->and(secsActiveSessionFor($this, $two, $group))->toBeNull()
        ->and(secsActiveSessionFor($this, $counsellor->user, $group))->toBe($session->id);
});

test('one nobody can confirm (whoever asked is gone) is never put in front of a participant', function () {
    [$client, $counsellor, $therapy] = secsTherapy();
    secsSession($therapy, $counsellor, [
        'status' => SessionStatusEnum::held_confirmation->value, 'start_time' => now()->subHours(3), 'end_time' => now()->subHours(2),
        'updatedby_type' => User::class, 'updatedby_id' => 999999,
    ]);

    expect(secsActiveSessionFor($this, $client, $therapy))->toBeNull()
        ->and(secsActiveSessionFor($this, $counsellor->user, $therapy))->toBeNull();
});

test('one that ended more than a week ago is left alone', function () {
    [$client, $counsellor, $therapy] = secsTherapy();
    $recent = Therapy::CONFIRM_END_WITHIN_DAYS;
    $old = secsSession($therapy, $counsellor, [
        'status' => SessionStatusEnum::held_confirmation->value, 'start_time' => now()->subDays($recent)->subHours(2), 'end_time' => now()->subDays($recent)->subHour(),
        'updatedby_type' => Counsellor::class, 'updatedby_id' => $counsellor->id,
    ]);

    expect(secsActiveSessionFor($this, $client, $therapy))->toBeNull();

    $old->forceFill(['end_time' => now()->subDays($recent)->addHour()])->save();
    expect(secsActiveSessionFor($this, $client, $therapy))->toBe($old->id);
});

test('a session live now wins over one still waiting for its end confirmation', function () {
    [$client, $counsellor, $therapy] = secsTherapy();
    $lingering = secsSession($therapy, $counsellor, [
        'status' => SessionStatusEnum::held_confirmation->value, 'start_time' => now()->subDays(2), 'end_time' => now()->subDays(2)->addHour(),
        'updatedby_type' => Counsellor::class, 'updatedby_id' => $counsellor->id,
    ]);
    $older = secsSession($therapy, $counsellor, [
        'status' => SessionStatusEnum::held_confirmation->value, 'start_time' => now()->subDays(5), 'end_time' => now()->subDays(5)->addHour(),
        'updatedby_type' => Counsellor::class, 'updatedby_id' => $counsellor->id,
    ]);

    // The most recent of those waiting, with nothing live.
    expect(secsActiveSessionFor($this, $client, $therapy))->toBe($lingering->id);

    $live = secsSession($therapy, $counsellor, ['status' => SessionStatusEnum::in_session->value]);
    expect(secsActiveSessionFor($this, $client, $therapy))->toBe($live->id)
        ->and($older->id)->not->toBe($live->id);
});

test('a session still waiting for its end confirmation past its end never blocks creating a new one', function () {
    [$client, $counsellor, $therapy] = secsTherapy();
    secsSession($therapy, $counsellor, [
        'status' => SessionStatusEnum::held_confirmation->value, 'start_time' => now()->subDays(2), 'end_time' => now()->subDays(2)->addHour(),
        'updatedby_type' => User::class, 'updatedby_id' => $client->id,
    ]);

    $this->actingAs($counsellor->user)->postJson(route('api.sessions.create', ['therapyId' => $therapy->id]), [
        'name' => 'secs next session', 'about' => 'secs about the next session', 'paymentType' => 'FREE', 'type' => 'ONLINE',
        'startTime' => now()->addDays(3)->setTime(10, 0)->toDateTimeString(), 'endTime' => now()->addDays(3)->setTime(11, 0)->toDateTimeString(),
    ])->assertSuccessful();

    expect(Session::query()->where('name', 'secs next session')->exists())->toBeTrue();
});

// Security N1: reading a public group's sessions is open to anyone signed in; confirming is only for those taking part.
test('someone who isn\'t in a public group is never told they may confirm', function () {
    [$counsellor, $group, $one] = secsGroup();
    $group->forceFill(['public' => true])->save();
    $outsider = User::factory()->adult()->create();
    $session = secsSession($group, $counsellor);

    $this->actingAs($one)->postJson(route('api.sessions.in_session', ['sessionId' => $session->id]))->assertSuccessful();

    expect(secsViewerConfirms($this, $outsider, $session))->toBeFalse()
        ->and(secsViewerConfirms($this, $counsellor->user, $session))->toBeTrue();
});
