<?php

use App\DTOs\Recording\ProviderRecording;
use App\Enums\RecordingProviderStateEnum;
use App\Enums\SessionRecordingStatusEnum;
use App\Models\Session;
use App\Models\SessionRecording;
use App\Models\User;
use App\Models\VideoSession;
use App\Services\Daily\DailyRecordingProvider;
use App\Services\Daily\DailyVideoProvider;
use App\Services\Recording\RecordingProviderException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

// SCRUM-490 (TT-3.4c): the requests DailyRecordingProvider sends, faked at the HTTP layer so the real bodies
// DailyClient builds are what's checked, to the SCRUM-488 spike's shapes.

beforeEach(function () {
    config(['services.daily.base_url' => 'https://api.daily.test/v1', 'services.daily.api_key' => 'drp-key']);
});

function drpRecording(array $attributes = []): SessionRecording
{
    $videoSession = VideoSession::factory()->create(['provider' => 'daily', 'provider_room_id' => 'session-7-3']);

    return SessionRecording::create(array_merge([
        'video_session_id' => $videoSession->id, 'session_id' => $videoSession->session_id,
        'requested_by_user_id' => User::factory()->create()->id, 'status' => SessionRecordingStatusEnum::starting,
        'provider' => 'daily', 'provider_instance_id' => '7d1c5a32-0e1b-4b7e-9d43-3d1f3c1a9b10',
    ], $attributes));
}

function drpProvider(): DailyRecordingProvider
{
    return app(DailyRecordingProvider::class);
}

/** @return list<array{string, string, array}> method, path, body */
function drpSent(): array
{
    return Http::recorded()->map(fn ($pair) => [
        $pair[0]->method(), parse_url($pair[0]->url(), PHP_URL_PATH).(parse_url($pair[0]->url(), PHP_URL_QUERY) ? '?'.parse_url($pair[0]->url(), PHP_URL_QUERY) : ''), $pair[0]->data(),
    ])->values()->all();
}

test('start sends an audio-only start with our instance id and maxDuration, and never touches the room by default', function () {
    Http::fake(['*' => Http::response(['status' => 'sent'])]);
    config(['video.recording.max_duration_seconds' => 3600]);
    $recording = drpRecording();

    $returned = drpProvider()->start($recording->videoSession, $recording);

    expect($returned)->toBe($recording->provider_instance_id)
        ->and(drpSent())->toBe([
            ['POST', '/v1/rooms/session-7-3/recordings/start', ['type' => 'cloud-audio-only', 'instanceId' => $recording->provider_instance_id, 'maxDuration' => 3600]],
        ]);
    Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer drp-key'));
});

test('when the room must allow it, start sets enable_recording just before and clears it straight after', function () {
    Http::fake(['*' => Http::response(['status' => 'sent'])]);
    config(['video.recording.daily_room_enable_for_start' => true]);
    $recording = drpRecording();

    drpProvider()->start($recording->videoSession, $recording);

    expect(drpSent())->toBe([
        ['POST', '/v1/rooms/session-7-3', ['properties' => ['enable_recording' => 'cloud-audio-only']]],
        ['POST', '/v1/rooms/session-7-3/recordings/start', ['type' => 'cloud-audio-only', 'instanceId' => $recording->provider_instance_id, 'maxDuration' => 5400]],
        ['POST', '/v1/rooms/session-7-3', ['properties' => ['enable_recording' => null]]],
        // Read back to confirm the clear.
        ['GET', '/v1/rooms/session-7-3', []],
    ]);
});

test('a clear that doesn\'t take is logged as critical, without failing a start that worked', function () {
    Http::fake([
        'api.daily.test/v1/rooms/session-7-3/recordings/start' => Http::response(['status' => 'sent']),
        // Daily still reports the room allowing recording after the clear.
        'api.daily.test/v1/rooms/session-7-3' => Http::response(['name' => 'session-7-3', 'config' => ['enable_recording' => 'cloud-audio-only']]),
    ]);
    config(['video.recording.daily_room_enable_for_start' => true]);
    Log::spy();
    $recording = drpRecording();

    expect(drpProvider()->start($recording->videoSession, $recording))->toBe($recording->provider_instance_id);
    Log::shouldHaveReceived('critical')->once()->withArgs(fn ($message) => str_contains($message, 'may still let participants start a recording'));
});

