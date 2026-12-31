<?php

use App\Actions\Session\EnsureConfirmedByAnotherPersonAction;
use App\Actions\Suspension\EnsureCanActAsCounsellorAction;
use App\Actions\Video\EnsureVideoIsAvailableForSessionAction;
use App\Actions\Video\JoinVideoSessionAction;
use App\DTOs\CreateSessionDTO;
use App\Enums\SessionStatusEnum;
use App\Enums\TherapyStatusEnum;
use App\Events\SessionUpdatedEvent;
use App\Exceptions\SessionException;
use App\Exceptions\VideoException;
use App\Models\Administrator;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\Guardianship;
use App\Models\Report;
use App\Models\Session;
use App\Models\Suspension;
use App\Models\Therapy;
use App\Models\User;
use App\Models\VideoSession;
use App\Notifications\SessionStatusChangedNotification;
use App\Services\SessionService;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;

// SCRUM-557 (the user's decision): joining a session's video confirms a start waiting on the joiner
// (IN_SESSION_CONFIRMATION) -- through the Confirm button's own path, so every one of its checks applies, and a refusal
// there refuses the join. Whoever asked can still open the call and wait. Helpers are file-local and vjcs-prefixed
// (--parallel).

beforeEach(function () {
    config(['video.provider' => 'fake']);
    Notification::fake();
    Event::fake([SessionUpdatedEvent::class]);
});

function vjcsTherapy(?User $client = null, array $attributes = []): array
{
    $client ??= User::factory()->adult()->create();
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
    $therapy = Therapy::factory()->create([
        'addedby_type' => User::class, 'addedby_id' => $client->id, 'counsellor_id' => $counsellor->id,
        'status' => TherapyStatusEnum::in_session->value, 'payment_type' => 'FREE', 'public' => true, 'anonymous' => false,
        ...$attributes,
    ]);

    return [$client, $counsellor, $therapy];
}

function vjcsGroup(): array
{
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
    $group = GroupTherapy::factory()->create([
        'addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id, 'payment_type' => 'FREE', 'public' => true, 'anonymous' => false,
    ]);
    [$one, $two] = [User::factory()->adult()->create(), User::factory()->adult()->create()];
    $group->users()->attach($one->id, ['anonymous' => false, 'background_story' => 'x', 'was_minor_at_join' => false]);
    $group->users()->attach($two->id, ['anonymous' => false, 'background_story' => 'x', 'was_minor_at_join' => false]);

    return [$counsellor, $group, $one, $two];
}

// A session whose start $asker asked for (IN_SESSION_CONFIRMATION, the asker as updatedby -- a counsellor's account is
// recorded as their Counsellor, as ChangeSessionStatusAction does).
function vjcsAskedSession(Therapy|GroupTherapy $for, Counsellor $counsellor, User|Counsellor $asker, array $attributes = []): Session
{
    return Session::factory()->create([
        'for_type' => $for::class, 'for_id' => $for->id, 'addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id,
        'status' => SessionStatusEnum::in_session_confirmation->value, 'payment_type' => 'FREE', 'type' => 'ONLINE',
        'start_time' => now()->subMinutes(5), 'end_time' => now()->addMinutes(55),
        'updatedby_type' => $asker::class, 'updatedby_id' => $asker->id,
        ...$attributes,
    ]);
}

function vjcsJoin($test, User $who, Session $session, array $body = [])
{
    return $test->actingAs($who)->postJson(route('sessions.video.join', $session->id), $body);
}

function vjcsSuspendCounsellor(Counsellor $counsellor): void
{
    $reporter = User::factory()->adult()->create();
    $report = new Report(['description' => 'For the test.']);
    $report->addedby()->associate($reporter);
    $report->reportable()->associate($counsellor);
    $report->save();

    Suspension::query()->forceCreate([
        'user_id' => $counsellor->user_id, 'report_id' => $report->id, 'scope' => 'counsellor',
        'public_reason' => 'For the test.', 'starts_at' => now()->subDay(), 'ends_at' => now()->addDays(5),
    ]);
}

