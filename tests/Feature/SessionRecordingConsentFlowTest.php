<?php

use App\Actions\Recording\ExpireSessionRecordingRequestsAction;
use App\Actions\Recording\ReconcileSessionRecordingsAction;
use App\Actions\Recording\StartSessionRecordingAction;
use App\Actions\Video\EnsureVideoIsAvailableForSessionAction;
use App\Actions\Video\RemovePersonFromLiveCallsAction;
use App\Enums\AdministratorTypeEnum;
use App\Enums\SessionRecordingConsentDecisionEnum;
use App\Enums\SessionRecordingDeletionReasonEnum;
use App\Enums\SessionRecordingStatusEnum;
use App\Events\SessionRecordingChangedEvent;
use App\Exceptions\RecordingNotAllowedException;
use App\Jobs\ExpireSessionRecordingRequestJob;
use App\Jobs\StartSessionRecordingJob;
use App\Jobs\StopSessionRecordingJob;
use App\Models\Administrator;
use App\Models\Counsellor;
use App\Models\Guardianship;
use App\Models\Report;
use App\Models\Session;
use App\Models\SessionRecording;
use App\Models\SessionRecordingConsent;
use App\Models\Suspension;
use App\Models\Therapy;
use App\Models\User;
use App\Models\VideoSession;
use App\Models\VideoSessionParticipant;
use App\Services\Fake\FakeRecordingProvider;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

// SCRUM-491 (TT-3.4d): asking to record, agreeing (per recording), expiry that looks the same as a decline,
// withdrawal at every stage, the call ending, the live update and the join payload -- through the HTTP routes, on the
// fake recording provider. Recording is on unless a test says otherwise.

beforeEach(function () {
    config(['video.provider' => 'fake', 'video.recording.enabled' => true]);
});

function srcfFake(): FakeRecordingProvider
{
    return app(FakeRecordingProvider::class);
}

// A 1:1 adult online session in progress with its fake call open (both people in it).
function srcfSession(array $therapyOverrides = []): array
{
    $client = User::factory()->adult()->create();
    $counsellorUser = User::factory()->adult()->create();
    $therapy = Therapy::factory()->create(array_merge([
        'addedby_type' => User::class, 'addedby_id' => $client->id,
        'counsellor_id' => Counsellor::factory()->create(['user_id' => $counsellorUser->id])->id,
        'anonymous' => false, 'public' => false,
    ], $therapyOverrides));
    $session = Session::factory()->create([
        'for_id' => $therapy->id, 'for_type' => Therapy::class, 'type' => 'ONLINE', 'status' => 'IN_SESSION', 'start_time' => now(),
    ]);
    $call = VideoSession::create([
        'session_id' => $session->id, 'provider' => 'fake', 'provider_room_id' => "fake-session-{$session->id}", 'started_at' => now(),
    ]);

    foreach ([$client, $counsellorUser] as $person) {
        VideoSessionParticipant::query()->create(['video_session_id' => $call->id, 'participant_type' => User::class, 'participant_id' => $person->id, 'joined_at' => now()]);
    }

    return compact('client', 'counsellorUser', 'therapy', 'session', 'call');
}

function srcfAsk(array $f, ?User $as = null)
{
    return test()->actingAs($as ?? $f['counsellorUser'])->postJson(route('sessions.video.recording.ask', ['sessionId' => $f['session']->id]));
}

function srcfAgree(array $f, User $as, int $recordingId, ?int $sessionId = null)
{
    return test()->actingAs($as)->postJson(route('sessions.video.recording.agree', ['sessionId' => $sessionId ?? $f['session']->id, 'recordingId' => $recordingId]));
}

function srcfWithdraw(array $f, User $as)
{
    return test()->actingAs($as)->postJson(route('sessions.video.recording.withdraw', ['sessionId' => $f['session']->id]));
}

function srcfAsked(array $f): SessionRecording
{
    srcfAsk($f)->assertOk();

    return SessionRecording::query()->where('session_id', $f['session']->id)->latest('id')->firstOrFail();
}

function srcfBothAgree(array $f, SessionRecording $recording): void
{
    srcfAgree($f, $f['client'], $recording->id)->assertOk();
    srcfAgree($f, $f['counsellorUser'], $recording->id)->assertOk();
}

function srcfRecordingIn(array $f, SessionRecordingStatusEnum $status, array $attributes = []): SessionRecording
{
    return SessionRecording::create(array_merge([
        'video_session_id' => $f['call']->id, 'session_id' => $f['session']->id, 'requested_by_user_id' => $f['counsellorUser']->id,
        'status' => $status, 'provider' => 'fake', 'consent_expires_at' => now()->addMinutes(2),
    ], $attributes));
}