test('securing a room reads it, and clears and re-reads only when it allows recording', function () {
    $recording = drpRecording();
    Http::fake(['*' => Http::sequence()
        ->push(['name' => 'session-7-3', 'config' => []])
        ->push(['config' => ['enable_recording' => 'cloud-audio-only']])
        ->push(['name' => 'session-7-3'])
        ->push(['config' => ['enable_recording' => null]])]);

    drpProvider()->secureRoom($recording->videoSession);
    drpProvider()->secureRoom($recording->videoSession);

    expect(drpSent())->toBe([
        ['GET', '/v1/rooms/session-7-3', []],
        ['GET', '/v1/rooms/session-7-3', []],
        ['POST', '/v1/rooms/session-7-3', ['properties' => ['enable_recording' => null]]],
        ['GET', '/v1/rooms/session-7-3', []],
    ]);
});

test('securing a room throws when the setting won\'t clear', function () {
    Http::fake(['*' => Http::response(['config' => ['enable_recording' => 'cloud-audio-only']])]);

    expect(fn () => drpProvider()->secureRoom(drpRecording()->videoSession))->toThrow(RecordingProviderException::class);
});

test('a room reporting enable_recording as false or empty counts as cleared', function ($value) {
    Http::fake(['*' => Http::response(['name' => 'session-7-3', 'config' => ['enable_recording' => $value]])]);

    drpProvider()->secureRoom(drpRecording()->videoSession);

    Http::assertSentCount(1);
})->with([[false], [''], [null]]);

test('securing a room that is gone needs nothing', function () {
    Http::fake(['*' => Http::response(['error' => 'not-found'], 404)]);

    drpProvider()->secureRoom(drpRecording()->videoSession);

    Http::assertSentCount(1);
});

test('the room is cleared even when the start fails', function () {
    Http::fake([
        '*/recordings/start' => Http::response(['error' => 'nope'], 500),
        '*' => Http::response(['name' => 'session-7-3']),
    ]);
    config(['video.recording.daily_room_enable_for_start' => true]);
    $recording = drpRecording();

    expect(fn () => drpProvider()->start($recording->videoSession, $recording))->toThrow(RequestException::class);
    expect(drpSent()[2])->toBe(['POST', '/v1/rooms/session-7-3', ['properties' => ['enable_recording' => null]]]);
});

test('a failure clearing the room is reported but doesn\'t fail a start that worked', function () {
    $calls = 0;
    Http::fake(['*' => function (Request $request) use (&$calls) {
        $calls++;

        return $calls === 3 ? Http::response([], 500) : Http::response(['status' => 'sent']);
    }]);
    config(['video.recording.daily_room_enable_for_start' => true]);
    $recording = drpRecording();

    expect(drpProvider()->start($recording->videoSession, $recording))->toBe($recording->provider_instance_id);
});

test('the default maxDuration is 90 minutes, and a bad value falls back to it', function (?string $value, int $expected) {
    if ($value !== null) {
        putenv("RECORDING_MAX_DURATION_SECONDS={$value}");
    }

    try {
        expect((require base_path('config/video.php'))['recording']['max_duration_seconds'])->toBe($expected);
    } finally {
        putenv('RECORDING_MAX_DURATION_SECONDS');
    }
})->with([
    'unset' => [null, 5400],
    'an hour' => ['3600', 3600],
    'three hours' => ['10800', 10800],
    'zero' => ['0', 5400],
    'too short' => ['60', 5400],
    'too long' => ['99999', 5400],
    'not a number' => ['lots', 5400],
]);

test('stop sends the room\'s stop with our instance id', function () {
    Http::fake(['*' => Http::response(['status' => 'sent'])]);
    $recording = drpRecording(['status' => SessionRecordingStatusEnum::stopping]);

    drpProvider()->stop($recording);

    expect(drpSent())->toBe([['POST', '/v1/rooms/session-7-3/recordings/stop', ['instanceId' => $recording->provider_instance_id]]]);
});

test('stopping in a room that is already gone counts as stopped', function () {
    Http::fake(['*' => Http::response(['error' => 'not-found'], 404)]);

    drpProvider()->stop(drpRecording());
})->throwsNoExceptions();

