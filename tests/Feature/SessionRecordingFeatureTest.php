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
function srtProductionReady(): void
{
    app()['env'] = 'production';
    config([
        'video.provider' => 'daily',
        'video.recording.enabled' => true,
        'video.recording.webhook_secret' => 'c2VjcmV0',
        'filesystems.disks.session_recordings' => ['driver' => 's3', 'bucket' => 'recordings', 'throw' => true],
    ]);
}

test('locally, the flag and a supported provider are enough', function (string $env, string $provider) {
    app()['env'] = $env;
    config(['video.provider' => $provider, 'video.recording.enabled' => true, 'video.recording.webhook_secret' => '']);

    expect(SessionRecordingFeature::isOn())->toBeTrue()
        ->and(SessionRecordingFeature::missingPrerequisites())->toBe([]);
})->with([['local', 'fake'], ['testing', 'fake'], ['local', 'daily']]);

test('the flag off means off, everywhere, and nothing is logged', function () {
    srtProductionReady();
    config(['video.recording.enabled' => false]);
    Log::spy();

    expect(SessionRecordingFeature::isOn())->toBeFalse()
        ->and(SessionRecordingFeature::missingPrerequisites())->toBe([SessionRecordingFeature::ENABLED]);
    Log::shouldNotHaveReceived('warning');
});

test('in production with everything in place, recording is on', function () {
    srtProductionReady();

    expect(SessionRecordingFeature::isOn())->toBeTrue();
});

test('in production, each missing prerequisite alone turns it off', function (Closure $break, array $missing) {
    srtProductionReady();
    $break();

    expect(SessionRecordingFeature::isOn())->toBeFalse()
        ->and(SessionRecordingFeature::missingPrerequisites())->toBe($missing);
})->with([
    'chime' => [fn () => config(['video.provider' => 'chime']), [SessionRecordingFeature::SUPPORTED_PROVIDER]],
    'an unknown provider' => [fn () => config(['video.provider' => 'zoom']), [SessionRecordingFeature::SUPPORTED_PROVIDER]],
    'the fake provider' => [fn () => config(['video.provider' => 'fake']), [SessionRecordingFeature::FAKE_PROVIDER_OUTSIDE_LOCAL]],
    'local storage' => [fn () => config(['filesystems.disks.session_recordings.driver' => 'local']), [SessionRecordingFeature::PRIVATE_OBJECT_STORAGE]],
    'sftp storage' => [fn () => config(['filesystems.disks.session_recordings.driver' => 'sftp']), [SessionRecordingFeature::PRIVATE_OBJECT_STORAGE]],
    'a scoped disk' => [fn () => config(['filesystems.disks.session_recordings' => ['driver' => 'scoped', 'disk' => 's3', 'prefix' => 'recordings']]), [SessionRecordingFeature::PRIVATE_OBJECT_STORAGE]],
    'public s3' => [fn () => config(['filesystems.disks.session_recordings.visibility' => 'public']), [SessionRecordingFeature::PRIVATE_OBJECT_STORAGE]],
    's3 with a public url' => [fn () => config(['filesystems.disks.session_recordings.url' => 'https://cdn.example.com']), [SessionRecordingFeature::PRIVATE_OBJECT_STORAGE]],
    // SCRUM-490 review: a disk that returns false on a failed delete instead of throwing.
    's3 without throw' => [fn () => config(['filesystems.disks.session_recordings.throw' => false]), [SessionRecordingFeature::PRIVATE_OBJECT_STORAGE]],
    's3 with throw left unset' => [fn () => config(['filesystems.disks.session_recordings' => ['driver' => 's3', 'bucket' => 'recordings']]), [SessionRecordingFeature::PRIVATE_OBJECT_STORAGE]],
    'no disk at all' => [fn () => config(['filesystems.disks.session_recordings' => null]), [SessionRecordingFeature::PRIVATE_OBJECT_STORAGE]],
    'no webhook secret' => [fn () => config(['video.recording.webhook_secret' => '']), [SessionRecordingFeature::PROVIDER_SECRET]],
    'a blank webhook secret' => [fn () => config(['video.recording.webhook_secret' => '   ']), [SessionRecordingFeature::PROVIDER_SECRET]],
    'a supported provider with no known secret' => [fn () => config(['video.provider' => 'zoom', 'video.recording.supported_providers' => ['daily', 'fake', 'zoom']]), [SessionRecordingFeature::PROVIDER_SECRET]],
]);

test('private s3 is accepted with an explicit private visibility too', function () {
    srtProductionReady();
    config(['filesystems.disks.session_recordings.visibility' => 'private']);

    expect(SessionRecordingFeature::isOn())->toBeTrue();
});

test('staging is held to production\'s prerequisites, not local\'s', function () {
    app()['env'] = 'staging';
    config(['video.provider' => 'daily', 'video.recording.enabled' => true, 'video.recording.webhook_secret' => '']);

    expect(SessionRecordingFeature::isOn())->toBeFalse()
        ->and(SessionRecordingFeature::missingPrerequisites())
        ->toBe([SessionRecordingFeature::PRIVATE_OBJECT_STORAGE, SessionRecordingFeature::PROVIDER_SECRET]);
});

test('switched on but not ready: one warning per process, naming what is missing and never a secret', function () {
    srtProductionReady();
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
    srtProductionReady();

    expect(fn () => EnsureRecordingIsAllowedForSessionAction::new()->execute($session, $client))->not->toThrow(VideoException::class);

    config(['filesystems.disks.session_recordings.driver' => 'local']);

    expect(fn () => EnsureRecordingIsAllowedForSessionAction::new()->execute($session, $client))
        ->toThrow(RecordingNotAllowedException::class, RecordingNotAllowedException::UNAVAILABLE);
});

// Security review: nothing reads the raw flag except the toggle itself, so no later slice can skip its prerequisites.
test('only SessionRecordingFeature reads the recording flag, and only config/video.php reads its env var', function () {
    $offenders = [];

    foreach (['app', 'routes', 'bootstrap', 'resources/js'] as $dir) {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path($dir), FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            $path = str_replace(base_path().'/', '', $file->getPathname());

            if (! $file->isFile() || $path === 'app/Support/SessionRecordingFeature.php' || str_starts_with($path, 'bootstrap/cache/')) {
                continue;
            }

            $contents = file_get_contents($file->getPathname());

            if (str_contains($contents, 'video.recording.enabled') || str_contains($contents, 'RECORDING_ENABLED')) {
                $offenders[] = $path;
            }
        }
    }

    $envReaders = array_values(array_filter(glob(config_path('*.php')), fn ($file) => str_contains(file_get_contents($file), "env('RECORDING_ENABLED'")));

    expect($offenders)->toBe([])
        ->and($envReaders)->toBe([config_path('video.php')]);
});