function srcfGuardianOf(User $client): User
{
    $guardian = User::factory()->adult()->create();
    Guardianship::query()->create(['guardian_id' => $guardian->id, 'ward_id' => $client->id]);

    return $guardian;
}

function srcfAdmin(): User
{
    return User::factory()->adult()->has(Administrator::factory()->state(['type' => AdministratorTypeEnum::super->value]))->create();
}

/** @return list<string> the statuses broadcast so far for this session */
function srcfBroadcasts(Session $session): array
{
    return Event::dispatched(SessionRecordingChangedEvent::class)
        ->map(fn (array $args) => $args[0])
        ->filter(fn (SessionRecordingChangedEvent $event) => $event->broadcastOn()[0]->name === "private-sessions.{$session->id}")
        ->map(fn (SessionRecordingChangedEvent $event) => $event->broadcastWith()['status'])
        ->values()
        ->all();
}

// --- Ask --------------------------------------------------------------------------------------------------------------

test('the counsellor asks: a consenting request with an expiry, nobody\'s agreement yet, and its expiry queued', function () {
    Queue::fake([ExpireSessionRecordingRequestJob::class]);
    $f = srcfSession();

    $response = srcfAsk($f)->assertOk();
    $recording = SessionRecording::query()->sole();

    $response->assertExactJson(['recordingId' => $recording->id, 'status' => 'requested', 'wordingVersion' => config('video.recording.consent_wording_version')]);
    expect($recording->status)->toBe(SessionRecordingStatusEnum::consenting)
        ->and($recording->video_session_id)->toBe($f['call']->id)
        ->and($recording->requested_by_user_id)->toBe($f['counsellorUser']->id)
        ->and($recording->provider)->toBe('fake')
        ->and($recording->consent_expires_at->timestamp)->toBe(now()->addSeconds(120)->timestamp)
        ->and($recording->consented_at)->toBeNull()
        // Asking is not agreeing: the counsellor presses agree like the client.
        ->and(SessionRecordingConsent::query()->count())->toBe(0);
    Queue::assertPushed(ExpireSessionRecordingRequestJob::class, fn ($job) => $job->sessionRecordingId === $recording->id && $job->delay !== null);
});

test('the consent window comes from config, bounded', function (string $value, int $expected) {
    putenv("RECORDING_CONSENT_WINDOW_SECONDS={$value}");

    try {
        $config = (require base_path('config/video.php'))['recording'];
    } finally {
        putenv('RECORDING_CONSENT_WINDOW_SECONDS');
    }

    expect($config['consent_window_seconds'])->toBe($expected);
})->with([
    'the default' => ['', 120],
    'in range' => ['300', 300],
    'too short' => ['5', 120],
    'too long' => ['3600', 120],
    'not a number' => ['soon', 120],
]);

test('only the session\'s counsellor may ask; everyone else gets the video gate\'s generic denial', function (Closure $who) {
    $f = srcfSession();

    srcfAsk($f, $who($f))
        ->assertStatus(422)
        ->assertJson(['message' => EnsureVideoIsAvailableForSessionAction::NOT_ALLOWED_TO_JOIN]);

    expect(SessionRecording::query()->count())->toBe(0);
})->with([
    'the client' => [fn (array $f) => $f['client']],
    'a stranger' => [fn () => User::factory()->adult()->create()],
    'the client\'s guardian' => [fn (array $f) => srcfGuardianOf($f['client'])],
    'an administrator' => [fn () => srcfAdmin()],
]);

test('an unknown session gets the same generic denial on every recording route', function () {
    $user = User::factory()->adult()->create();

    foreach ([
        route('sessions.video.recording.ask', ['sessionId' => 999999]),
        route('sessions.video.recording.agree', ['sessionId' => 999999, 'recordingId' => 1]),
        route('sessions.video.recording.withdraw', ['sessionId' => 999999]),
    ] as $url) {
        $this->actingAs($user)->postJson($url)->assertStatus(422)->assertJson(['message' => EnsureVideoIsAvailableForSessionAction::NOT_ALLOWED_TO_JOIN]);
    }
});

test('the recording routes need a signed-in user', function () {
    $f = srcfSession();

    $this->postJson(route('sessions.video.recording.ask', ['sessionId' => $f['session']->id]))->assertStatus(401);
    $this->postJson(route('sessions.video.recording.agree', ['sessionId' => $f['session']->id, 'recordingId' => 1]))->assertStatus(401);
    $this->postJson(route('sessions.video.recording.withdraw', ['sessionId' => $f['session']->id]))->assertStatus(401);
});

