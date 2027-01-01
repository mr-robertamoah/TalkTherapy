<?php

use App\Actions\Recording\EndSessionRecordingsAction;
use App\Actions\Recording\ExpireSessionRecordingRequestsAction;
use App\Actions\Recording\ReconcileSessionRecordingsAction;
use App\Actions\Recording\StartSessionRecordingAction;
use App\Actions\Recording\StopSessionRecordingAction;
use App\Actions\Therapy\DeleteTherapyAction;
use App\Actions\Video\EndVideoSessionAction;
use App\Actions\Video\EnsureVideoIsAvailableForSessionAction;
use App\Actions\Video\RemovePersonFromLiveCallsAction;
use App\DTOs\CreateTherapyDTO;
use App\Enums\AdministratorTypeEnum;
use App\Enums\ReportStatusEnum;
use App\Enums\SessionRecordingConsentDecisionEnum;
use App\Enums\SessionRecordingDeletionReasonEnum;
use App\Enums\SessionRecordingStatusEnum;
use App\Events\SessionRecordingChangedEvent;
use App\Exceptions\RecordingInProgressException;
use App\Exceptions\RecordingNotAllowedException;
use App\Jobs\CopyInSessionRecordingJob;
use App\Jobs\DeleteWithdrawnSessionRecordingsJob;
use App\Jobs\EndSessionRecordingsJob;
use App\Jobs\ExpireSessionRecordingRequestJob;
use App\Jobs\StartSessionRecordingJob;
use App\Jobs\StopSessionRecordingJob;
use App\Models\Administrator;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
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
use App\Support\RecordingComplaintHold;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

// SCRUM-491 (TT-3.4d): asking to record, agreeing (per recording), expiry that looks the same as a decline,
// withdrawal at every stage, the call ending, the live update and the join payload -- through the HTTP routes, on the
// fake recording provider. Recording is on unless a test says otherwise.

