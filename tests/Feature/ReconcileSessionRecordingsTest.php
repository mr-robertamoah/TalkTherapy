<?php

use App\Actions\Recording\ReconcileSessionRecordingsAction;
use App\DTOs\Recording\ProviderRecording;
use App\DTOs\Recording\RecordingStatusDTO;
use App\Enums\RecordingProviderStateEnum;
use App\Enums\SessionRecordingDeletionReasonEnum;
use App\Enums\SessionRecordingStatusEnum;
use App\Models\Session;
use App\Models\SessionRecording;
use App\Models\User;
use App\Models\VideoSession;
use App\Services\Fake\FakeRecordingProvider;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

// SCRUM-490 (TT-3.4c): ReconcileSessionRecordingsAction -- settling stuck recordings, and stopping and deleting
// provider recordings we don't hold. Recording is switched off throughout: cleaning up never waits for the toggle.

beforeEach(function () {
    config(['video.provider' => 'fake', 'video.recording.enabled' => false]);
});

function rsrFake(): FakeRecordingProvider
{
    return app(FakeRecordingProvider::class);
}

function rsrRecording(SessionRecordingStatusEnum $status, array $attributes = [], string $provider = 'fake', ?string $room = null): SessionRecording
{
    $session = Session::factory()->create();
    $videoSession = VideoSession::factory()->create([
        'session_id' => $session->id, 'provider' => $provider, 'provider_room_id' => $room ?? 'room-'.Str::random(8),
    ]);

    return SessionRecording::create(array_merge([
        'video_session_id' => $videoSession->id, 'session_id' => $session->id,
        'requested_by_user_id' => User::factory()->create()->id, 'status' => $status, 'provider' => $provider,
        'provider_instance_id' => (string) Str::uuid(),
    ], $attributes));
}

// Not touched for longer than the reconciler waits.
function rsrStale(SessionRecording $recording): SessionRecording
{
    SessionRecording::query()->whereKey($recording->id)->toBase()->update(['updated_at' => now()->subMinutes(11)]);

    return $recording->fresh();
}

function rsrListed(string $id, RecordingProviderStateEnum $state = RecordingProviderStateEnum::ready, ?string $room = 'some-room', ?string $instanceId = null): ProviderRecording
{
    $item = new ProviderRecording($id, $room, $instanceId, $state, now()->subMinutes(30));
    rsrFake()->addProviderRecording($item);

    return $item;
}

function rsrRun(): array
{
    return ReconcileSessionRecordingsAction::new()->execute();
}

// --- Provider recordings we don't hold --------------------------------------------------------------------------------

test('a finished provider recording we hold no row for is deleted', function () {
    rsrListed('rogue-1');

    expect(rsrRun()['unknownDiscarded'])->toBe(1)
        ->and(rsrFake()->discarded)->toBe(['rogue-1'])
        ->and(rsrFake()->providerRecordings())->toBe([]);
});

test('a running provider recording we hold no row for is stopped, then deleted on a later run', function () {
    rsrListed('rogue-2', RecordingProviderStateEnum::in_progress);

    rsrRun();
    expect(rsrFake()->providerRecordings())->toHaveKey('rogue-2');

    rsrRun();
    expect(rsrFake()->providerRecordings())->toBe([])
        ->and(rsrFake()->discarded)->toBe(['rogue-2', 'rogue-2']);
});

test('a provider recording with an instance id we never issued is not ours', function () {
    rsrRecording(SessionRecordingStatusEnum::recording, room: 'shared-room');
    rsrListed('rogue-3', room: 'shared-room', instanceId: (string) Str::uuid());

    rsrRun();

    expect(rsrFake()->discarded)->toBe(['rogue-3']);
});

test('a provider recording of a deleted, failed or not-recorded recording is deleted, and the row records it', function (SessionRecordingStatusEnum $status) {
    $recording = rsrRecording($status, ['provider_recording_id' => 'dead-1', 'deleted_at' => now()]);
    rsrListed('dead-1');

    $counts = rsrRun();

    expect(rsrFake()->deleted)->toBe([$recording->id])
        ->and($recording->fresh()->provider_deleted_at)->not->toBeNull()
        ->and($counts['providerCopiesDeleted'])->toBe(1);
})->with([SessionRecordingStatusEnum::deleted, SessionRecordingStatusEnum::failed, SessionRecordingStatusEnum::not_recorded]);

test('a provider recording still running for a deleted recording is stopped first', function () {
    $recording = rsrRecording(SessionRecordingStatusEnum::deleted, ['provider_recording_id' => 'dead-2']);
    rsrListed('dead-2', RecordingProviderStateEnum::in_progress);

    rsrRun();

    expect(rsrFake()->discarded)->toBe(['dead-2'])
        ->and($recording->fresh()->provider_deleted_at)->toBeNull();

    rsrRun();

    expect(rsrFake()->deleted)->toBe([$recording->id])
        ->and($recording->fresh()->provider_deleted_at)->not->toBeNull();
});