test('asking is refused while recording is switched off', function () {
    config(['video.recording.enabled' => false]);
    $f = srcfSession();

    srcfAsk($f)->assertStatus(422)->assertJson(['message' => RecordingNotAllowedException::UNAVAILABLE]);

    expect(SessionRecording::query()->count())->toBe(0);
});

test('asking runs the eligibility gate: a session that can\'t be recorded is refused', function () {
    $f = srcfSession(['anonymous' => true]);

    srcfAsk($f)->assertStatus(422)->assertJson(['message' => RecordingNotAllowedException::NOT_FOR_THIS_SESSION]);
});

test('asking needs the video call to be on', function () {
    $f = srcfSession();
    $f['call']->update(['ended_at' => now()]);

    srcfAsk($f)->assertStatus(422)->assertJson(['message' => RecordingNotAllowedException::NO_CALL]);

    expect(SessionRecording::query()->count())->toBe(0);
});

test('asking again while a request is open returns the same one', function () {
    $f = srcfSession();
    $first = srcfAsked($f);

    srcfAsk($f)->assertOk()->assertJson(['recordingId' => $first->id, 'status' => 'requested']);

    expect(SessionRecording::query()->count())->toBe(1);
});

test('asking while the call is being recorded returns that recording', function () {
    $f = srcfSession();
    $running = srcfRecordingIn($f, SessionRecordingStatusEnum::recording);

    srcfAsk($f)->assertOk()->assertJson(['recordingId' => $running->id, 'status' => 'recording']);

    expect(SessionRecording::query()->count())->toBe(1);
});

test('a request whose window closed but wasn\'t swept yet makes way for a new one', function () {
    $f = srcfSession();
    $old = srcfAsked($f);
    $this->travel(121)->seconds();

    $response = srcfAsk($f)->assertOk();

    expect($old->fresh()->status)->toBe(SessionRecordingStatusEnum::not_recorded)
        ->and($response->json('recordingId'))->not->toBe($old->id)
        ->and(SessionRecording::query()->find($response->json('recordingId'))->status)->toBe(SessionRecordingStatusEnum::consenting);
});

test('a finished recording earlier in the call doesn\'t stop a new request', function () {
    $f = srcfSession();
    srcfRecordingIn($f, SessionRecordingStatusEnum::available);

    srcfAsk($f)->assertOk()->assertJson(['status' => 'requested']);

    expect(SessionRecording::query()->count())->toBe(2);
});

// --- Agree ------------------------------------------------------------------------------------------------------------

test('both agreeing queues the start once, after the second agreement', function () {
    Queue::fake([StartSessionRecordingJob::class, ExpireSessionRecordingRequestJob::class]);
    $f = srcfSession();
    $recording = srcfAsked($f);

    srcfAgree($f, $f['client'], $recording->id)->assertOk()->assertExactJson(['status' => 'requested']);
    Queue::assertNotPushed(StartSessionRecordingJob::class);

    srcfAgree($f, $f['counsellorUser'], $recording->id)->assertOk();
    // Agreeing again changes nothing.
    srcfAgree($f, $f['client'], $recording->id)->assertOk();
    srcfAgree($f, $f['counsellorUser'], $recording->id)->assertOk();

    Queue::assertPushed(StartSessionRecordingJob::class, 1);
    Queue::assertPushed(StartSessionRecordingJob::class, fn ($job) => $job->sessionRecordingId === $recording->id);
    expect($recording->fresh()->consented_at)->not->toBeNull()
        ->and(SessionRecordingConsent::query()->count())->toBe(2);

    foreach ([$f['client'], $f['counsellorUser']] as $person) {
        $answer = SessionRecordingConsent::currentFor($f['session']->id, $person->id);
        expect($answer->decision)->toBe(SessionRecordingConsentDecisionEnum::agree)
            ->and($answer->session_recording_id)->toBe($recording->id)
            ->and($answer->wording_version)->toBe(config('video.recording.consent_wording_version'));
    }
});

test('one person agreeing alone never starts anything', function (string $who) {
    Queue::fake([StartSessionRecordingJob::class, ExpireSessionRecordingRequestJob::class]);
    $f = srcfSession();
    $recording = srcfAsked($f);

    srcfAgree($f, $f[$who], $recording->id)->assertOk();

    Queue::assertNotPushed(StartSessionRecordingJob::class);
    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::consenting);
})->with(['client', 'counsellorUser']);