test('status maps Daily\'s recording states', function (string $daily, RecordingProviderStateEnum $state, ?int $duration) {
    Http::fake(['*/recordings/rec-1' => Http::response(array_filter(['id' => 'rec-1', 'status' => $daily, 'duration' => $duration]))]);

    $status = drpProvider()->status(drpRecording(['provider_recording_id' => 'rec-1']));

    expect($status->state)->toBe($state)
        ->and($status->durationSeconds)->toBe($duration);
})->with([
    ['in-progress', RecordingProviderStateEnum::in_progress, null],
    ['finished', RecordingProviderStateEnum::ready, 1800],
    ['canceled', RecordingProviderStateEnum::failed, null],
]);

test('status is failed when Daily has no such recording, and unknown while we haven\'t learned its id', function () {
    Http::fake(['*' => Http::response(['error' => 'not-found'], 404)]);

    expect(drpProvider()->status(drpRecording(['provider_recording_id' => 'rec-gone']))->state)->toBe(RecordingProviderStateEnum::failed)
        ->and(drpProvider()->status(drpRecording(['provider_instance_id' => 'other-instance']))->state)->toBe(RecordingProviderStateEnum::unknown);

    Http::assertSentCount(1);
});

test('artifact asks for the shortest access link and returns its download URL', function () {
    Http::fake(['*' => Http::response(['download_link' => 'https://daily.example/signed?sig=abc', 'expires' => 1])]);

    $artifact = drpProvider()->artifact(drpRecording(['provider_recording_id' => 'rec-2']));

    expect($artifact->downloadUrl)->toBe('https://daily.example/signed?sig=abc')
        ->and(drpSent()[0][0])->toBe('GET')
        ->and(drpSent()[0][1])->toBe('/v1/recordings/rec-2/access-link?valid_for_secs=900');
});

test('deleteProviderCopy deletes by Daily\'s id, and a recording already gone counts as deleted', function (int $httpStatus) {
    Http::fake(['*' => Http::response(['deleted' => true], $httpStatus)]);

    drpProvider()->deleteProviderCopy(drpRecording(['provider_recording_id' => 'rec-3']));

    expect(drpSent())->toBe([['DELETE', '/v1/recordings/rec-3', []]]);
})->with([200, 404]);

test('deleteProviderCopy throws on any other error, and when Daily\'s id isn\'t known yet', function () {
    Http::fake(['*' => Http::response([], 500)]);

    expect(fn () => drpProvider()->deleteProviderCopy(drpRecording(['provider_recording_id' => 'rec-4'])))->toThrow(RequestException::class)
        ->and(fn () => drpProvider()->deleteProviderCopy(drpRecording(['provider_instance_id' => 'other-2'])))->toThrow(RecordingProviderException::class);
});

test('deleteProviderCopy has nothing to do for a recording never sent to Daily', function () {
    Http::fake();

    drpProvider()->deleteProviderCopy(drpRecording(['provider_instance_id' => null]));

    Http::assertNothingSent();
});

test('listProviderRecordings pages to Daily\'s end, keeping recent recordings, and says it is complete', function () {
    $page = fn (int $from, int $count, int $minutesAgo) => collect(range($from, $from + $count - 1))->map(fn ($i) => [
        'id' => "rec-{$i}", 'room_name' => "session-{$i}-1", 'start_ts' => now()->subMinutes($minutesAgo)->timestamp, 'status' => 'finished',
    ])->all();
    // Old ones in the middle don't end the listing (the order is UNVERIFIED): a recent one after them is still kept.
    Http::fakeSequence('*/recordings*')
        ->push(['total_count' => 151, 'data' => [...$page(1, 50, 10), ...$page(51, 50, 60 * 30)]])
        ->push(['total_count' => 151, 'data' => [...$page(101, 2, 20), ...$page(103, 49, 60 * 30)]]);
    Log::spy();

    $list = drpProvider()->listProviderRecordings(now()->subDay());

    expect($list->complete)->toBeTrue()
        ->and($list->items)->toHaveCount(52)
        ->and($list->items[0])->toBeInstanceOf(ProviderRecording::class)
        ->and($list->items[0]->roomName)->toBe('session-1-1')
        ->and($list->items[0]->state)->toBe(RecordingProviderStateEnum::ready)
        ->and($list->items[51]->id)->toBe('rec-102')
        ->and(drpSent()[0][1])->toBe('/v1/recordings?limit=100')
        ->and(drpSent()[1][1])->toBe('/v1/recordings?limit=100&starting_after=rec-100');
    Log::shouldHaveReceived('warning')->once()->withArgs(fn ($message) => str_contains($message, 'not newest first'));
});

