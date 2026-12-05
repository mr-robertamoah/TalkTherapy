<?php

use App\Actions\Recording\DeleteSessionRecordingAction;
use App\Actions\Recording\StartSessionRecordingAction;
use App\Actions\Recording\StopSessionRecordingAction;
use App\Enums\SessionRecordingConsentDecisionEnum;
use App\Enums\SessionRecordingDeletionReasonEnum;
use App\Enums\SessionRecordingStatusEnum;
use App\Jobs\CopyInSessionRecordingJob;
use App\Jobs\StartSessionRecordingJob;
use App\Jobs\StopSessionRecordingJob;
use App\Models\Counsellor;
use App\Models\Session;
use App\Models\SessionRecording;
use App\Models\SessionRecordingConsent;
use App\Models\Therapy;
use App\Models\User;
use App\Models\VideoSession;
use App\Services\Fake\FakeRecordingProvider;
use App\Services\Recording\RecordingProviderException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

// SCRUM-490 (TT-3.4c): the start, stop and delete actions and their jobs, on the fake recording provider.

beforeEach(function () {
    config(['video.provider' => 'fake', 'video.recording.enabled' => true]);
    // SCRUM-493: the copy-in queued when a recording reaches processing is held back here (its own tests are in
    // SessionRecordingPlaybackTest), so these see processing as before.
    Queue::fake([CopyInSessionRecordingJob::class]);
});

function srlcFake(): FakeRecordingProvider
{
    return app(FakeRecordingProvider::class);
}

// A 1:1 adult online session in progress, its open fake call, and a recording both people agreed to.
function srlcRecording(SessionRecordingStatusEnum $status = SessionRecordingStatusEnum::consenting, bool $consented = true, array $attributes = []): SessionRecording
{
    $client = User::factory()->adult()->create();
    $counsellorUser = User::factory()->adult()->create();
    $therapy = Therapy::factory()->create([
        'addedby_type' => User::class, 'addedby_id' => $client->id,
        'counsellor_id' => Counsellor::factory()->create(['user_id' => $counsellorUser->id])->id,
        'anonymous' => false, 'public' => false,
    ]);
    $session = Session::factory()->create([
        'for_id' => $therapy->id, 'for_type' => Therapy::class, 'type' => 'ONLINE', 'status' => 'IN_SESSION', 'start_time' => now(),
    ]);
    $videoSession = VideoSession::create([
        'session_id' => $session->id, 'provider' => 'fake', 'provider_room_id' => "fake-session-{$session->id}", 'started_at' => now(),
    ]);
    $recording = SessionRecording::create(array_merge([
        'video_session_id' => $videoSession->id, 'session_id' => $session->id, 'requested_by_user_id' => $counsellorUser->id,
        'status' => $status, 'provider' => 'fake',
    ], $attributes));

    if ($consented) {
        foreach ([$client, $counsellorUser] as $person) {
            SessionRecordingConsent::record($session, $person, SessionRecordingConsentDecisionEnum::agree, $recording);
        }
    }

    return $recording;
}

function srlcStart(SessionRecording $recording): SessionRecording
{
    StartSessionRecordingAction::new()->execute($recording);

    return $recording->fresh();
}

function srlcClientOf(SessionRecording $recording): User
{
    return $recording->session->for->addedby;
}

// --- Start ------------------------------------------------------------------------------------------------------------

test('a consented recording starts at the provider with our instance id and becomes recording', function () {
    $recording = srlcStart(srlcRecording());

    expect($recording->status)->toBe(SessionRecordingStatusEnum::recording)
        ->and($recording->provider_instance_id)->not->toBeNull()
        ->and($recording->provider_recording_id)->toStartWith('fake-rec-')
        ->and(srlcFake()->started)->toBe([$recording->provider_instance_id]);
});