beforeEach(function () {
    config(['video.provider' => 'fake', 'video.recording.enabled' => true]);
    // SCRUM-493: the copy-in queued when a recording reaches processing is held back here (its own tests are in
    // SessionRecordingPlaybackTest), so these see processing as before.
    Queue::fake([CopyInSessionRecordingJob::class]);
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
        // SCRUM-556: a running session is abandoned only before its end time -- the factory's end_time is arbitrary.
        'end_time' => now()->addHour(),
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
    // SCRUM-492: an agreement names the wording version shown (the current one here).
    return test()->actingAs($as)->postJson(route('sessions.video.recording.agree', ['sessionId' => $sessionId ?? $f['session']->id, 'recordingId' => $recordingId]), ['wordingVersion' => config('video.recording.consent_wording_version')]);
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

/** @return list<string|array> the statuses (or whole payloads) broadcast so far for this session */
function srcfBroadcasts(Session $session, bool $withVersions = false): array
{
    return Event::dispatched(SessionRecordingChangedEvent::class)
        ->map(fn (array $args) => $args[0])
        ->filter(fn (SessionRecordingChangedEvent $event) => $event->broadcastOn()[0]->name === "private-sessions.{$session->id}")
        ->map(fn (SessionRecordingChangedEvent $event) => $withVersions ? $event->broadcastWith() : $event->broadcastWith()['status'])
        ->values()
        ->all();
}

// --- Ask --------------------------------------------------------------------------------------------------------------

test('the counsellor asks: a consenting request with an expiry, nobody\'s agreement yet, and its expiry queued', function () {
    Queue::fake([CopyInSessionRecordingJob::class, ExpireSessionRecordingRequestJob::class]);
    // The expiry is compared to the second: frozen, so a second ticking over mid-test can't fail it.
    $this->freezeTime();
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

test('asking while the call\'s recording is past the asking stage is refused with its own code', function (SessionRecordingStatusEnum $status, array $attributes) {
    $f = srcfSession();
    srcfRecordingIn($f, $status, $attributes);

    srcfAsk($f)->assertStatus(409)->assertJson(['message' => RecordingInProgressException::MESSAGE, 'code' => RecordingInProgressException::CODE]);

    expect(SessionRecording::query()->count())->toBe(1);
})->with([
    // SCRUM-610: built when the test runs (Pest calls a closure argument then) -- a dataset value is fixed when the test
    // list is built, and a long serial run left this now() past the consent window.
    'both agreed, starting soon' => [SessionRecordingStatusEnum::consenting, fn () => ['consented_at' => now()]],
    'starting' => [SessionRecordingStatusEnum::starting, []],
    'recording' => [SessionRecordingStatusEnum::recording, []],
    'stopping' => [SessionRecordingStatusEnum::stopping, []],
]);

test('after a request runs out, the counsellor waits one consent window before asking again', function () {
    $f = srcfSession();
    $old = srcfAsked($f);

    $this->travel(121)->seconds();
    srcfAsk($f)->assertStatus(422)->assertJson(['message' => RecordingNotAllowedException::ASK_LIMIT]);
    expect(srcfJoin($f, $f['counsellorUser'])['canAsk'])->toBeFalse();

    $this->travel(120)->seconds();
    Event::fake([SessionRecordingChangedEvent::class]);
    $response = srcfAsk($f)->assertOk();

    // The unswept request is ended quietly and replaced: no not_recording flicker in between.
    expect($old->fresh()->status)->toBe(SessionRecordingStatusEnum::not_recorded)
        ->and($response->json('recordingId'))->not->toBe($old->id)
        ->and(SessionRecording::query()->find($response->json('recordingId'))->status)->toBe(SessionRecordingStatusEnum::consenting)
        ->and(srcfBroadcasts($f['session']))->toBe([]);
});

test('the counsellor may ask at most max_asks_per_session times in a session', function () {
    config(['video.recording.max_asks_per_session' => 2]);
    $f = srcfSession();

    foreach ([1, 2] as $ask) {
        // Each ended by a stop, not by running out, so no wait applies.
        StopSessionRecordingAction::new()->execute(srcfAsked($f));
    }

    srcfAsk($f)->assertStatus(422)->assertJson(['message' => RecordingNotAllowedException::ASK_LIMIT]);
    expect(SessionRecording::query()->count())->toBe(2)
        ->and(srcfJoin($f, $f['counsellorUser'])['canAsk'])->toBeFalse();
});

test('the ask limit comes from config, bounded', function (string $value, int $expected) {
    putenv("RECORDING_MAX_ASKS_PER_SESSION={$value}");

    try {
        $config = (require base_path('config/video.php'))['recording'];
    } finally {
        putenv('RECORDING_MAX_ASKS_PER_SESSION');
    }

    expect($config['max_asks_per_session'])->toBe($expected);
})->with([['', 3], ['5', 5], ['0', 3], ['11', 3], ['lots', 3]]);

test('asking needs the counsellor to be in the call', function () {
    $f = srcfSession();
    $f['call']->participantRowsFor($f['counsellorUser']->id)->update(['left_at' => now()]);

    srcfAsk($f)->assertStatus(422)->assertJson(['message' => RecordingNotAllowedException::NO_CALL]);
    expect(SessionRecording::query()->count())->toBe(0);
});

test('agreeing needs the person to still be in the call', function () {
    $f = srcfSession();
    $recording = srcfAsked($f);
    $f['call']->participantRowsFor($f['client']->id)->update(['left_at' => now(), 'removed_at' => now()]);

    srcfAgree($f, $f['client'], $recording->id)->assertStatus(422)->assertJson(['message' => RecordingNotAllowedException::NOT_IN_CALL]);
    expect(SessionRecordingConsent::query()->count())->toBe(0);
});

test('a finished recording earlier in the call doesn\'t stop a new request', function () {
    $f = srcfSession();
    srcfRecordingIn($f, SessionRecordingStatusEnum::available);

    srcfAsk($f)->assertOk()->assertJson(['status' => 'requested']);

    expect(SessionRecording::query()->count())->toBe(2);
});

// --- Agree ------------------------------------------------------------------------------------------------------------

test('both agreeing queues the start once, after the second agreement', function () {
    Queue::fake([CopyInSessionRecordingJob::class, StartSessionRecordingJob::class, ExpireSessionRecordingRequestJob::class]);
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
    Queue::fake([CopyInSessionRecordingJob::class, StartSessionRecordingJob::class, ExpireSessionRecordingRequestJob::class]);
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
    Queue::fake([CopyInSessionRecordingJob::class, StartSessionRecordingJob::class, ExpireSessionRecordingRequestJob::class]);
    $f = srcfSession();
    $first = srcfAsked($f);
    srcfAgree($f, $f['client'], $first->id)->assertOk();
    $this->travel(241)->seconds();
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
        ->toBe(['sessions.video.recording.agree', 'sessions.video.recording.ask', 'sessions.video.recording.state', 'sessions.video.recording.withdraw']);
});

test('a request without both agreements ends at its expiry the same way whether nobody answered or only the counsellor agreed', function () {
    // A client's "Don't record" sends nothing, so their side is the same in both; what differs is only whether the
    // counsellor agreed. Neither the outcome, its timing nor the broadcasts may differ.
    $outcome = function (bool $counsellorAgrees) {
        // Frozen to a whole second, so a real second ticking over mid-test can't shift the measured timing.
        test()->freezeSecond();
        $f = srcfSession();
        Event::fake([SessionRecordingChangedEvent::class]);
        $recording = srcfAsked($f);

        if ($counsellorAgrees) {
            srcfAgree($f, $f['counsellorUser'], $recording->id)->assertOk();
        }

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
            'broadcasts' => srcfBroadcasts($f['session'], withVersions: true),
        ];
    };

    $nobodyAnswered = $outcome(false);
    $counsellorOnly = $outcome(true);

    expect($nobodyAnswered)->toBe($counsellorOnly)
        ->and($nobodyAnswered['stillOpenJustBefore'])->toBe(SessionRecordingStatusEnum::consenting)
        ->and($nobodyAnswered['status'])->toBe(SessionRecordingStatusEnum::not_recorded)
        ->and($nobodyAnswered['endedAfterAsking'])->toBe(121)
        ->and($nobodyAnswered['broadcasts'])->toBe([['status' => 'requested', 'version' => 1], ['status' => 'not_recording', 'version' => 2]]);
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
    Queue::fake([CopyInSessionRecordingJob::class, StartSessionRecordingJob::class, ExpireSessionRecordingRequestJob::class]);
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
    Queue::fake([CopyInSessionRecordingJob::class, StopSessionRecordingJob::class]);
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

test('the live update is on the session\'s private channel and carries only the status and its version', function () {
    $event = new SessionRecordingChangedEvent(42, 'requested', 7);

    expect($event->broadcastOn())->toEqual([new PrivateChannel('sessions.42')])
        ->and($event->broadcastAs())->toBe('video-session.recording-changed')
        ->and($event->broadcastWith())->toBe(['status' => 'requested', 'version' => 7]);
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

    expect(srcfJoin($f, $f['counsellorUser']))->toBe(['status' => 'not_recording', 'version' => 0, 'canAsk' => true, 'canWithdraw' => false, 'askAgainInSeconds' => null, 'pendingConsent' => null])
        ->and(srcfJoin($f, $f['client']))->toBe(['status' => 'not_recording', 'version' => 0, 'canAsk' => false, 'canWithdraw' => false, 'askAgainInSeconds' => null, 'pendingConsent' => null]);
});

test('a join shows each person their own pending request, until they agree', function () {
    $f = srcfSession();
    $recording = srcfAsked($f);
    $pending = ['recordingId' => $recording->id, 'wordingVersion' => config('video.recording.consent_wording_version'), 'retentionDays' => (int) config('video.recording.retention_days')];

    expect(srcfJoin($f, $f['client'])['pendingConsent'])->toBe($pending)
        ->and(srcfJoin($f, $f['counsellorUser'])['pendingConsent'])->toBe($pending);

    srcfAgree($f, $f['client'], $recording->id)->assertOk();

    expect(srcfJoin($f, $f['client']))->toBe(['status' => 'requested', 'version' => 1, 'canAsk' => false, 'canWithdraw' => true, 'askAgainInSeconds' => null, 'pendingConsent' => null])
        // Nothing about the client's answer reaches the counsellor.
        ->and(srcfJoin($f, $f['counsellorUser']))->toBe(['status' => 'requested', 'version' => 1, 'canAsk' => true, 'canWithdraw' => true, 'askAgainInSeconds' => null, 'pendingConsent' => $pending]);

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

    expect(srcfJoin($f, $f['counsellorUser']))->toBe(['status' => 'requested', 'version' => 1, 'canAsk' => false, 'canWithdraw' => false, 'askAgainInSeconds' => null, 'pendingConsent' => null])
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

// --- Review fixes: withdrawal stays reachable, and does only database work in the request ------------------------------

test('withdrawing does only database work in the request; the provider side is queued on the urgent queue', function () {
    $f = srcfSession();
    $recording = srcfAsked($f);
    srcfBothAgree($f, $recording);
    $stoppedBefore = srcfFake()->stopped;
    Queue::fake([CopyInSessionRecordingJob::class, DeleteWithdrawnSessionRecordingsJob::class]);

    srcfWithdraw($f, $f['client'])->assertOk()->assertExactJson(['status' => 'not_recording']);

    $recording->refresh();
    expect($recording->status)->toBe(SessionRecordingStatusEnum::stopping)
        ->and($recording->stop_requested_at)->not->toBeNull()
        ->and(srcfFake()->stopped)->toBe($stoppedBefore);
    Queue::assertPushedOn('urgent', DeleteWithdrawnSessionRecordingsJob::class, fn ($job) => $job->sessionId === $f['session']->id);

    (new DeleteWithdrawnSessionRecordingsJob($f['session']->id))->handle();

    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::deleted)
        ->and($recording->fresh()->deletion_reason)->toBe(SessionRecordingDeletionReasonEnum::consent_withdrawn)
        ->and(srcfFake()->stopped)->toContain($recording->id);
});

test('withdrawing ends an open request at once', function () {
    Queue::fake([CopyInSessionRecordingJob::class, DeleteWithdrawnSessionRecordingsJob::class]);
    $f = srcfSession();
    $recording = srcfAsked($f);

    srcfWithdraw($f, $f['counsellorUser'])->assertOk()->assertExactJson(['status' => 'not_recording']);

    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::not_recorded);
});

test('the people recorded can still withdraw once the therapy or the session is deleted', function (string $deleted, string $who) {
    $f = srcfSession();
    $recording = srcfRecordingIn($f, SessionRecordingStatusEnum::available);
    $deleted === 'therapy' ? $f['therapy']->delete() : $f['session']->delete();

    srcfWithdraw($f, $f[$who])->assertOk();

    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::deleted)
        ->and($recording->fresh()->deletion_reason)->toBe(SessionRecordingDeletionReasonEnum::consent_withdrawn);
})->with(['therapy', 'session'])->with(['client', 'counsellorUser']);

test('a stranger still gets the generic denial on a deleted session', function () {
    $f = srcfSession();
    $recording = srcfRecordingIn($f, SessionRecordingStatusEnum::available);
    $f['session']->delete();

    srcfWithdraw($f, User::factory()->adult()->create())->assertStatus(422)->assertJson(['message' => EnsureVideoIsAvailableForSessionAction::NOT_ALLOWED_TO_JOIN]);

    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::available);
});

test('someone who answered or asked in the session may withdraw after leaving the therapy', function (string $who) {
    $f = srcfSession();
    $recording = srcfRecordingIn($f, SessionRecordingStatusEnum::available);
    SessionRecordingConsent::record($f['session'], $f['client'], SessionRecordingConsentDecisionEnum::agree, $recording);
    // The therapy moves to another counsellor, and its client changes too (as far as this check can tell).
    $f['therapy']->update([
        'counsellor_id' => Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id])->id,
        'addedby_id' => User::factory()->adult()->create()->id,
    ]);

    srcfWithdraw($f, $f[$who])->assertOk();

    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::deleted);
})->with([
    'the client, by their answer' => ['client'],
    'the counsellor, by their request' => ['counsellorUser'],
]);