test('a listing cut short by the page cap is not complete, and says so', function () {
    Http::fake(['*/recordings*' => fn () => Http::response(['data' => collect(range(1, 100))->map(fn ($i) => [
        'id' => 'rec-'.Str::random(6), 'room_name' => 'r', 'start_ts' => now()->timestamp, 'status' => 'finished',
    ])->all()])]);
    Log::spy();

    $list = drpProvider()->listProviderRecordings(now()->subDay());

    expect($list->complete)->toBeFalse()
        ->and($list->items)->toHaveCount(1000);
    Http::assertSentCount(10);
    Log::shouldHaveReceived('warning')->withArgs(fn ($message) => str_contains($message, 'longer than one reconciler run'));
});

test('findProviderRecording reads one recording, with its instance id and type when Daily gives them', function () {
    Http::fake([
        '*/recordings/rec-5' => Http::response(['id' => 'rec-5', 'room_name' => 'session-7-3', 'status' => 'in-progress', 'instanceId' => 'inst-5', 'type' => 'cloud-audio-only', 'start_ts' => now()->timestamp]),
        '*/recordings/rec-6' => Http::response(['error' => 'not-found'], 404),
    ]);

    $found = drpProvider()->findProviderRecording('rec-5');

    expect($found->instanceId)->toBe('inst-5')
        ->and($found->type)->toBe('cloud-audio-only')
        ->and($found->isInProgress())->toBeTrue()
        ->and(drpProvider()->findProviderRecording('rec-6'))->toBeNull();
});

test('discarding a finished recording deletes it; a running one is stopped in its room', function () {
    Http::fake(['*' => Http::response(['status' => 'sent'])]);

    drpProvider()->discardProviderRecording(new ProviderRecording('rogue-1', 'session-7-3', null, RecordingProviderStateEnum::ready));
    drpProvider()->discardProviderRecording(new ProviderRecording('rogue-3', 'session-7-3', 'their-instance', RecordingProviderStateEnum::in_progress));

    expect(drpSent())->toBe([
        ['DELETE', '/v1/recordings/rogue-1', []],
        ['POST', '/v1/rooms/session-7-3/recordings/stop', ['instanceId' => 'their-instance']],
    ]);
});

test('a running recording is never stopped room-wide: without an instance id, discarding it refuses', function () {
    Http::fake();

    expect(fn () => drpProvider()->discardProviderRecording(new ProviderRecording('rogue-2', 'session-7-3', null, RecordingProviderStateEnum::in_progress)))
        ->toThrow(RecordingProviderException::class);
    Http::assertNothingSent();
});

// The SCRUM-488 spike: whatever recording is doing, no token ever carries enable_recording (nor auto-start), and the
// room is only ever touched by the start itself.
test('with recording switched on, no meeting token or new room ever enables recording', function (bool $receiveOnly, bool $canSendVideo) {
    config(['video.recording.enabled' => true, 'video.recording.daily_room_enable_for_start' => true]);
    Http::fake([
        '*/rooms' => fn (Request $request) => Http::response(['name' => $request->data()['name'], 'url' => 'https://example.daily.co/r']),
        '*/meeting-tokens' => Http::response(['token' => 'jwt']),
    ]);
    $session = Session::factory()->create(['end_time' => now()->addHour()]);
    $videoSession = VideoSession::factory()->create(['session_id' => $session->id, 'provider' => 'daily']);

    app(DailyVideoProvider::class)->createRoom($videoSession);
    app(DailyVideoProvider::class)->createParticipantCredentials($videoSession, User::factory()->create(), 'Name', $receiveOnly, $canSendVideo);

    $bodies = Http::recorded()->map(fn ($pair) => $pair[0]->data())->values();
    expect($bodies)->toHaveCount(2)
        ->and($bodies[0]['properties'])->not->toHaveKeys(['enable_recording', 'start_cloud_recording'])
        ->and($bodies[1]['properties'])->not->toHaveKeys(['enable_recording', 'start_cloud_recording', 'start_cloud_recording_opts'])
        ->and(json_encode($bodies->all()))->not->toContain('recording');
})->with([
    'can send audio and video' => [false, true],
    'audio only' => [false, false],
    'receive only' => [true, true],
]);
