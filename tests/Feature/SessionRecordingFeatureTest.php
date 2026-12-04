<?php

use App\Actions\Recording\EnsureRecordingIsAllowedForSessionAction;
use App\Exceptions\RecordingNotAllowedException;
use App\Exceptions\VideoException;
use App\Models\Counsellor;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\User;
use App\Support\SessionRecordingFeature;
use Illuminate\Support\Facades\Log;

// SCRUM-489 (TT-3.4b): recording is on only when the flag is on AND everything it needs is in place.

beforeEach(function () {
    SessionRecordingFeature::forgetWarning();
});

// Everything a production deployment on Daily needs.
function srfProductionReady(): void
{
    app()['env'] = 'production';
    config([
        'video.provider' => 'daily',
        'video.recording.enabled' => true,
        'video.recording.webhook_secret' => 'c2VjcmV0',
        'filesystems.disks.session_recordings.driver' => 's3',
    ]);
}

test('locally, the flag and a supported provider are enough', function (string $env, string $provider) {
    app()['env'] = $env;
    config(['video.provider' => $provider, 'video.recording.enabled' => true, 'video.recording.webhook_secret' => '']);

    expect(SessionRecordingFeature::isOn())->toBeTrue()
        ->and(SessionRecordingFeature::missingPrerequisites())->toBe([]);
})->with([['local', 'fake'], ['testing', 'fake'], ['local', 'daily']]);

test('the flag off means off, everywhere, and nothing is logged', function () {
    srfProductionReady();
    config(['video.recording.enabled' => false]);
    Log::spy();

    expect(SessionRecordingFeature::isOn())->toBeFalse()
        ->and(SessionRecordingFeature::missingPrerequisites())->toBe([SessionRecordingFeature::ENABLED]);
    Log::shouldNotHaveReceived('warning');
});

test('in production with everything in place, recording is on', function () {
    srfProductionReady();

    expect(SessionRecordingFeature::isOn())->toBeTrue();
});

test('in production, each missing prerequisite alone turns it off', function (Closure $break, array $missing) {
    srfProductionReady();
    $break();

    expect(SessionRecordingFeature::isOn())->toBeFalse()
        ->and(SessionRecordingFeature::missingPrerequisites())->toBe($missing);
})->with([
    'chime' => [fn () => config(['video.provider' => 'chime']), [SessionRecordingFeature::SUPPORTED_PROVIDER]],
    'an unknown provider' => [fn () => config(['video.provider' => 'zoom']), [SessionRecordingFeature::SUPPORTED_PROVIDER]],
    'the fake provider' => [fn () => config(['video.provider' => 'fake']), [SessionRecordingFeature::FAKE_PROVIDER_OUTSIDE_LOCAL]],
    'local storage' => [fn () => config(['filesystems.disks.session_recordings.driver' => 'local']), [SessionRecordingFeature::PRIVATE_OBJECT_STORAGE]],
    'no disk at all' => [fn () => config(['filesystems.disks.session_recordings' => null]), [SessionRecordingFeature::PRIVATE_OBJECT_STORAGE]],
    'no webhook secret' => [fn () => config(['video.recording.webhook_secret' => '']), [SessionRecordingFeature::WEBHOOK_SECRET]],
    'a blank webhook secret' => [fn () => config(['video.recording.webhook_secret' => '   ']), [SessionRecordingFeature::WEBHOOK_SECRET]],
]);

test('staging is held to production\'s prerequisites, not local\'s', function () {
    app()['env'] = 'staging';
    config(['video.provider' => 'daily', 'video.recording.enabled' => true, 'video.recording.webhook_secret' => '']);

    expect(SessionRecordingFeature::isOn())->toBeFalse()
        ->and(SessionRecordingFeature::missingPrerequisites())
        ->toBe([SessionRecordingFeature::PRIVATE_OBJECT_STORAGE, SessionRecordingFeature::WEBHOOK_SECRET]);
});

test('switched on but not ready: one warning per process, naming what is missing and never a secret', function () {
    srfProductionReady();
    config(['filesystems.disks.session_recordings.driver' => 'local', 'video.recording.webhook_secret' => 'c2VjcmV0']);
    Log::spy();

    SessionRecordingFeature::isOn();
    SessionRecordingFeature::isOn();

    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message) => str_contains($message, 'private_object_storage')
        && ! str_contains($message, 'c2VjcmV0'));
});

test('the recording gate uses it: production without object storage refuses even with the flag on', function () {
    $client = User::factory()->adult()->create();
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
    $therapy = Therapy::factory()->create([
        'addedby_type' => User::class, 'addedby_id' => $client->id, 'counsellor_id' => $counsellor->id, 'anonymous' => false,
    ]);
    $session = Session::factory()->create([
        'for_id' => $therapy->id, 'for_type' => Therapy::class, 'type' => 'ONLINE', 'status' => 'IN_SESSION', 'start_time' => now(),
    ]);
    srfProductionReady();

    expect(fn () => EnsureRecordingIsAllowedForSessionAction::new()->execute($session, $client))->not->toThrow(VideoException::class);

    config(['filesystems.disks.session_recordings.driver' => 'local']);

    expect(fn () => EnsureRecordingIsAllowedForSessionAction::new()->execute($session, $client))
        ->toThrow(RecordingNotAllowedException::class, RecordingNotAllowedException::UNAVAILABLE);
});