test('the start job runs the start', function () {
    $recording = srlcRecording();

    StartSessionRecordingJob::dispatchSync($recording->id);

    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::recording)
        ->and((new StartSessionRecordingJob($recording->id))->tries)->toBe(1);
});

test('the start re-checks the toggle when it runs: recording switched off meanwhile is not recorded, the provider never called', function () {
    $recording = srlcRecording();
    config(['video.recording.enabled' => false]);

    expect(srlcStart($recording)->status)->toBe(SessionRecordingStatusEnum::not_recorded)
        ->and(srlcFake()->started)->toBe([]);
});

test('the start re-checks the eligibility gate for both people when it runs', function (Closure $breakIt) {
    $recording = srlcRecording();
    $breakIt($recording);

    expect(srlcStart($recording)->status)->toBe(SessionRecordingStatusEnum::not_recorded)
        ->and(srlcFake()->started)->toBe([]);
})->with([
    'the session is no longer in progress' => [fn (SessionRecording $recording) => $recording->session->update(['status' => 'HELD'])],
    'the client is a minor' => [fn (SessionRecording $recording) => srlcClientOf($recording)->update(['dob' => now()->subYears(15)->toDateString()])],
    'the counsellor is a minor' => [fn (SessionRecording $recording) => $recording->session->for->counsellor->user->update(['dob' => now()->subYears(16)->toDateString()])],
    'the therapy became anonymous' => [fn (SessionRecording $recording) => $recording->session->for->update(['anonymous' => true])],
    'the provider is no longer a recording one' => [fn () => config(['video.provider' => 'chime'])],
]);

test('the start re-checks both consents when it runs', function (Closure $consents) {
    $recording = srlcRecording(consented: false);
    $consents($recording);

    expect(srlcStart($recording)->status)->toBe(SessionRecordingStatusEnum::not_recorded)
        ->and(srlcFake()->started)->toBe([]);
})->with([
    'nobody agreed' => [fn () => null],
    'only the counsellor agreed' => [fn (SessionRecording $recording) => SessionRecordingConsent::record($recording->session, $recording->requestedBy, SessionRecordingConsentDecisionEnum::agree, $recording)],
    'both agreed, then one withdrew' => [function (SessionRecording $recording) {
        SessionRecordingConsent::record($recording->session, $recording->requestedBy, SessionRecordingConsentDecisionEnum::agree, $recording);
        SessionRecordingConsent::record($recording->session, srlcClientOf($recording), SessionRecordingConsentDecisionEnum::agree, $recording);
        SessionRecordingConsent::record($recording->session, srlcClientOf($recording), SessionRecordingConsentDecisionEnum::withdraw, $recording);
    }],
]);

test('an agreement to an earlier recording in the session doesn\'t start a new one', function () {
    $first = srlcStart(srlcRecording());
    StopSessionRecordingAction::new()->execute($first);
    $first->update(['status' => SessionRecordingStatusEnum::available]);
    $second = SessionRecording::create([
        'video_session_id' => $first->video_session_id, 'session_id' => $first->session_id,
        'requested_by_user_id' => $first->requested_by_user_id, 'status' => SessionRecordingStatusEnum::consenting, 'provider' => 'fake',
    ]);

    expect(srlcStart($second)->status)->toBe(SessionRecordingStatusEnum::not_recorded)
        ->and(srlcFake()->started)->toHaveCount(1);
});

test('a fresh agreement from both to the new recording starts it', function () {
    $first = srlcStart(srlcRecording());
    StopSessionRecordingAction::new()->execute($first);
    $first->update(['status' => SessionRecordingStatusEnum::available]);
    $second = SessionRecording::create([
        'video_session_id' => $first->video_session_id, 'session_id' => $first->session_id,
        'requested_by_user_id' => $first->requested_by_user_id, 'status' => SessionRecordingStatusEnum::consenting, 'provider' => 'fake',
    ]);
    foreach ([srlcClientOf($second), $second->requestedBy] as $person) {
        SessionRecordingConsent::record($second->session, $person, SessionRecordingConsentDecisionEnum::agree, $second);
    }

    expect(srlcStart($second)->status)->toBe(SessionRecordingStatusEnum::recording);
});