test('both agreeing records the call on the fake provider', function () {
    $f = srcfSession();
    $recording = srcfAsked($f);
    Event::fake([SessionRecordingChangedEvent::class]);

    srcfBothAgree($f, $recording);

    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::recording)
        ->and(srcfFake()->started)->toHaveCount(1)
        // consenting -> starting stays "requested" and isn't announced; recording is.
        ->and(srcfBroadcasts($f['session']))->toBe(['recording']);
});

test('consent is per recording: an agreement to an earlier request doesn\'t count for a new one', function () {
    Queue::fake([StartSessionRecordingJob::class, ExpireSessionRecordingRequestJob::class]);
    $f = srcfSession();
    $first = srcfAsked($f);
    srcfAgree($f, $f['client'], $first->id)->assertOk();
    $this->travel(121)->seconds();
    ExpireSessionRecordingRequestsAction::new()->execute();

    $second = srcfAsked($f);
    srcfAgree($f, $f['counsellorUser'], $second->id)->assertOk();

    Queue::assertNotPushed(StartSessionRecordingJob::class);
    expect($second->fresh()->status)->toBe(SessionRecordingStatusEnum::consenting);
});

test('a recording is only found among the session\'s own: another session\'s id is refused like a closed request', function () {
    $f = srcfSession();
    $other = srcfSession();
    $theirs = srcfAsked($other);

    srcfAgree($f, $f['client'], $theirs->id)->assertStatus(409)->assertJson(['message' => 'This request to record is no longer open.']);
    srcfAgree($f, $f['client'], 999999)->assertStatus(409);

    expect(SessionRecordingConsent::query()->count())->toBe(0);
});

test('a closed request can\'t be agreed to', function (Closure $close) {
    $f = srcfSession();
    $recording = srcfAsked($f);
    $close($recording, $this);

    srcfAgree($f, $f['client'], $recording->id)->assertStatus(409);

    expect(SessionRecordingConsent::query()->count())->toBe(0);
})->with([
    'its window has closed' => [fn (SessionRecording $recording, $test) => $test->travel(121)->seconds()],
    'it was not recorded' => [fn (SessionRecording $recording) => $recording->update(['status' => SessionRecordingStatusEnum::not_recorded])],
    'a stop was asked for' => [fn (SessionRecording $recording) => $recording->update(['stop_requested_at' => now()])],
]);

test('only the two people may agree; anyone else gets the generic denial', function (Closure $who) {
    $f = srcfSession();
    $recording = srcfAsked($f);

    srcfAgree($f, $who($f), $recording->id)->assertStatus(422)->assertJson(['message' => EnsureVideoIsAvailableForSessionAction::NOT_ALLOWED_TO_JOIN]);

    expect(SessionRecordingConsent::query()->count())->toBe(0);
})->with([
    'a stranger' => [fn () => User::factory()->adult()->create()],
    'the client\'s guardian' => [fn (array $f) => srcfGuardianOf($f['client'])],
    'an administrator' => [fn () => srcfAdmin()],
]);

test('agreeing re-runs the gate: switched off meanwhile is refused', function () {
    $f = srcfSession();
    $recording = srcfAsked($f);
    config(['video.recording.enabled' => false]);

    srcfAgree($f, $f['client'], $recording->id)->assertStatus(422)->assertJson(['message' => RecordingNotAllowedException::UNAVAILABLE]);

    expect(SessionRecordingConsent::query()->count())->toBe(0);
});

test('agreeing re-runs the gate: the session can no longer be recorded', function () {
    $f = srcfSession();
    $recording = srcfAsked($f);
    $f['therapy']->update(['anonymous' => true]);

    srcfAgree($f, $f['client'], $recording->id)->assertStatus(422)->assertJson(['message' => RecordingNotAllowedException::NOT_FOR_THIS_SESSION]);
});

// --- Expiry: indistinguishable from a decline --------------------------------------------------------------------------

test('there is no decline route', function () {
    expect(collect(Route::getRoutes()->getRoutesByName())->keys()->filter(fn ($name) => str_starts_with($name, 'sessions.video.recording.'))->sort()->values()->all())
        ->toBe(['sessions.video.recording.agree', 'sessions.video.recording.ask', 'sessions.video.recording.withdraw']);
});