test('draining the ask allowance never blocks a withdrawal', function () {
    $f = srcfSession();

    for ($i = 0; $i < 6; $i++) {
        srcfAsk($f);
    }
    srcfAsk($f)->assertStatus(429);

    srcfWithdraw($f, $f['counsellorUser'])->assertOk();
});

// --- Review fixes: a recording can't outlive its session or therapy ----------------------------------------------------

test('abandoning the session stops its recording, kept', function () {
    $f = srcfSession();
    $recording = srcfAsked($f);
    srcfBothAgree($f, $recording);

    $this->actingAs($f['counsellorUser'])->postJson(route('sessions.abandon', ['sessionId' => $f['session']->id]));

    expect($f['session']->fresh()->status)->toBe('ABANDONED')
        ->and($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::processing)
        ->and(srcfFake()->stopped)->toBe([$recording->id]);
});

test('a session ended with its therapy queues its recording\'s stop on the urgent queue', function () {
    Queue::fake([CopyInSessionRecordingJob::class, EndSessionRecordingsJob::class]);
    $f = srcfSession();
    $recording = srcfRecordingIn($f, SessionRecordingStatusEnum::recording);

    $f['therapy']->endSessions();

    Queue::assertPushedOn('urgent', EndSessionRecordingsJob::class, fn ($job) => $job->sessionId === $f['session']->id && $job->deleteWith === null);
    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::recording);
});