test('the counsellor joining a start their client asked for confirms it, then joins', function () {
    [$client, $counsellor, $therapy] = vjcsTherapy();
    $session = vjcsAskedSession($therapy, $counsellor, $client);

    vjcsJoin($this, $counsellor->user, $session)->assertOk()->assertJsonPath('sessionId', $session->id);

    expect($session->fresh())->status->toBe(SessionStatusEnum::in_session->value)->updatedby_id->toBeNull()
        ->and(VideoSession::query()->where('session_id', $session->id)->count())->toBe(1);
    Notification::assertSentToTimes($client, SessionStatusChangedNotification::class, 1);
    Notification::assertNotSentTo($counsellor->user, SessionStatusChangedNotification::class);
    Event::assertDispatchedTimes(SessionUpdatedEvent::class, 1);
});

test('the client joining a start their counsellor asked for confirms it', function () {
    [$client, $counsellor, $therapy] = vjcsTherapy();
    $session = vjcsAskedSession($therapy, $counsellor, $counsellor);

    vjcsJoin($this, $client, $session)->assertOk();

    expect($session->fresh()->status)->toBe(SessionStatusEnum::in_session->value);
    Notification::assertSentToTimes($counsellor->user, SessionStatusChangedNotification::class, 1);
});

test('whoever asked for the start can open the call and wait: it stays waiting for the other side', function () {
    [$client, $counsellor, $therapy] = vjcsTherapy();
    $session = vjcsAskedSession($therapy, $counsellor, $counsellor);

    vjcsJoin($this, $counsellor->user, $session)->assertOk();

    expect($session->fresh())->status->toBe(SessionStatusEnum::in_session_confirmation->value)
        ->updatedby_type->toBe(Counsellor::class)->updatedby_id->toBe($counsellor->id);
    Notification::assertNothingSent();
    Event::assertNotDispatched(SessionUpdatedEvent::class);
});

test('a client the payment gate refuses can\'t join, so nothing is confirmed', function () {
    [$client, $counsellor, $therapy] = vjcsTherapy(attributes: [
        'payment_type' => 'PAID', 'public' => false,
        'payment_data' => ['per' => 'PER_SESSION', 'amount' => 50, 'currency' => 'GHS', 'inPersonAmount' => 60, 'strictPaymentGate' => true],
    ]);
    $session = vjcsAskedSession($therapy, $counsellor, $counsellor, ['payment_type' => 'PAID']);

    vjcsJoin($this, $client, $session)->assertStatus(402);

    expect($session->fresh()->status)->toBe(SessionStatusEnum::in_session_confirmation->value)
        ->and(VideoSession::query()->where('session_id', $session->id)->exists())->toBeFalse();
    Notification::assertNothingSent();
});

test('the counsellor of a 1:1 paused for its minor client\'s missing guardian can\'t join, so nothing is confirmed', function () {
    $minor = User::factory()->create(['dob' => now()->subYears(15)->toDateString()]);
    [, $counsellor, $therapy] = vjcsTherapy($minor, ['client_was_minor_at_creation' => true]);
    $session = vjcsAskedSession($therapy, $counsellor, $minor);

    vjcsJoin($this, $counsellor->user, $session)->assertStatus(403)->assertJsonPath('code', 'guardian_required');

    expect($session->fresh()->status)->toBe(SessionStatusEnum::in_session_confirmation->value)
        ->and(VideoSession::query()->where('session_id', $session->id)->exists())->toBeFalse();
    Notification::assertNothingSent();
});

test('a refusal from the confirm path itself refuses the join with its own reason, and opens no call', function () {
    [$client, $counsellor, $therapy] = vjcsTherapy();
    $session = vjcsAskedSession($therapy, $counsellor, $client);
    // Read while the client's request waited; by the time the confirm takes the session lock, the request is the
    // counsellor's own (the confirm path re-checks who asked under the lock, and refuses the asker).
    $asRead = Session::query()->findOrFail($session->id);
    Session::query()->whereKey($session->id)->update(['updatedby_type' => Counsellor::class, 'updatedby_id' => $counsellor->id]);

    expect(fn () => JoinVideoSessionAction::new()->execute($asRead, $counsellor->user))
        ->toThrow(SessionException::class, EnsureConfirmedByAnotherPersonAction::SAME_PERSON);

    expect($session->fresh()->status)->toBe(SessionStatusEnum::in_session_confirmation->value)
        ->and(VideoSession::query()->where('session_id', $session->id)->exists())->toBeFalse();
    Notification::assertNothingSent();
});