test('a request without both agreements becomes not_recorded at its expiry, the same whoever did or didn\'t answer', function () {
    // The counsellor agreed in both; the client didn't answer in one and "declined" (sent nothing) in the other.
    $outcome = function () {
        $f = srcfSession();
        Event::fake([SessionRecordingChangedEvent::class]);
        $recording = srcfAsked($f);
        srcfAgree($f, $f['counsellorUser'], $recording->id)->assertOk();
        $answeredAt = now();

        test()->travel(119)->seconds();
        (new ExpireSessionRecordingRequestJob($recording->id))->handle();
        $stillOpen = $recording->fresh()->status;
        test()->travel(2)->seconds();
        (new ExpireSessionRecordingRequestJob($recording->id))->handle();
        $recording->refresh();
        test()->travelBack();

        return [
            'stillOpenJustBefore' => $stillOpen,
            'status' => $recording->status,
            'endedAfterAsking' => (int) round($recording->updated_at->diffInSeconds($recording->created_at, true)),
            'deletionReason' => $recording->deletion_reason,
            'broadcasts' => srcfBroadcasts($f['session']),
            'consents' => SessionRecordingConsent::query()->where('session_id', $f['session']->id)->count(),
            'asOfAnswer' => $answeredAt->lte($recording->updated_at),
        ];
    };

    $noAnswer = $outcome();
    $declined = $outcome();

    expect($noAnswer)->toBe($declined)
        ->and($noAnswer['stillOpenJustBefore'])->toBe(SessionRecordingStatusEnum::consenting)
        ->and($noAnswer['status'])->toBe(SessionRecordingStatusEnum::not_recorded)
        ->and($noAnswer['endedAfterAsking'])->toBe(121)
        ->and($noAnswer['broadcasts'])->toBe(['requested', 'not_recording']);
});

test('the reconciler sweeps up expired requests its job missed', function () {
    $f = srcfSession();
    $recording = srcfAsked($f);
    $this->travel(121)->seconds();

    $counts = ReconcileSessionRecordingsAction::new()->execute();

    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::not_recorded)
        ->and($counts['expired'])->toBe(1);
});

test('an agreed request is not expired by its window, but is once its start has been lost for a while', function () {
    Queue::fake([StartSessionRecordingJob::class, ExpireSessionRecordingRequestJob::class]);
    $f = srcfSession();
    $recording = srcfAsked($f);
    srcfBothAgree($f, $recording);

    $this->travel(5)->minutes();
    ExpireSessionRecordingRequestsAction::new()->execute();
    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::consenting);

    $this->travel(6)->minutes();
    ExpireSessionRecordingRequestsAction::new()->execute();
    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::not_recorded);

    // The lost start, arriving late, does nothing.
    StartSessionRecordingAction::new()->execute($recording);
    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::not_recorded)
        ->and(srcfFake()->started)->toBe([]);
});

test('the expiry job run early (the sync queue ignores its delay) leaves the request open', function () {
    $f = srcfSession();
    $recording = srcfAsked($f);

    (new ExpireSessionRecordingRequestJob($recording->id))->handle();

    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::consenting);
});

// --- Withdraw ---------------------------------------------------------------------------------------------------------

test('withdrawing at any stage stops the recording, deletes it, and recording is over for the session', function (SessionRecordingStatusEnum $status, string $who) {
    $f = srcfSession();
    $recording = srcfRecordingIn($f, $status, [
        'provider_instance_id' => (string) Str::uuid(), 'provider_recording_id' => 'fake-rec-'.$status->value, 'start_sent_at' => now(),
    ]);

    srcfWithdraw($f, $f[$who])->assertOk()->assertExactJson(['status' => 'not_recording']);

    $recording->refresh();
    expect($recording->status)->toBe(SessionRecordingStatusEnum::deleted)
        ->and($recording->deletion_reason)->toBe(SessionRecordingDeletionReasonEnum::consent_withdrawn)
        ->and($recording->stop_requested_at)->not->toBeNull()
        ->and(SessionRecordingConsent::currentFor($f['session']->id, $f[$who]->id)->decision)->toBe(SessionRecordingConsentDecisionEnum::withdraw)
        ->and(SessionRecordingConsent::sessionHasWithdrawal($f['session']->id))->toBeTrue();

    srcfAsk($f)->assertStatus(422)->assertJson(['message' => RecordingNotAllowedException::WITHDRAWN]);
    expect(SessionRecording::query()->count())->toBe(1);
})->with([
    'consenting' => [SessionRecordingStatusEnum::consenting],
    'starting' => [SessionRecordingStatusEnum::starting],
    'recording' => [SessionRecordingStatusEnum::recording],
    'stopping' => [SessionRecordingStatusEnum::stopping],
    'processing' => [SessionRecordingStatusEnum::processing],
    'available' => [SessionRecordingStatusEnum::available],
])->with(['client', 'counsellorUser']);

test('withdrawing a running recording stops it at the provider', function () {
    $f = srcfSession();
    $recording = srcfAsked($f);
    srcfBothAgree($f, $recording);
    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::recording);

    srcfWithdraw($f, $f['client'])->assertOk();

    expect(srcfFake()->stopped)->toContain($recording->id)
        ->and(srcfFake()->deleted)->toBe([$recording->id])
        ->and($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::deleted);
});