test('ending an ordinary session queues nothing', function () {
    Queue::fake([CopyInSessionRecordingJob::class, EndSessionRecordingsJob::class]);
    $f = srcfSession();

    $f['therapy']->endSessions();

    Queue::assertNotPushed(EndSessionRecordingsJob::class);
});

test('deleting the therapy deletes every recording of its sessions', function () {
    $f = srcfSession();
    $running = srcfRecordingIn($f, SessionRecordingStatusEnum::recording, ['provider_instance_id' => (string) Str::uuid(), 'provider_recording_id' => 'fake-rec-del']);
    $earlierSession = Session::factory()->create(['for_id' => $f['therapy']->id, 'for_type' => Therapy::class, 'status' => 'HELD']);
    $earlierCall = VideoSession::create(['session_id' => $earlierSession->id, 'provider' => 'fake', 'provider_room_id' => 'earlier', 'started_at' => now()->subDay(), 'ended_at' => now()->subDay()]);
    $kept = SessionRecording::create([
        'video_session_id' => $earlierCall->id, 'session_id' => $earlierSession->id, 'requested_by_user_id' => $f['counsellorUser']->id,
        'status' => SessionRecordingStatusEnum::available, 'provider' => 'fake',
    ]);
    config(['video.recording.enabled' => false]);

    DeleteTherapyAction::new()->execute(tap(new CreateTherapyDTO, fn ($dto) => $dto->therapy = $f['therapy']));

    foreach ([$running, $kept] as $recording) {
        expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::deleted)
            ->and($recording->fresh()->deletion_reason)->toBe(SessionRecordingDeletionReasonEnum::therapy_deleted);
    }
});

test('the reconciler stops a recording whose session is over or deleted, and deletes a deleted therapy\'s', function (Closure $end, SessionRecordingStatusEnum $expected, ?SessionRecordingDeletionReasonEnum $reason) {
    Queue::fake([CopyInSessionRecordingJob::class, EndSessionRecordingsJob::class, StopSessionRecordingJob::class]);
    $f = srcfSession();
    $recording = srcfRecordingIn($f, SessionRecordingStatusEnum::recording, ['provider_instance_id' => (string) Str::uuid(), 'provider_recording_id' => 'fake-rec-over']);
    $end($f);

    ReconcileSessionRecordingsAction::new()->execute();

    expect($recording->fresh()->status)->toBe($expected)
        ->and($recording->fresh()->deletion_reason)->toBe($reason)
        ->and(srcfFake()->stopped)->toContain($recording->id);
})->with([
    'held (no stop hook on this path)' => [fn (array $f) => $f['session']->update(['status' => 'HELD']), SessionRecordingStatusEnum::processing, null],
    'session deleted' => [fn (array $f) => $f['session']->delete(), SessionRecordingStatusEnum::processing, null],
    'therapy deleted' => [fn (array $f) => $f['therapy']->delete(), SessionRecordingStatusEnum::deleted, SessionRecordingDeletionReasonEnum::therapy_deleted],
]);

test('a recording in a session still in progress is left alone by that step', function () {
    $f = srcfSession();
    $recording = srcfRecordingIn($f, SessionRecordingStatusEnum::recording, ['provider_instance_id' => (string) Str::uuid(), 'provider_recording_id' => 'fake-rec-live']);

    $counts = ReconcileSessionRecordingsAction::new()->execute();

    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::recording)
        ->and($counts['stoppedSessionOver'])->toBe(0);
});

test('a call ended inside a database transaction stops its recording only after commit', function () {
    $f = srcfSession();
    $recording = srcfAsked($f);
    srcfBothAgree($f, $recording);
    $inside = null;

    DB::transaction(function () use ($f, &$inside) {
        EndVideoSessionAction::new()->execute($f['session']);
        $inside = srcfFake()->stopped;
    });

    expect($inside)->toBe([])
        ->and(srcfFake()->stopped)->toBe([$recording->id]);
});

// --- Review fixes: the version -----------------------------------------------------------------------------------------

test('every announcement carries a version higher than the last, and the join payload the current one', function () {
    Event::fake([SessionRecordingChangedEvent::class]);
    $f = srcfSession();
    $recording = srcfAsked($f);
    srcfBothAgree($f, $recording);
    $this->actingAs($f['client'])->postJson(route('sessions.video.end', ['sessionId' => $f['session']->id]))->assertOk();

    $sent = srcfBroadcasts($f['session'], withVersions: true);

    expect($sent)->toBe([
        ['status' => 'requested', 'version' => 1], ['status' => 'recording', 'version' => 2], ['status' => 'not_recording', 'version' => 3],
    ])
        ->and(SessionRecording::publicStateForSession($f['session']->id))->toBe(['not_recording', 3]);
});