test('an administrator taking no part can\'t join the call, so never confirms a start on anyone\'s behalf', function () {
    [$client, $counsellor, $therapy] = vjcsTherapy();
    $session = vjcsAskedSession($therapy, $counsellor, $client);
    $admin = User::factory()->adult()->has(Administrator::factory())->create();

    vjcsJoin($this, $admin, $session)->assertStatus(422)->assertJsonPath('message', EnsureVideoIsAvailableForSessionAction::NOT_ALLOWED_TO_JOIN);

    expect($session->fresh()->status)->toBe(SessionStatusEnum::in_session_confirmation->value);
    Notification::assertNothingSent();
});

test('an administrator who is the client confirms their counsellor\'s start by joining, as any client', function () {
    $admin = User::factory()->adult()->has(Administrator::factory())->create();
    [, $counsellor, $therapy] = vjcsTherapy($admin);
    $session = vjcsAskedSession($therapy, $counsellor, $counsellor);

    vjcsJoin($this, $admin, $session)->assertOk();

    expect($session->fresh()->status)->toBe(SessionStatusEnum::in_session->value);
    Notification::assertSentToTimes($counsellor->user, SessionStatusChangedNotification::class, 1);
});

test('an administrator who is the client and asked for the start themselves just joins and waits', function () {
    $admin = User::factory()->adult()->has(Administrator::factory())->create();
    [, $counsellor, $therapy] = vjcsTherapy($admin);
    $session = vjcsAskedSession($therapy, $counsellor, $admin);

    vjcsJoin($this, $admin, $session)->assertOk();

    expect($session->fresh()->status)->toBe(SessionStatusEnum::in_session_confirmation->value);
    Notification::assertNothingSent();
});

test('in a group, a member joining a start the counsellor asked for confirms it', function () {
    [$counsellor, $group, $one] = vjcsGroup();
    $session = vjcsAskedSession($group, $counsellor, $counsellor);

    vjcsJoin($this, $one, $session)->assertOk();

    expect($session->fresh()->status)->toBe(SessionStatusEnum::in_session->value);
    Notification::assertSentToTimes($counsellor->user, SessionStatusChangedNotification::class, 1);
});

test('in a group, a second member joining a start a member asked for doesn\'t confirm it; the counsellor joining does', function () {
    [$counsellor, $group, $one, $two] = vjcsGroup();
    $session = vjcsAskedSession($group, $counsellor, $one);

    vjcsJoin($this, $two, $session)->assertOk();
    expect($session->fresh()->status)->toBe(SessionStatusEnum::in_session_confirmation->value);
    Notification::assertNothingSent();

    vjcsJoin($this, $counsellor->user, $session)->assertOk();
    expect($session->fresh()->status)->toBe(SessionStatusEnum::in_session->value);
});

test('in a group, a minor member without a guardian\'s video consent is refused before anything is confirmed', function () {
    [$counsellor, $group] = vjcsGroup();
    $minor = User::factory()->create(['dob' => now()->subYears(15)->toDateString()]);
    Guardianship::query()->create(['guardian_id' => User::factory()->adult()->create()->id, 'ward_id' => $minor->id, 'ward_was_minor_at_creation' => true]);
    $group->users()->attach($minor->id, ['anonymous' => false, 'background_story' => 'x', 'was_minor_at_join' => true]);
    $session = vjcsAskedSession($group, $counsellor, $counsellor);

    vjcsJoin($this, $minor, $session)->assertStatus(422)->assertJsonPath('videoConsentRequired', true);

    expect($session->fresh()->status)->toBe(SessionStatusEnum::in_session_confirmation->value);
    Notification::assertNothingSent();
});

test('a join that read the session before someone else confirmed its start does nothing, and then just joins', function () {
    [$counsellor, $group, $one, $two] = vjcsGroup();
    $session = vjcsAskedSession($group, $counsellor, $counsellor);
    // Both read the session while it still waited for its start.
    $asReadByTwo = Session::query()->findOrFail($session->id);

    vjcsJoin($this, $one, $session)->assertOk();

    // The second join's confirm runs on its stale read: under the lock it finds the session started, and does nothing.
    expect(SessionService::new()->confirmStartByJoiningVideo(CreateSessionDTO::new()->fromArray([
        'user' => $two, 'for' => $group, 'session' => $asReadByTwo,
    ])))->toBeNull();

    // The whole join on that stale read: nothing confirmed, so it re-reads the session and joins it as it is now.
    expect(JoinVideoSessionAction::new()->execute($asReadByTwo, $two))->toHaveKey('videoSessionId');

    expect($session->fresh()->status)->toBe(SessionStatusEnum::in_session->value);
    Notification::assertSentToTimes($counsellor->user, SessionStatusChangedNotification::class, 1);
    Event::assertDispatchedTimes(SessionUpdatedEvent::class, 1);
});