test('the start sets start_sent_at when it tells the provider', function () {
    expect(srlcStart(srlcRecording())->start_sent_at)->not->toBeNull();
});

test('the start is refused once the call has ended', function () {
    $recording = srlcRecording();
    $recording->videoSession->update(['ended_at' => now()]);

    expect(srlcStart($recording)->status)->toBe(SessionRecordingStatusEnum::not_recorded)
        ->and(srlcFake()->started)->toBe([]);
});

test('a stop asked for before the start ran means it is not recorded', function () {
    $recording = srlcRecording(attributes: ['stop_requested_at' => now()]);

    expect(srlcStart($recording)->status)->toBe(SessionRecordingStatusEnum::not_recorded)
        ->and(srlcFake()->started)->toBe([]);
});

test('the start only moves a consenting recording', function (SessionRecordingStatusEnum $status) {
    $recording = srlcRecording($status);

    expect(srlcStart($recording)->status)->toBe($status)
        ->and(srlcFake()->started)->toBe([]);
})->with([
    SessionRecordingStatusEnum::requested, SessionRecordingStatusEnum::starting, SessionRecordingStatusEnum::recording,
    SessionRecordingStatusEnum::processing, SessionRecordingStatusEnum::not_recorded, SessionRecordingStatusEnum::deleted,
]);

test('running the start twice starts the provider once', function () {
    $recording = srlcRecording();

    srlcStart($recording);
    srlcStart($recording);

    expect(srlcFake()->started)->toHaveCount(1);
});

test('a provider failure on start fails the recording, and is not retried', function () {
    $recording = srlcRecording();
    srlcFake()->failNext('start');

    expect(srlcStart($recording)->status)->toBe(SessionRecordingStatusEnum::failed);
});

test('a stop that comes while the provider is starting stops and deletes what it started', function (bool $withdrawn, SessionRecordingDeletionReasonEnum $reason) {
    $recording = srlcRecording();
    $fake = Mockery::mock(FakeRecordingProvider::class)->makePartial();
    // The stop lands between our starting update and the provider's answer.
    $fake->shouldReceive('start')->once()->andReturnUsing(function ($videoSession, SessionRecording $starting) use ($withdrawn) {
        expect($starting->fresh()->status)->toBe(SessionRecordingStatusEnum::starting);
        if ($withdrawn) {
            SessionRecordingConsent::record($starting->session, srlcClientOf($starting), SessionRecordingConsentDecisionEnum::withdraw, $starting);
        }
        StopSessionRecordingAction::new()->execute($starting);

        return 'fake-rec-late';
    });
    app()->instance(FakeRecordingProvider::class, $fake);

    $recording = srlcStart($recording);

    expect($recording->status)->toBe(SessionRecordingStatusEnum::deleted)
        ->and($recording->deletion_reason)->toBe($reason)
        ->and($recording->provider_recording_id)->toBe('fake-rec-late')
        ->and($recording->provider_deleted_at)->not->toBeNull()
        ->and($fake->stopped)->toContain($recording->id)
        ->and($fake->deleted)->toBe([$recording->id]);
})->with([
    'the session ended' => [false, SessionRecordingDeletionReasonEnum::stopped_while_starting],
    'a withdrawal' => [true, SessionRecordingDeletionReasonEnum::consent_withdrawn],
]);