// --- Security re-check lows ----------------------------------------------------------------------------------------------

test('a counsellor assigned later can\'t withdraw for a past session; the one who was there still can', function () {
    $f = srcfSession();
    $recording = srcfRecordingIn($f, SessionRecordingStatusEnum::available);
    $newCounsellorUser = User::factory()->adult()->create();
    $f['therapy']->update(['counsellor_id' => Counsellor::factory()->create(['user_id' => $newCounsellorUser->id])->id]);

    srcfWithdraw($f, $newCounsellorUser)->assertStatus(422)->assertJson(['message' => EnsureVideoIsAvailableForSessionAction::NOT_ALLOWED_TO_JOIN]);
    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::available)
        ->and(SessionRecordingConsent::query()->count())->toBe(0);

    srcfWithdraw($f, $f['counsellorUser'])->assertOk();
    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::deleted);
});

test('the reconciler\'s backstop steps use at most half the run\'s provider-call budget', function () {
    config(['video.recording.reconcile_max_provider_calls' => 4]);
    $recordings = collect(range(1, 3))->map(function () {
        $f = srcfSession();
        $f['session']->update(['status' => 'HELD']);

        return srcfRecordingIn($f, SessionRecordingStatusEnum::consenting);
    });

    $counts = ReconcileSessionRecordingsAction::new()->execute();

    expect($counts['stoppedSessionOver'])->toBe(2)
        ->and($recordings->filter(fn ($recording) => $recording->fresh()->status === SessionRecordingStatusEnum::not_recorded))->toHaveCount(2);
});

test('a recording the backstop keeps failing to delete is skipped after five runs, logged once a day', function () {
    $f = srcfSession();
    $recording = srcfRecordingIn($f, SessionRecordingStatusEnum::available, ['disk' => 'session_recordings', 'path' => 'stuck.m4a']);
    SessionRecordingConsent::record($f['session'], $f['client'], SessionRecordingConsentDecisionEnum::withdraw);
    $disk = Mockery::mock();
    $disk->shouldReceive('delete')->andReturn(false);
    $disk->shouldReceive('files')->andReturn([]);
    Storage::shouldReceive('disk')->andReturn($disk);
    Log::spy();

    foreach (range(1, 5) as $run) {
        expect(ReconcileSessionRecordingsAction::new()->execute()['errors'])->toBeGreaterThanOrEqual(1);
    }
    $sixth = ReconcileSessionRecordingsAction::new()->execute();
    $seventh = ReconcileSessionRecordingsAction::new()->execute();

    expect($sixth['backstopSkipped'])->toBe(1)
        ->and($seventh['backstopSkipped'])->toBe(1)
        ->and($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::available);
    $disk->shouldHaveReceived('delete')->times(5);
    Log::shouldHaveReceived('error')->withArgs(fn ($message) => str_contains($message, 'keeps failing'))->once();
});

test('the session\'s recording version never goes out with the session', function () {
    $f = srcfSession();

    expect($f['session']->fresh()->toArray())->not->toHaveKey('recording_status_version');
});

// --- The user's decision: complaints hold recordings; therapy deletion and the admin's choice -------------------------

function srcfComplaint(Model $about, ReportStatusEnum $status = ReportStatusEnum::open): Report
{
    $report = new Report(['description' => 'A complaint.', 'data' => []]);
    $report->addedby()->associate(User::factory()->adult()->create());
    $report->reportable()->associate($about);
    $report->save();
    $report->forceFill(['status' => $status->value])->save();

    return $report;
}

function srcfDeleteTherapy(array $f, User $as, bool $deleteRecordingsNow = false)
{
    return test()->actingAs($as)->delete(route('therapies.delete', ['therapyId' => $f['therapy']->id]), ['deleteRecordingsNow' => $deleteRecordingsNow]);
}

test('a complaint holds a session\'s recordings while it is open or under review, about the session or its therapy', function (Closure $about, ReportStatusEnum $status, bool $held) {
    $f = srcfSession();
    srcfComplaint($about($f), $status);

    expect(RecordingComplaintHold::isHeld($f['session']))->toBe($held)
        ->and(RecordingComplaintHold::isHeld($f['session']->id))->toBe($held);
})->with([
    'the session, open' => [fn (array $f) => $f['session'], ReportStatusEnum::open, true],
    'the session, under review' => [fn (array $f) => $f['session'], ReportStatusEnum::under_review, true],
    'the session, resolved' => [fn (array $f) => $f['session'], ReportStatusEnum::resolved, false],
    'the session, dismissed' => [fn (array $f) => $f['session'], ReportStatusEnum::dismissed, false],
    'the therapy, open' => [fn (array $f) => $f['therapy'], ReportStatusEnum::open, true],
    'another session, open' => [fn () => srcfSession()['session'], ReportStatusEnum::open, false],
    'a person, open' => [fn (array $f) => $f['client'], ReportStatusEnum::open, false],
]);

test('the hold still applies once the therapy and the session are deleted, and its query form agrees', function () {
    $f = srcfSession();
    $recording = srcfRecordingIn($f, SessionRecordingStatusEnum::available);
    srcfComplaint($f['therapy']);
    $f['session']->delete();
    $f['therapy']->delete();

    expect(RecordingComplaintHold::isHeld($f['session']->id))->toBeTrue()
        ->and(RecordingComplaintHold::scope(SessionRecording::query())->pluck('id')->all())->toBe([$recording->id])
        ->and(RecordingComplaintHold::scope(SessionRecording::query(), held: false)->count())->toBe(0);
});