test('a recording matched by our instance id learns the provider\'s id, and a live one is left alone', function () {
    $recording = rsrRecording(SessionRecordingStatusEnum::recording);
    rsrListed('ours-1', RecordingProviderStateEnum::in_progress, instanceId: $recording->provider_instance_id);

    $counts = rsrRun();

    expect($recording->fresh()->provider_recording_id)->toBe('ours-1')
        ->and($counts['adopted'])->toBe(1)
        ->and(rsrFake()->discarded)->toBe([])
        ->and($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::recording);
});

test('without an instance id, the earliest recording in our room is adopted and any later one is discarded', function () {
    // Started after our row, as a real start is.
    $recording = rsrRecording(SessionRecordingStatusEnum::recording, room: 'our-room');
    rsrFake()->addProviderRecording(new ProviderRecording('later', 'our-room', null, RecordingProviderStateEnum::in_progress, now()->addMinutes(2)));
    rsrFake()->addProviderRecording(new ProviderRecording('first', 'our-room', null, RecordingProviderStateEnum::in_progress, now()->addMinute()));

    rsrRun();

    expect($recording->fresh()->provider_recording_id)->toBe('first')
        ->and(rsrFake()->discarded)->toBe(['later']);
});

test('a provider recording older than the lookback is not considered', function () {
    rsrFake()->addProviderRecording(new ProviderRecording('ancient', 'r', null, RecordingProviderStateEnum::ready, now()->subHours(25)));

    rsrRun();

    expect(rsrFake()->discarded)->toBe([]);
});

test('an available recording\'s provider copy is left for the copy-in', function () {
    rsrRecording(SessionRecordingStatusEnum::available, ['provider_recording_id' => 'kept-1']);
    rsrListed('kept-1');

    rsrRun();

    expect(rsrFake()->deleted)->toBe([])
        ->and(rsrFake()->discarded)->toBe([]);
});

test('a provider copy the delete path couldn\'t delete is deleted by a later run', function () {
    $recording = rsrRecording(SessionRecordingStatusEnum::deleted, ['provider_recording_id' => 'left-1', 'deletion_reason' => SessionRecordingDeletionReasonEnum::participant_request]);

    rsrRun();

    expect(rsrFake()->deleted)->toBe([$recording->id])
        ->and($recording->fresh()->provider_deleted_at)->not->toBeNull();

    rsrRun();

    expect(rsrFake()->deleted)->toBe([$recording->id]);
});

test('one provider failure doesn\'t stop the rest', function () {
    rsrListed('rogue-a');
    rsrListed('rogue-b');
    rsrFake()->failNext('discardProviderRecording');

    $counts = rsrRun();

    expect($counts['errors'])->toBe(1)
        ->and(rsrFake()->discarded)->toBe(['rogue-b']);
});

// --- Stuck recordings -------------------------------------------------------------------------------------------------

test('a stuck recording the provider failed, or doesn\'t have, is failed', function (SessionRecordingStatusEnum $status) {
    $recording = rsrStale(rsrRecording($status, ['provider_recording_id' => 'gone-1']));
    rsrFake()->scriptStatus('gone-1', RecordingStatusDTO::failed());

    expect(rsrRun()['failed'])->toBe(1)
        ->and($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::failed);
})->with([SessionRecordingStatusEnum::starting, SessionRecordingStatusEnum::recording, SessionRecordingStatusEnum::stopping, SessionRecordingStatusEnum::processing]);

test('a stuck starting recording the provider confirms becomes recording', function () {
    $recording = rsrStale(rsrRecording(SessionRecordingStatusEnum::starting, ['provider_recording_id' => 'conf-1']));

    rsrRun();

    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::recording);
});

test('a stuck starting recording a stop was asked for is stopped and deleted', function () {
    $recording = rsrStale(rsrRecording(SessionRecordingStatusEnum::starting, ['provider_recording_id' => 'conf-2', 'stop_requested_at' => now()->subMinutes(11)]));

    rsrRun();

    $recording->refresh();
    expect($recording->status)->toBe(SessionRecordingStatusEnum::deleted)
        ->and($recording->deletion_reason)->toBe(SessionRecordingDeletionReasonEnum::stopped_while_starting)
        ->and(rsrFake()->stopped)->toBe([$recording->id])
        ->and(rsrFake()->deleted)->toBe([$recording->id]);
});

test('a stuck stopping recording is stopped again and moves to processing', function () {
    $recording = rsrStale(rsrRecording(SessionRecordingStatusEnum::stopping, ['provider_recording_id' => 'stop-1']));
    rsrFake()->scriptStatus('stop-1', RecordingStatusDTO::inProgress());

    rsrRun();

    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::processing)
        ->and(rsrFake()->stopped)->toBe([$recording->id]);
});