test('a withdrawal that lands while the provider is starting is enough to stop and delete it, even without a stop', function () {
    $recording = srlcRecording();
    $fake = Mockery::mock(FakeRecordingProvider::class)->makePartial();
    $fake->shouldReceive('start')->once()->andReturnUsing(function ($videoSession, SessionRecording $starting) {
        SessionRecordingConsent::record($starting->session, srlcClientOf($starting), SessionRecordingConsentDecisionEnum::withdraw, $starting);

        return 'fake-rec-withdrawn';
    });
    app()->instance(FakeRecordingProvider::class, $fake);

    $recording = srlcStart($recording);

    expect($recording->status)->toBe(SessionRecordingStatusEnum::deleted)
        ->and($recording->deletion_reason)->toBe(SessionRecordingDeletionReasonEnum::consent_withdrawn)
        ->and($fake->deleted)->toBe([$recording->id]);
});

test('a start moved on by the reconciler meanwhile only records the provider id', function () {
    $recording = srlcRecording();
    $fake = Mockery::mock(FakeRecordingProvider::class)->makePartial();
    $fake->shouldReceive('start')->once()->andReturnUsing(function ($videoSession, SessionRecording $starting) {
        $starting->transition([SessionRecordingStatusEnum::starting], SessionRecordingStatusEnum::recording);

        return 'fake-rec-raced';
    });
    app()->instance(FakeRecordingProvider::class, $fake);

    $recording = srlcStart($recording);

    expect($recording->status)->toBe(SessionRecordingStatusEnum::recording)
        ->and($recording->provider_recording_id)->toBe('fake-rec-raced')
        ->and($fake->deleted)->toBe([]);
});

// --- Stop -------------------------------------------------------------------------------------------------------------

test('a running recording stops: recording, stopping, provider stop, processing', function () {
    $recording = srlcStart(srlcRecording());

    StopSessionRecordingJob::dispatchSync($recording->id);

    $recording->refresh();
    expect($recording->status)->toBe(SessionRecordingStatusEnum::processing)
        ->and($recording->stop_requested_at)->not->toBeNull()
        ->and(srlcFake()->stopped)->toBe([$recording->id]);
});

test('a stop before anyone agreed means not recorded, with no provider call', function (SessionRecordingStatusEnum $status) {
    $recording = srlcRecording($status);

    StopSessionRecordingAction::new()->execute($recording);

    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::not_recorded)
        ->and(srlcFake()->stopped)->toBe([]);
})->with([SessionRecordingStatusEnum::requested, SessionRecordingStatusEnum::consenting]);

test('a stop while starting only marks it, for the start to act on', function () {
    $recording = srlcRecording(SessionRecordingStatusEnum::starting);

    StopSessionRecordingAction::new()->execute($recording);

    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::starting)
        ->and($recording->fresh()->stop_requested_at)->not->toBeNull()
        ->and(srlcFake()->stopped)->toBe([]);
});

test('a stop leaves a finished recording alone', function (SessionRecordingStatusEnum $status) {
    $recording = srlcRecording($status);

    StopSessionRecordingAction::new()->execute($recording);

    expect($recording->fresh()->status)->toBe($status)
        ->and($recording->fresh()->stop_requested_at)->toBeNull()
        ->and(srlcFake()->stopped)->toBe([]);
})->with([SessionRecordingStatusEnum::processing, SessionRecordingStatusEnum::available, SessionRecordingStatusEnum::deleted, SessionRecordingStatusEnum::failed]);

test('a provider failure on stop leaves it stopping and throws, so the job retries; the retry finishes it', function () {
    $recording = srlcStart(srlcRecording());
    srlcFake()->failNext('stop');

    expect(fn () => StopSessionRecordingAction::new()->execute($recording))->toThrow(RuntimeException::class)
        ->and($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::stopping);

    StopSessionRecordingAction::new()->execute($recording);

    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::processing);
});

test('the stop works with recording switched off and the session over', function () {
    $recording = srlcStart(srlcRecording());
    config(['video.recording.enabled' => false]);
    $recording->session->update(['status' => 'HELD']);

    StopSessionRecordingAction::new()->execute($recording);

    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::processing);
});

// --- Delete -----------------------------------------------------------------------------------------------------------