test('deleting a therapy with no open complaint deletes its recordings now', function () {
    $f = srcfSession();
    $recording = srcfRecordingIn($f, SessionRecordingStatusEnum::available);
    srcfComplaint($f['session'], ReportStatusEnum::resolved);

    srcfDeleteTherapy($f, $f['client']);

    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::deleted)
        ->and($recording->fresh()->deletion_reason)->toBe(SessionRecordingDeletionReasonEnum::therapy_deleted);
});

test('deleting a therapy under an open complaint keeps the session\'s recordings, stopped, with a shorter expiry', function () {
    // Frozen: the expiries are compared to the second (SCRUM-492 -- seen flaking across a second boundary).
    $this->freezeTime();
    $f = srcfSession();
    $recording = srcfAsked($f);
    srcfBothAgree($f, $recording);
    $available = srcfRecordingIn($f, SessionRecordingStatusEnum::available, ['expires_at' => now()->addDays(2), 'video_session_id' => VideoSession::create(['session_id' => $f['session']->id, 'provider' => 'fake', 'provider_room_id' => 'old', 'started_at' => now()->subHour(), 'ended_at' => now()->subHour()])->id]);
    srcfComplaint($f['session']);

    srcfDeleteTherapy($f, $f['client']);

    $recording->refresh();
    expect($recording->status)->toBe(SessionRecordingStatusEnum::processing)
        ->and(srcfFake()->stopped)->toBe([$recording->id])
        ->and($recording->kept_after_therapy_deletion_at)->not->toBeNull()
        ->and($recording->expires_at->timestamp)->toBe(now()->addDays(7)->timestamp)
        // Its own expiry was already sooner: kept.
        ->and($available->fresh()->expires_at->timestamp)->toBe(now()->addDays(2)->timestamp)
        ->and($available->fresh()->status)->toBe(SessionRecordingStatusEnum::available);

    // The reconciler leaves them alone while the complaint is open, even past their expiry.
    $this->travel(8)->days();
    ReconcileSessionRecordingsAction::new()->execute();
    expect($recording->fresh()->status)->not->toBe(SessionRecordingStatusEnum::deleted)
        ->and($available->fresh()->status)->toBe(SessionRecordingStatusEnum::available);
});

test('once the complaint is closed, a kept recording goes at its expiry -- not before', function () {
    $f = srcfSession();
    $recording = srcfRecordingIn($f, SessionRecordingStatusEnum::available);
    $complaint = srcfComplaint($f['session']);
    srcfDeleteTherapy($f, $f['client']);
    expect($recording->fresh()->kept_after_therapy_deletion_at)->not->toBeNull();

    $complaint->forceFill(['status' => ReportStatusEnum::resolved->value])->save();
    $counts = ReconcileSessionRecordingsAction::new()->execute();
    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::available)
        ->and($counts['therapyDeleted'])->toBe(0);

    $this->travel(7)->days();
    $this->travel(2)->minutes();
    $counts = ReconcileSessionRecordingsAction::new()->execute();
    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::deleted)
        ->and($recording->fresh()->deletion_reason)->toBe(SessionRecordingDeletionReasonEnum::therapy_deleted)
        ->and($counts['therapyDeleted'])->toBe(1);
});

test('the reconciler\'s therapy-deleted backstop keeps a held recording instead of deleting it', function () {
    $f = srcfSession();
    $recording = srcfRecordingIn($f, SessionRecordingStatusEnum::available);
    srcfComplaint($f['therapy']);
    // Deleted without the action (a path with no hook): only the reconciler acts.
    $f['therapy']->delete();

    $counts = ReconcileSessionRecordingsAction::new()->execute();

    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::available)
        ->and($recording->fresh()->kept_after_therapy_deletion_at)->not->toBeNull()
        ->and($counts['keptForComplaint'])->toBe(1)
        ->and(ReconcileSessionRecordingsAction::new()->execute()['keptForComplaint'])->toBe(0);
});

test('an administrator\'s "delete the recordings now" deletes them despite an open complaint', function () {
    Log::spy();
    $f = srcfSession();
    $recording = srcfRecordingIn($f, SessionRecordingStatusEnum::available);
    srcfComplaint($f['session']);
    $admin = srcfAdmin();

    srcfDeleteTherapy($f, $admin, deleteRecordingsNow: true);

    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::deleted)
        ->and($recording->fresh()->deletion_reason)->toBe(SessionRecordingDeletionReasonEnum::admin_deleted);
    Log::shouldHaveReceived('notice')->withArgs(fn ($message, $context) => str_contains($message, 'An administrator deleted') && $context['admin_user_id'] === $admin->id)->once();
});

test('"delete the recordings now" from anyone but an administrator is ignored', function () {
    $f = srcfSession();
    $recording = srcfRecordingIn($f, SessionRecordingStatusEnum::available);
    srcfComplaint($f['session']);

    srcfDeleteTherapy($f, $f['client'], deleteRecordingsNow: true);

    expect($f['therapy']->fresh()->trashed())->toBeTrue()
        ->and($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::available)
        ->and($recording->fresh()->kept_after_therapy_deletion_at)->not->toBeNull();
});

test('an administrator deleting without the box ticked follows the complaint rule', function () {
    $f = srcfSession();
    $recording = srcfRecordingIn($f, SessionRecordingStatusEnum::available);
    srcfComplaint($f['session']);

    srcfDeleteTherapy($f, srcfAdmin());

    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::available);
});

test('withdrawal deletes at once even under an open complaint', function () {
    $f = srcfSession();
    $recording = srcfRecordingIn($f, SessionRecordingStatusEnum::available);
    srcfComplaint($f['session']);

    srcfWithdraw($f, $f['client'])->assertOk();

    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::deleted)
        ->and($recording->fresh()->deletion_reason)->toBe(SessionRecordingDeletionReasonEnum::consent_withdrawn);
});