test('a recording whose stop never ran is stopped', function () {
    $recording = rsrStale(rsrRecording(SessionRecordingStatusEnum::recording, ['provider_recording_id' => 'stop-2', 'stop_requested_at' => now()->subMinutes(11)]));
    rsrFake()->scriptStatus('stop-2', RecordingStatusDTO::inProgress());

    rsrRun();

    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::processing);
});

test('a running recording nobody asked to stop is left recording', function () {
    $recording = rsrStale(rsrRecording(SessionRecordingStatusEnum::recording, ['provider_recording_id' => 'live-1']));

    rsrRun();

    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::recording)
        ->and(rsrFake()->stopped)->toBe([]);
});

test('a processing recording the provider has ready is marked ready for the copy-in, once', function () {
    $recording = rsrStale(rsrRecording(SessionRecordingStatusEnum::processing, ['provider_recording_id' => 'ready-1']));
    rsrFake()->scriptStatus('ready-1', RecordingStatusDTO::ready(1234));

    rsrRun();

    $recording->refresh();
    expect($recording->status)->toBe(SessionRecordingStatusEnum::processing)
        ->and($recording->provider_ready_at)->not->toBeNull()
        ->and($recording->duration_seconds)->toBe(1234);

    $readyAt = $recording->provider_ready_at;
    $this->travel(20)->minutes();
    rsrRun();

    expect($recording->fresh()->provider_ready_at->equalTo($readyAt))->toBeTrue();
});

test('a recording that finished at the provider while still recording moves to processing, ready', function () {
    $recording = rsrStale(rsrRecording(SessionRecordingStatusEnum::recording, ['provider_recording_id' => 'max-1']));
    rsrFake()->scriptStatus('max-1', RecordingStatusDTO::ready(5400));

    rsrRun();

    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::processing)
        ->and($recording->fresh()->provider_ready_at)->not->toBeNull();
});

test('a recording that moved recently is not checked yet', function () {
    $recording = rsrRecording(SessionRecordingStatusEnum::starting, ['provider_recording_id' => 'fresh-1']);
    rsrFake()->scriptStatus('fresh-1', RecordingStatusDTO::failed());

    rsrRun();

    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::starting);
});

test('when the provider couldn\'t be listed, a recording with no provider id is not failed for it', function () {
    $recording = rsrStale(rsrRecording(SessionRecordingStatusEnum::starting));
    rsrFake()->failNext('listProviderRecordings');

    rsrRun();

    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::starting);

    // Listed fine, and still nowhere: failed.
    rsrRun();

    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::failed);
});

// --- Providers --------------------------------------------------------------------------------------------------------

test('on a provider recording doesn\'t support, the reconciler does nothing', function () {
    config(['video.provider' => 'chime']);
    rsrListed('rogue-c');

    expect(rsrRun())->toBe(['adopted' => 0, 'unknownDiscarded' => 0, 'providerCopiesDeleted' => 0, 'settled' => 0, 'failed' => 0, 'errors' => 0])
        ->and(rsrFake()->discarded)->toBe([]);
});

test('after a switch to an unsupported provider, recordings made on a supported one are still cleaned up', function () {
    config(['video.provider' => 'chime']);
    $recording = rsrRecording(SessionRecordingStatusEnum::deleted, ['provider_recording_id' => 'old-1']);

    rsrRun();

    expect(rsrFake()->deleted)->toBe([$recording->id]);
});

test('on Daily it lists and deletes over Daily\'s API', function () {
    config(['video.provider' => 'daily', 'services.daily.base_url' => 'https://api.daily.test/v1']);
    Http::fake([
        'api.daily.test/v1/recordings?*' => Http::response(['total_count' => 1, 'data' => [
            ['id' => 'daily-rogue', 'room_name' => 'session-9-9', 'start_ts' => now()->subMinutes(20)->timestamp, 'status' => 'finished', 'duration' => 30],
        ]]),
        'api.daily.test/v1/recordings/daily-rogue' => Http::response(['deleted' => true, 'id' => 'daily-rogue']),
    ]);

    expect(rsrRun()['unknownDiscarded'])->toBe(1);
    Http::assertSent(fn ($request) => $request->method() === 'DELETE' && str_ends_with($request->url(), '/recordings/daily-rogue'));
});

test('the reconciler is scheduled every five minutes, on one server, without overlapping', function () {
    $this->artisan('schedule:list')->expectsOutputToContain('recordings:reconcile');
    $event = collect(app(Schedule::class)->events())->first(fn ($event) => $event->description === 'reconcile-session-recordings');

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('*/5 * * * *')
        ->and($event->onOneServer)->toBeTrue()
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->runInBackground)->toBeTrue();
});