test('withdrawing deletes every recording of the session, earlier calls\' included', function () {
    $f = srcfSession();
    $earlierCall = VideoSession::create(['session_id' => $f['session']->id, 'provider' => 'fake', 'provider_room_id' => 'earlier', 'started_at' => now()->subHour(), 'ended_at' => now()->subMinutes(30)]);
    $earlier = SessionRecording::create([
        'video_session_id' => $earlierCall->id, 'session_id' => $f['session']->id, 'requested_by_user_id' => $f['counsellorUser']->id,
        'status' => SessionRecordingStatusEnum::available, 'provider' => 'fake',
    ]);
    $current = srcfRecordingIn($f, SessionRecordingStatusEnum::consenting);

    srcfWithdraw($f, $f['client'])->assertOk();

    expect($earlier->fresh()->status)->toBe(SessionRecordingStatusEnum::deleted)
        ->and($current->fresh()->status)->toBe(SessionRecordingStatusEnum::deleted);
});

test('after a withdrawal, an open request can no longer be agreed to', function () {
    $f = srcfSession();
    $recording = srcfAsked($f);
    SessionRecordingConsent::record($f['session'], $f['client'], SessionRecordingConsentDecisionEnum::withdraw);

    srcfAgree($f, $f['counsellorUser'], $recording->id)->assertStatus(422)->assertJson(['message' => RecordingNotAllowedException::WITHDRAWN]);
});

test('withdrawing works with recording switched off, and with the session over', function () {
    $f = srcfSession();
    $recording = srcfRecordingIn($f, SessionRecordingStatusEnum::available);
    config(['video.recording.enabled' => false]);
    $f['session']->update(['status' => 'HELD']);

    srcfWithdraw($f, $f['client'])->assertOk();

    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::deleted);
});

test('withdrawing before anything was asked still closes recording for the session', function () {
    $f = srcfSession();

    srcfWithdraw($f, $f['client'])->assertOk();

    srcfAsk($f)->assertStatus(422)->assertJson(['message' => RecordingNotAllowedException::WITHDRAWN]);
});

test('withdrawing twice writes one withdrawal', function () {
    $f = srcfSession();

    srcfWithdraw($f, $f['client'])->assertOk();
    srcfWithdraw($f, $f['client'])->assertOk();

    expect(SessionRecordingConsent::query()->count())->toBe(1);
});

test('only the two people may withdraw; anyone else gets the generic denial and nothing changes', function (Closure $who) {
    $f = srcfSession();
    $recording = srcfRecordingIn($f, SessionRecordingStatusEnum::recording);

    srcfWithdraw($f, $who($f))->assertStatus(422)->assertJson(['message' => EnsureVideoIsAvailableForSessionAction::NOT_ALLOWED_TO_JOIN]);

    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::recording)
        ->and(SessionRecordingConsent::query()->count())->toBe(0);
})->with([
    'a stranger' => [fn () => User::factory()->adult()->create()],
    'the client\'s guardian' => [fn (array $f) => srcfGuardianOf($f['client'])],
    'an administrator' => [fn () => srcfAdmin()],
]);

test('a provider copy that finishes after a withdrawal is deleted by the reconciler, never brought back', function () {
    $f = srcfSession();
    $recording = srcfAsked($f);
    srcfBothAgree($f, $recording);
    srcfFake()->failNext('deleteProviderCopy');

    srcfWithdraw($f, $f['client'])->assertOk();
    $recording->refresh();
    expect($recording->status)->toBe(SessionRecordingStatusEnum::deleted)
        ->and($recording->provider_deleted_at)->toBeNull()
        ->and(srcfFake()->providerRecordings())->toHaveKey($recording->provider_recording_id);

    // The provider has the file ready now.
    ReconcileSessionRecordingsAction::new()->execute();

    $recording->refresh();
    expect($recording->status)->toBe(SessionRecordingStatusEnum::deleted)
        ->and($recording->provider_ready_at)->toBeNull()
        ->and($recording->provider_deleted_at)->not->toBeNull()
        ->and(srcfFake()->providerRecordings())->toBe([]);
});

test('the reconciler deletes a withdrawn session\'s recordings a withdrawal couldn\'t', function () {
    $f = srcfSession();
    $recording = srcfRecordingIn($f, SessionRecordingStatusEnum::available);
    SessionRecordingConsent::record($f['session'], $f['client'], SessionRecordingConsentDecisionEnum::withdraw);

    $counts = ReconcileSessionRecordingsAction::new()->execute();

    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::deleted)
        ->and($recording->fresh()->deletion_reason)->toBe(SessionRecordingDeletionReasonEnum::consent_withdrawn)
        ->and($counts['withdrawnDeleted'])->toBe(1);
});