test('a join that read the session before it was closed does nothing, and is refused', function () {
    [$counsellor, $group, $one] = vjcsGroup();
    $session = vjcsAskedSession($group, $counsellor, $counsellor);
    $asRead = Session::query()->findOrFail($session->id);
    Session::query()->whereKey($session->id)->update(['status' => SessionStatusEnum::failed->value]);

    expect(fn () => JoinVideoSessionAction::new()->execute($asRead, $one))
        ->toThrow(VideoException::class, EnsureVideoIsAvailableForSessionAction::NOT_IN_PROGRESS);

    expect($session->fresh()->status)->toBe(SessionStatusEnum::failed->value)
        ->and(VideoSession::query()->where('session_id', $session->id)->exists())->toBeFalse();
    Notification::assertNothingSent();
});

test('joining a session already under way confirms nothing and tells no one', function () {
    [$client, $counsellor, $therapy] = vjcsTherapy();
    $session = vjcsAskedSession($therapy, $counsellor, $counsellor, ['status' => SessionStatusEnum::in_session->value, 'updatedby_type' => null, 'updatedby_id' => null]);

    vjcsJoin($this, $client, $session)->assertOk();

    expect($session->fresh()->status)->toBe(SessionStatusEnum::in_session->value);
    Notification::assertNothingSent();
    Event::assertNotDispatched(SessionUpdatedEvent::class);
});

test('an automatic rejoin never confirms a start: only a person\'s own join does', function () {
    [$client, $counsellor, $therapy] = vjcsTherapy();
    $session = vjcsAskedSession($therapy, $counsellor, $counsellor);
    $videoSessionId = vjcsJoin($this, $counsellor->user, $session)->assertOk()->json('videoSessionId');

    vjcsJoin($this, $client, $session, ['rejoin' => true, 'videoSessionId' => $videoSessionId])->assertOk();

    expect($session->fresh()->status)->toBe(SessionStatusEnum::in_session_confirmation->value);
    Notification::assertNothingSent();
    Event::assertNotDispatched(SessionUpdatedEvent::class);
});

test('pressing Confirm after joining already confirmed the start changes nothing and tells no one again', function () {
    [$client, $counsellor, $therapy] = vjcsTherapy();
    $session = vjcsAskedSession($therapy, $counsellor, $client);
    vjcsJoin($this, $counsellor->user, $session)->assertOk();

    $this->actingAs($counsellor->user)->postJson(route('api.sessions.in_session', ['sessionId' => $session->id]))
        ->assertSuccessful()->assertJsonPath('session.status', SessionStatusEnum::in_session->value);

    expect($session->fresh()->status)->toBe(SessionStatusEnum::in_session->value);
    Notification::assertSentToTimes($client, SessionStatusChangedNotification::class, 1);
    Event::assertDispatchedTimes(SessionUpdatedEvent::class, 1);
});

test('while the counsellor is suspended, neither side\'s join is let in, so nothing is confirmed', function (string $asker) {
    [$client, $counsellor, $therapy] = vjcsTherapy();
    vjcsSuspendCounsellor($counsellor);
    [$askedBy, $joiner, $message] = $asker === 'client'
        ? [$client, $counsellor->user, EnsureCanActAsCounsellorAction::SUSPENDED]
        : [$counsellor, $client, EnsureCanActAsCounsellorAction::UNAVAILABLE];
    $session = vjcsAskedSession($therapy, $counsellor, $askedBy);

    vjcsJoin($this, $joiner, $session)->assertStatus(403)->assertJsonPath('message', $message);

    expect($session->fresh()->status)->toBe(SessionStatusEnum::in_session_confirmation->value)
        ->and(VideoSession::query()->where('session_id', $session->id)->exists())->toBeFalse();
    Notification::assertNothingSent();
})->with(['the client asked, the counsellor joins' => 'client', 'the counsellor asked, the client joins' => 'counsellor']);