test('the deleted-therapy window comes from config, bounded', function (string $value, int $expected) {
    putenv("RECORDING_DELETED_THERAPY_RETENTION_DAYS={$value}");

    try {
        $config = (require base_path('config/video.php'))['recording'];
    } finally {
        putenv('RECORDING_DELETED_THERAPY_RETENTION_DAYS');
    }

    expect($config['deleted_therapy_retention_days'])->toBe($expected);
})->with([['', 7], ['14', 14], ['0', 7], ['31', 7], ['a week', 7]]);

// --- Complaint hold review fixes ---------------------------------------------------------------------------------------

test('under an open complaint a counsellor\'s withdrawal stops and keeps the recordings, and they go once it closes', function () {
    Log::spy();
    $f = srcfSession();
    $recording = srcfAsked($f);
    srcfBothAgree($f, $recording);
    $complaint = srcfComplaint($f['session']);

    srcfWithdraw($f, $f['counsellorUser'])->assertOk();

    $recording->refresh();
    expect($recording->status)->toBe(SessionRecordingStatusEnum::processing)
        ->and($recording->withdrawal_pending_at)->not->toBeNull()
        ->and(srcfFake()->stopped)->toBe([$recording->id])
        ->and(SessionRecordingConsent::sessionHasWithdrawal($f['session']->id))->toBeTrue();
    srcfAsk($f)->assertStatus(422)->assertJson(['message' => RecordingNotAllowedException::WITHDRAWN]);
    Log::shouldHaveReceived('notice')->withArgs(fn ($message, $context) => str_contains($message, 'deferred by an open complaint') && $context['report_ids'] === [$complaint->id])->once();

    ReconcileSessionRecordingsAction::new()->execute();
    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::processing);

    $complaint->forceFill(['status' => ReportStatusEnum::dismissed->value])->save();
    ReconcileSessionRecordingsAction::new()->execute();
    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::deleted)
        ->and($recording->fresh()->deletion_reason)->toBe(SessionRecordingDeletionReasonEnum::consent_withdrawn);
});

test('the client\'s withdrawal under an open complaint deletes at once, and says so in the log', function () {
    Log::spy();
    $f = srcfSession();
    $recording = srcfRecordingIn($f, SessionRecordingStatusEnum::available);
    $complaint = srcfComplaint($f['therapy']);

    srcfWithdraw($f, $f['client'])->assertOk();

    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::deleted);
    Log::shouldHaveReceived('notice')->withArgs(fn ($message, $context) => str_contains($message, 'client\'s withdrawal deleted') && $context['report_ids'] === [$complaint->id])->once();
});

test('a hold keeps a recording at most complaint_hold_max_days past its due deletion, then it goes', function () {
    Log::spy();
    config(['video.recording.complaint_hold_max_days' => 10]);
    $f = srcfSession();
    $recording = srcfRecordingIn($f, SessionRecordingStatusEnum::available);
    srcfComplaint($f['session']);
    srcfDeleteTherapy($f, $f['client']);
    $recording->refresh();
    expect($recording->kept_after_therapy_deletion_at)->not->toBeNull()
        ->and(RecordingComplaintHold::holds($recording))->toBeTrue();

    $this->travel(7 + 10)->days();
    $this->travel(1)->minutes();
    expect(RecordingComplaintHold::holds($recording->fresh()))->toBeFalse()
        ->and(RecordingComplaintHold::isHeld($f['session']))->toBeTrue();

    ReconcileSessionRecordingsAction::new()->execute();

    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::deleted);
    Log::shouldHaveReceived('notice')->withArgs(fn ($message) => str_contains($message, 'the hold reached its limit'))->once();
});

test('a deferred withdrawal is capped from when it was made', function () {
    config(['video.recording.complaint_hold_max_days' => 5]);
    $f = srcfSession();
    $recording = srcfRecordingIn($f, SessionRecordingStatusEnum::available);
    srcfComplaint($f['session']);
    srcfWithdraw($f, $f['counsellorUser'])->assertOk();

    $this->travel(4)->days();
    ReconcileSessionRecordingsAction::new()->execute();
    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::available);

    $this->travel(2)->days();
    ReconcileSessionRecordingsAction::new()->execute();
    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::deleted);
});

test('the complaint hold cap comes from config, bounded', function (string $value, int $expected) {
    putenv("RECORDING_COMPLAINT_HOLD_MAX_DAYS={$value}");

    try {
        $config = (require base_path('config/video.php'))['recording'];
    } finally {
        putenv('RECORDING_COMPLAINT_HOLD_MAX_DAYS');
    }

    expect($config['complaint_hold_max_days'])->toBe($expected);
})->with([['', 90], ['30', 30], ['0', 90], ['366', 90], ['forever', 90]]);

test('the administrator\'s report page says how many recordings the report is holding', function () {
    $f = srcfSession();
    srcfRecordingIn($f, SessionRecordingStatusEnum::available);
    srcfRecordingIn($f, SessionRecordingStatusEnum::not_recorded, ['video_session_id' => VideoSession::create(['session_id' => $f['session']->id, 'provider' => 'fake', 'provider_room_id' => 'x', 'started_at' => now(), 'ended_at' => now()])->id]);
    $open = srcfComplaint($f['therapy']);
    $closed = srcfComplaint($f['session'], ReportStatusEnum::resolved);
    $admin = srcfAdmin();

    $this->actingAs($admin)->get(route('administrator.reports.show', ['report' => $open->id]))
        ->assertOk()->assertInertia(fn ($page) => $page->where('heldRecordings', 1));
    $this->actingAs($admin)->get(route('administrator.reports.show', ['report' => $closed->id]))
        ->assertOk()->assertInertia(fn ($page) => $page->where('heldRecordings', 0));
});