// --- The call ending ---------------------------------------------------------------------------------------------------

test('ending the call stops its recording and keeps it', function () {
    $f = srcfSession();
    $recording = srcfAsked($f);
    srcfBothAgree($f, $recording);

    $this->actingAs($f['client'])->postJson(route('sessions.video.end', ['sessionId' => $f['session']->id]))->assertOk();

    $recording->refresh();
    expect($recording->status)->toBe(SessionRecordingStatusEnum::processing)
        ->and($recording->stop_requested_at)->not->toBeNull()
        ->and($recording->deleted_at)->toBeNull()
        ->and(srcfFake()->stopped)->toBe([$recording->id]);
});

test('ending the call ends an open request as not recorded', function () {
    $f = srcfSession();
    $recording = srcfAsked($f);

    $this->actingAs($f['counsellorUser'])->postJson(route('sessions.video.end', ['sessionId' => $f['session']->id]))->assertOk();

    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::not_recorded);
});

test('a stop the provider refuses when the call ends is retried from the queue, and the call still ends', function () {
    Queue::fake([StopSessionRecordingJob::class]);
    $f = srcfSession();
    $recording = srcfRecordingIn($f, SessionRecordingStatusEnum::recording, ['provider_instance_id' => (string) Str::uuid(), 'provider_recording_id' => 'fake-rec-x']);
    srcfFake()->failNext('stop');

    $this->actingAs($f['client'])->postJson(route('sessions.video.end', ['sessionId' => $f['session']->id]))->assertOk();

    expect($f['call']->fresh()->ended_at)->not->toBeNull()
        ->and($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::stopping);
    Queue::assertPushed(StopSessionRecordingJob::class, fn ($job) => $job->sessionRecordingId === $recording->id);
});

test('taking one of the two people out of the call stops its recording', function () {
    $f = srcfSession();
    $recording = srcfAsked($f);
    srcfBothAgree($f, $recording);
    $report = new Report(['description' => 'x', 'data' => []]);
    $report->addedby()->associate(User::factory()->adult()->create());
    $report->save();
    $suspension = Suspension::create(['user_id' => $f['client']->id, 'report_id' => $report->id, 'scope' => 'account', 'starts_at' => now(), 'public_reason' => 'For the test.']);

    expect(RemovePersonFromLiveCallsAction::new()->removeFrom($f['client']->id, $f['session']->id, RemovePersonFromLiveCallsAction::SUSPENSION, $suspension->id))->toBeTrue();

    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::processing)
        ->and(srcfFake()->stopped)->toBe([$recording->id]);
});

// --- The live update ---------------------------------------------------------------------------------------------------

test('the live update is on the session\'s private channel and carries only the status', function () {
    $event = new SessionRecordingChangedEvent(42, 'requested');

    expect($event->broadcastOn())->toEqual([new PrivateChannel('sessions.42')])
        ->and($event->broadcastAs())->toBe('video-session.recording-changed')
        ->and($event->broadcastWith())->toBe(['status' => 'requested']);
});

test('every status maps to one of three public words', function () {
    $map = collect(SessionRecordingStatusEnum::cases())->mapWithKeys(fn ($status) => [$status->value => $status->publicStatus()])->all();

    expect($map)->toBe([
        'REQUESTED' => 'requested', 'CONSENTING' => 'requested', 'STARTING' => 'requested', 'RECORDING' => 'recording',
        'STOPPING' => 'not_recording', 'PROCESSING' => 'not_recording', 'AVAILABLE' => 'not_recording', 'DELETED' => 'not_recording',
        'NOT_RECORDED' => 'not_recording', 'FAILED' => 'not_recording',
    ]);
});

test('asking, recording and withdrawing are announced as they change, and nothing else is', function () {
    Event::fake([SessionRecordingChangedEvent::class]);
    $f = srcfSession();
    $recording = srcfAsked($f);
    srcfAsk($f)->assertOk();
    srcfAgree($f, $f['client'], $recording->id)->assertOk();
    srcfAgree($f, $f['counsellorUser'], $recording->id)->assertOk();
    srcfWithdraw($f, $f['client'])->assertOk();

    expect(srcfBroadcasts($f['session']))->toBe(['requested', 'recording', 'not_recording']);
});