test('delete removes our file, deletes the provider copy and leaves the tombstone', function () {
    Storage::fake('session_recordings');
    $recording = srlcStart(srlcRecording());
    Storage::disk('session_recordings')->put('recordings/one.m4a', 'audio');
    $recording->update(['status' => SessionRecordingStatusEnum::available, 'disk' => 'session_recordings', 'path' => 'recordings/one.m4a']);

    $recording = DeleteSessionRecordingAction::new()->execute($recording, SessionRecordingDeletionReasonEnum::participant_request);

    Storage::disk('session_recordings')->assertMissing('recordings/one.m4a');
    expect($recording->status)->toBe(SessionRecordingStatusEnum::deleted)
        ->and($recording->deleted_at)->not->toBeNull()
        ->and($recording->deletion_reason)->toBe(SessionRecordingDeletionReasonEnum::participant_request)
        ->and($recording->path)->toBeNull()
        ->and($recording->provider_deleted_at)->not->toBeNull()
        ->and(srlcFake()->deleted)->toBe([$recording->id]);
});

test('delete is idempotent: the first reason stays and the provider is asked once', function () {
    $recording = srlcStart(srlcRecording());

    DeleteSessionRecordingAction::new()->execute($recording, SessionRecordingDeletionReasonEnum::consent_withdrawn);
    $deletedAt = $recording->fresh()->deleted_at;
    $this->travel(1)->minute();
    DeleteSessionRecordingAction::new()->execute($recording, SessionRecordingDeletionReasonEnum::retention_expired);

    $recording->refresh();
    expect($recording->deletion_reason)->toBe(SessionRecordingDeletionReasonEnum::consent_withdrawn)
        ->and($recording->deleted_at->equalTo($deletedAt))->toBeTrue()
        ->and(srlcFake()->deleted)->toBe([$recording->id]);
});

test('deleting a running recording stops it at the provider first', function () {
    $recording = srlcStart(srlcRecording());

    DeleteSessionRecordingAction::new()->execute($recording, SessionRecordingDeletionReasonEnum::consent_withdrawn);

    expect(srlcFake()->stopped)->toBe([$recording->id])
        ->and($recording->fresh()->stop_requested_at)->not->toBeNull();
});

test('delete works with recording switched off, and on a provider recording no longer supports', function () {
    $recording = srlcStart(srlcRecording());
    config(['video.recording.enabled' => false, 'video.provider' => 'chime']);

    DeleteSessionRecordingAction::new()->execute($recording, SessionRecordingDeletionReasonEnum::account_erased);

    // Acted on through the provider it was made on, not the configured one.
    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::deleted)
        ->and($recording->fresh()->provider_deleted_at)->not->toBeNull()
        ->and(srlcFake()->deleted)->toBe([$recording->id]);
});

test('a provider that cannot delete yet still leaves the row deleted, for the reconciler to finish', function () {
    $recording = srlcStart(srlcRecording());
    srlcFake()->failNext('deleteProviderCopy', new RecordingProviderException('still finishing'));

    DeleteSessionRecordingAction::new()->execute($recording, SessionRecordingDeletionReasonEnum::participant_request);

    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::deleted)
        ->and($recording->fresh()->provider_deleted_at)->toBeNull();

    // Run again, it finishes the provider side.
    DeleteSessionRecordingAction::new()->execute($recording, SessionRecordingDeletionReasonEnum::participant_request);

    expect($recording->fresh()->provider_deleted_at)->not->toBeNull();
});

test('deleting a recording that never reached the provider asks the provider nothing', function () {
    $recording = srlcRecording(SessionRecordingStatusEnum::not_recorded);

    DeleteSessionRecordingAction::new()->execute($recording, SessionRecordingDeletionReasonEnum::account_erased);

    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::deleted)
        ->and($recording->fresh()->provider_deleted_at)->toBeNull()
        ->and(srlcFake()->deleted)->toBe([]);
});