test('the administrator\'s choice is recorded with the deletion, so the reconciler carries it out if the job never runs', function () {
    Queue::fake([CopyInSessionRecordingJob::class, EndSessionRecordingsJob::class]);
    $f = srcfSession();
    $recording = srcfRecordingIn($f, SessionRecordingStatusEnum::available);
    srcfComplaint($f['session']);
    $admin = srcfAdmin();

    srcfDeleteTherapy($f, $admin, deleteRecordingsNow: true);
    $recording->refresh();
    expect($recording->status)->toBe(SessionRecordingStatusEnum::available)
        ->and($recording->admin_delete_requested_at)->not->toBeNull()
        ->and($recording->admin_delete_requested_by)->toBe($admin->id);

    $counts = ReconcileSessionRecordingsAction::new()->execute();

    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::deleted)
        ->and($recording->fresh()->deletion_reason)->toBe(SessionRecordingDeletionReasonEnum::admin_deleted)
        ->and($counts['adminDeleted'])->toBe(1);
});

// SCRUM-587: an administrator who takes part deletes it only as who they are there -- its client may delete their own
// therapy (the flag ignored and logged); its counsellor can't delete a client's therapy at all, administrator or not.
test('an administrator who takes part in the therapy can\'t delete its recordings now', function () {
    Log::spy();
    $f = srcfSession();
    Administrator::factory()->create(['user_id' => $f['counsellorUser']->id, 'type' => AdministratorTypeEnum::super->value]);
    Administrator::factory()->create(['user_id' => $f['client']->id, 'type' => AdministratorTypeEnum::super->value]);
    $recording = srcfRecordingIn($f, SessionRecordingStatusEnum::available);
    srcfComplaint($f['session']);

    srcfDeleteTherapy($f, $f['counsellorUser']->fresh(), deleteRecordingsNow: true);
    expect(Therapy::query()->find($f['therapy']->id))->not->toBeNull();

    srcfDeleteTherapy($f, $f['client']->fresh(), deleteRecordingsNow: true);
    expect(Therapy::query()->find($f['therapy']->id))->toBeNull();

    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::available)
        ->and($recording->fresh()->admin_delete_requested_at)->toBeNull();
    Log::shouldHaveReceived('notice')->withArgs(fn ($message) => str_contains($message, 'involved in a therapy'))->once();
});

test('whoever deletes a therapy is told when a complaint keeps some recordings', function () {
    $f = srcfSession();
    srcfRecordingIn($f, SessionRecordingStatusEnum::available);
    srcfComplaint($f['session']);

    $this->actingAs($f['client'])->deleteJson(route('therapies.delete', ['therapyId' => $f['therapy']->id]))
        ->assertOk()->assertJson(['recordingsKeptMessage' => __('therapy.recordings.kept_after_delete', ['days' => 7])]);

    $g = srcfSession();
    srcfRecordingIn($g, SessionRecordingStatusEnum::available);
    $this->actingAs($g['client'])->delete(route('therapies.delete', ['therapyId' => $g['therapy']->id]))
        ->assertRedirect(route('home'))->assertSessionHas('successAlert', __('therapy.delete.done'));

    $h = srcfSession();
    srcfRecordingIn($h, SessionRecordingStatusEnum::available);
    srcfComplaint($h['session']);
    $this->actingAs($h['client'])->delete(route('therapies.delete', ['therapyId' => $h['therapy']->id]))
        ->assertRedirect(route('home'))->assertSessionHas('successAlert', __('therapy.recordings.kept_after_delete', ['days' => 7]));
});

test('keeping a recording whose stop failed reports failure, so the queued run retries the stop', function () {
    $f = srcfSession();
    $recording = srcfRecordingIn($f, SessionRecordingStatusEnum::recording, ['provider_instance_id' => (string) Str::uuid(), 'provider_recording_id' => 'fake-rec-keep']);
    srcfComplaint($f['session']);
    srcfFake()->failNext('stop');

    $ended = EndSessionRecordingsAction::new()->endOne($recording, SessionRecordingDeletionReasonEnum::therapy_deleted);

    expect($ended)->toBeFalse()
        ->and($recording->fresh()->kept_after_therapy_deletion_at)->not->toBeNull()
        ->and($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::stopping);
    expect(EndSessionRecordingsAction::new()->endOne($recording->fresh(), SessionRecordingDeletionReasonEnum::therapy_deleted))->toBeTrue()
        ->and($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::processing);
});

test('keeping a recording for a complaint is logged with the report ids and the new expiry', function () {
    Log::spy();
    $f = srcfSession();
    srcfRecordingIn($f, SessionRecordingStatusEnum::available);
    $complaint = srcfComplaint($f['session']);

    srcfDeleteTherapy($f, $f['client']);

    Log::shouldHaveReceived('info')->withArgs(fn ($message, $context = []) => str_contains($message, 'kept because of an open complaint') && $context['report_ids'] === [$complaint->id] && isset($context['expires_at']))->once();
});

test('deleting a group therapy flashes its success message for the page the owner lands on', function () {
    $owner = User::factory()->adult()->create();
    $group = GroupTherapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $owner->id]);

    $this->actingAs($owner)->delete(route('group.therapies.delete', ['groupTherapyId' => $group->id]))
        ->assertRedirect(route('home'))->assertSessionHas('successAlert', __('therapy.delete.group_done'));
});