test('a later change to an earlier call\'s recording doesn\'t announce not_recording over a running one', function () {
    $f = srcfSession();
    $earlierCall = VideoSession::create(['session_id' => $f['session']->id, 'provider' => 'fake', 'provider_room_id' => 'earlier', 'started_at' => now()->subHour(), 'ended_at' => now()->subMinutes(30)]);
    $earlier = SessionRecording::create([
        'video_session_id' => $earlierCall->id, 'session_id' => $f['session']->id, 'requested_by_user_id' => $f['counsellorUser']->id,
        'status' => SessionRecordingStatusEnum::processing, 'provider' => 'fake',
    ]);
    srcfRecordingIn($f, SessionRecordingStatusEnum::recording);
    Event::fake([SessionRecordingChangedEvent::class]);

    $earlier->transition([SessionRecordingStatusEnum::processing], SessionRecordingStatusEnum::available);

    expect(srcfBroadcasts($f['session']))->toBe([]);
});

// --- The join payload --------------------------------------------------------------------------------------------------

function srcfJoin(array $f, User $as): array
{
    return test()->actingAs($as)->postJson(route('sessions.video.join', ['sessionId' => $f['session']->id]))->assertOk()->json('recording');
}

test('a join says the recording status, whether the joiner may ask, and nothing else', function () {
    $f = srcfSession();

    expect(srcfJoin($f, $f['counsellorUser']))->toBe(['status' => 'not_recording', 'canAsk' => true, 'pendingConsent' => null])
        ->and(srcfJoin($f, $f['client']))->toBe(['status' => 'not_recording', 'canAsk' => false, 'pendingConsent' => null]);
});

test('a join shows each person their own pending request, until they agree', function () {
    $f = srcfSession();
    $recording = srcfAsked($f);
    $pending = ['recordingId' => $recording->id, 'wordingVersion' => config('video.recording.consent_wording_version')];

    expect(srcfJoin($f, $f['client'])['pendingConsent'])->toBe($pending)
        ->and(srcfJoin($f, $f['counsellorUser'])['pendingConsent'])->toBe($pending);

    srcfAgree($f, $f['client'], $recording->id)->assertOk();

    expect(srcfJoin($f, $f['client']))->toBe(['status' => 'requested', 'canAsk' => false, 'pendingConsent' => null])
        // Nothing about the client's answer reaches the counsellor.
        ->and(srcfJoin($f, $f['counsellorUser']))->toBe(['status' => 'requested', 'canAsk' => true, 'pendingConsent' => $pending]);

    $this->travel(121)->seconds();
    expect(srcfJoin($f, $f['counsellorUser'])['pendingConsent'])->toBeNull();
});

test('a join can\'t ask with recording off or after a withdrawal', function () {
    $f = srcfSession();
    config(['video.recording.enabled' => false]);
    expect(srcfJoin($f, $f['counsellorUser'])['canAsk'])->toBeFalse();

    config(['video.recording.enabled' => true]);
    $recording = srcfAsked($f);
    SessionRecordingConsent::record($f['session'], $f['client'], SessionRecordingConsentDecisionEnum::withdraw);

    expect(srcfJoin($f, $f['counsellorUser']))->toBe(['status' => 'requested', 'canAsk' => false, 'pendingConsent' => null])
        ->and($recording->id)->toBeInt();
});

// --- Rate limits and billing --------------------------------------------------------------------------------------------

test('each recording route is rate limited on its own counter', function (int $limit, Closure $call) {
    $f = srcfSession();

    for ($i = 0; $i < $limit; $i++) {
        expect($call($f)->status())->not->toBe(429);
    }

    $call($f)->assertStatus(429);
})->with([
    'ask' => [6, fn (array $f) => srcfAsk($f)],
    'agree' => [20, fn (array $f) => srcfAgree($f, $f['client'], 999999)],
    'withdraw' => [20, fn (array $f) => srcfWithdraw($f, $f['client'])],
]);

test('asking, agreeing and withdrawing leave the session and its money untouched', function () {
    $f = srcfSession();
    $snapshot = fn () => [
        'session' => (array) DB::table('sessions')->where('id', $f['session']->id)->first(['status', 'ended_at', 'start_time', 'end_time', 'updated_at']),
        'attendances' => DB::table('session_attendances')->count(),
        'earnings' => DB::table('counsellor_earnings')->count(),
        'transactions' => DB::table('transactions')->count(),
        'invoice_lines' => DB::table('organization_invoice_lines')->count(),
    ];
    $before = $snapshot();

    $recording = srcfAsked($f);
    srcfBothAgree($f, $recording);
    srcfWithdraw($f, $f['client'])->assertOk();

    expect($snapshot())->toBe($before);
});