test('a disk that reports a failed delete leaves the recording as it was', function () {
    $recording = srlcStart(srlcRecording());
    $recording->update(['status' => SessionRecordingStatusEnum::available, 'disk' => 'srlc-quiet', 'path' => 'x.m4a']);
    $disk = Mockery::mock();
    $disk->shouldReceive('delete')->with('x.m4a')->andReturnFalse();
    Storage::shouldReceive('disk')->with('srlc-quiet')->andReturn($disk);
    // SCRUM-493: the delete path also looks for copy-in files under the recording's prefix on our disk.
    Storage::shouldReceive('disk')->with('session_recordings')->andReturn(Mockery::mock(['files' => []]));

    expect(fn () => DeleteSessionRecordingAction::new()->execute($recording, SessionRecordingDeletionReasonEnum::participant_request))
        ->toThrow(RuntimeException::class, 'could not be deleted')
        ->and($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::available);
});

test('our file and the tombstone don\'t depend on the provider being resolvable', function () {
    Storage::fake('session_recordings');
    $recording = srlcStart(srlcRecording());
    Storage::disk('session_recordings')->put('recordings/two.m4a', 'audio');
    $recording->update(['status' => SessionRecordingStatusEnum::available, 'disk' => 'session_recordings', 'path' => 'recordings/two.m4a']);
    // The fake can't be resolved outside local/testing.
    app()->detectEnvironment(fn () => 'production');
    Log::spy();

    $recording = DeleteSessionRecordingAction::new()->execute($recording, SessionRecordingDeletionReasonEnum::account_erased);

    Storage::disk('session_recordings')->assertMissing('recordings/two.m4a');
    expect($recording->status)->toBe(SessionRecordingStatusEnum::deleted)
        ->and($recording->provider_deleted_at)->toBeNull();
    Log::shouldHaveReceived('warning')->withArgs(fn ($message) => str_contains($message, 'could not be deleted yet'));
});

test('a stop that fails while deleting is logged, and the delete goes on', function () {
    $recording = srlcStart(srlcRecording());
    srlcFake()->failNext('stop');
    Log::spy();

    DeleteSessionRecordingAction::new()->execute($recording, SessionRecordingDeletionReasonEnum::consent_withdrawn);

    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::deleted);
    Log::shouldHaveReceived('warning')->withArgs(fn ($message) => str_contains($message, 'could not be stopped at the provider'));
});

test('a failed delete of our file leaves the recording as it was', function () {
    $recording = srlcStart(srlcRecording());
    $recording->update(['status' => SessionRecordingStatusEnum::available, 'disk' => 'srlc-broken', 'path' => 'x.m4a']);
    Storage::shouldReceive('disk')->with('srlc-broken')->andThrow(new RuntimeException('disk unavailable'));
    Storage::shouldReceive('disk')->with('session_recordings')->andReturn(Mockery::mock(['files' => []]));

    expect(fn () => DeleteSessionRecordingAction::new()->execute($recording, SessionRecordingDeletionReasonEnum::participant_request))
        ->toThrow(RuntimeException::class, 'disk unavailable')
        ->and($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::available);
});

// --- Conditional transitions ------------------------------------------------------------------------------------------

test('a transition only moves a recording from the statuses given', function () {
    $recording = srlcRecording(SessionRecordingStatusEnum::recording);

    expect($recording->transition([SessionRecordingStatusEnum::consenting], SessionRecordingStatusEnum::starting))->toBeFalse()
        ->and($recording->status)->toBe(SessionRecordingStatusEnum::recording)
        ->and($recording->transition([SessionRecordingStatusEnum::recording], SessionRecordingStatusEnum::stopping))->toBeTrue()
        ->and($recording->status)->toBe(SessionRecordingStatusEnum::stopping)
        ->and($recording->transition([SessionRecordingStatusEnum::recording], SessionRecordingStatusEnum::stopping))->toBeFalse();
});
