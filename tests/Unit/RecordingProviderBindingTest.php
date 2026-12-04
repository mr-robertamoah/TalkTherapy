<?php

use App\Contracts\RecordingProviderInterface;
use App\DTOs\Recording\ProviderRecording;
use App\DTOs\Recording\RecordingStatusDTO;
use App\Enums\RecordingProviderStateEnum;
use App\Enums\SessionRecordingStatusEnum;
use App\Models\SessionRecording;
use App\Models\User;
use App\Models\VideoSession;
use App\Services\Daily\DailyRecordingProvider;
use App\Services\Fake\FakeRecordingProvider;
use App\Services\Recording\RecordingProviderException;
use App\Services\Recording\RecordingProviders;
use App\Services\Recording\UnsupportedRecordingProvider;

// SCRUM-490 (TT-3.4c): which recording provider is bound, the unsupported one, and the fake's own behaviour.

function rpbResolveIn(string $environment, string $provider): RecordingProviderInterface
{
    app()->detectEnvironment(fn () => $environment);
    config(['video.provider' => $provider]);

    return app(RecordingProviderInterface::class);
}

function rpbRecording(string $provider = 'fake', array $attributes = []): SessionRecording
{
    $videoSession = VideoSession::factory()->create(['provider' => $provider, 'provider_room_id' => 'rpb-room']);

    return SessionRecording::create(array_merge([
        'video_session_id' => $videoSession->id, 'session_id' => $videoSession->session_id,
        'requested_by_user_id' => User::factory()->create()->id,
        'status' => SessionRecordingStatusEnum::starting, 'provider' => $provider, 'provider_instance_id' => 'rpb-instance',
    ], $attributes));
}

test('recording is bound from video.provider', function (string $provider, string $class) {
    expect(rpbResolveIn('testing', $provider))->toBeInstanceOf($class);
})->with([
    'daily' => ['daily', DailyRecordingProvider::class],
    'fake' => ['fake', FakeRecordingProvider::class],
    'chime' => ['chime', UnsupportedRecordingProvider::class],
]);

test('the fake recording provider is refused outside local and testing', function (string $environment) {
    expect(fn () => rpbResolveIn($environment, 'fake'))
        ->toThrow(LogicException::class, 'The fake recording provider is for local development and tests only');
})->with(['production', 'staging']);

test('the fake recording provider resolves in local, as one instance per app', function () {
    expect(rpbResolveIn('local', 'fake'))->toBe(app(RecordingProviderInterface::class));
});

test('the providers recording supports: daily and, in local and testing only, the fake', function () {
    $providers = app(RecordingProviders::class);

    expect($providers->supports('daily'))->toBeTrue()
        ->and($providers->supports('fake'))->toBeTrue()
        ->and($providers->supports('chime'))->toBeFalse();

    app()->detectEnvironment(fn () => 'production');

    expect($providers->supports('fake'))->toBeFalse();
});

test('the unsupported provider refuses every call', function (Closure $call) {
    $provider = new UnsupportedRecordingProvider('chime');

    expect(fn () => $call($provider, rpbRecording('chime')))
        ->toThrow(RecordingProviderException::class, 'Session recording is not supported on the chime video provider.');
})->with([
    'start' => [fn ($provider, $recording) => $provider->start($recording->videoSession, $recording)],
    'stop' => [fn ($provider, $recording) => $provider->stop($recording)],
    'status' => [fn ($provider, $recording) => $provider->status($recording)],
    'artifact' => [fn ($provider, $recording) => $provider->artifact($recording)],
    'deleteProviderCopy' => [fn ($provider, $recording) => $provider->deleteProviderCopy($recording)],
    'listProviderRecordings' => [fn ($provider) => $provider->listProviderRecordings(now())],
    'discardProviderRecording' => [fn ($provider) => $provider->discardProviderRecording(new ProviderRecording('x', 'r', null, RecordingProviderStateEnum::ready))],
    'findProviderRecording' => [fn ($provider) => $provider->findProviderRecording('x')],
    'secureRoom' => [fn ($provider, $recording) => $provider->secureRoom($recording->videoSession)],
]);

test('a recording is acted on through the provider it was made on', function () {
    config(['video.provider' => 'chime']);

    expect(app(RecordingProviders::class)->forRecording(rpbRecording('fake')))->toBeInstanceOf(FakeRecordingProvider::class)
        ->and(app(RecordingProviders::class)->forRecording(rpbRecording('daily', ['provider_instance_id' => 'rpb-2'])))->toBeInstanceOf(DailyRecordingProvider::class);
});

// --- The fake ---------------------------------------------------------------------------------------------------------

test('the fake starts with a fake id and lists what it started', function () {
    $fake = new FakeRecordingProvider;
    $recording = rpbRecording();

    $id = $fake->start($recording->videoSession, $recording);
    $listed = $fake->listProviderRecordings(now()->subMinute())->items;

    expect($id)->toStartWith('fake-rec-')
        ->and($fake->started)->toBe(['rpb-instance'])
        ->and($listed)->toHaveCount(1)
        ->and($listed[0]->id)->toBe($id)
        ->and($listed[0]->instanceId)->toBe('rpb-instance')
        ->and($listed[0]->roomName)->toBe('rpb-room');
});

test('the fake\'s status follows the row unless scripted', function () {
    $fake = new FakeRecordingProvider;
    $recording = rpbRecording(attributes: ['provider_recording_id' => 'fake-rec-1', 'status' => SessionRecordingStatusEnum::recording]);

    expect($fake->status($recording)->state)->toBe(RecordingProviderStateEnum::in_progress);

    $recording->update(['stop_requested_at' => now()]);
    expect($fake->status($recording)->state)->toBe(RecordingProviderStateEnum::ready);

    $fake->scriptStatus('fake-rec-1', RecordingStatusDTO::failed());
    expect($fake->status($recording)->state)->toBe(RecordingProviderStateEnum::failed);

    // As Daily: nothing to ask about until the provider's id is known.
    expect($fake->status(rpbRecording(attributes: ['provider_instance_id' => 'rpb-3']))->state)->toBe(RecordingProviderStateEnum::unknown);
});

test('the fake\'s artifact is a tiny valid silent audio file', function () {
    $artifact = (new FakeRecordingProvider)->artifact(rpbRecording());

    expect($artifact->localFile)->toBe(resource_path('recording/fake-silent.m4a'))
        ->and($artifact->downloadUrl)->toBeNull()
        ->and(filesize($artifact->localFile))->toBeLessThan(4096)
        // An MPEG-4 container: "ftyp" at byte 4, an M4A brand.
        ->and(substr(file_get_contents($artifact->localFile), 4, 4))->toBe('ftyp');
});

test('the fake records every delete, and refuses one whose id it never handed back', function () {
    $fake = new FakeRecordingProvider;
    $recording = rpbRecording(attributes: ['provider_recording_id' => 'fake-rec-2']);

    $fake->deleteProviderCopy($recording);

    expect($fake->deleted)->toBe([$recording->id])
        ->and(fn () => $fake->deleteProviderCopy(rpbRecording(attributes: ['provider_instance_id' => 'rpb-4'])))->toThrow(RecordingProviderException::class);
});

test('the fake refuses to act on another provider\'s recording', function () {
    expect(fn () => (new FakeRecordingProvider)->deleteProviderCopy(rpbRecording('daily')))
        ->toThrow(LogicException::class, "The fake recording provider can't act on a daily recording");
});
