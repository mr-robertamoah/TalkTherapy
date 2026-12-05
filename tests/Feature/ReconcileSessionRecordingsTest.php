<?php

use App\Actions\Recording\ReconcileSessionRecordingsAction;
use App\DTOs\Recording\ProviderRecording;
use App\DTOs\Recording\RecordingStatusDTO;
use App\Enums\RecordingProviderStateEnum;
use App\Enums\SessionRecordingDeletionReasonEnum;
use App\Enums\SessionRecordingStatusEnum;
use App\Jobs\CopyInSessionRecordingJob;
use App\Models\Session;
use App\Models\SessionRecording;
use App\Models\Therapy;
use App\Models\User;
use App\Models\VideoSession;
use App\Services\Fake\FakeRecordingProvider;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

// SCRUM-490 (TT-3.4c): ReconcileSessionRecordingsAction -- settling stuck recordings, and stopping and deleting
// provider recordings in our rooms we don't hold. Recording is on unless a test says otherwise; deleting our own
// recordings' copies never waits for it.

beforeEach(function () {
    config(['video.provider' => 'fake', 'video.recording.enabled' => true]);
    // SCRUM-493: the copy-in queued when a recording reaches processing is held back here (its own tests are in
    // SessionRecordingPlaybackTest), so these see processing as before.
    Queue::fake([CopyInSessionRecordingJob::class]);
});

function rsrFake(): FakeRecordingProvider
{
    return app(FakeRecordingProvider::class);
}

// One of this database's rooms (a video session) on the provider.
function rsrRoom(string $provider = 'fake', ?string $room = null): VideoSession
{
    return VideoSession::factory()->create([
        // SCRUM-491: a real therapy's session in progress, or the reconciler stops its recordings as the session's over.
        'session_id' => Session::factory()->create(['for_id' => Therapy::factory()->create()->id, 'for_type' => Therapy::class])->id, 'provider' => $provider, 'provider_room_id' => $room ?? 'room-'.Str::random(8),
    ]);
}

function rsrRecording(SessionRecordingStatusEnum $status, array $attributes = [], string $provider = 'fake', ?VideoSession $videoSession = null): SessionRecording
{
    $videoSession ??= rsrRoom($provider);

    return SessionRecording::create(array_merge([
        'video_session_id' => $videoSession->id, 'session_id' => $videoSession->session_id,
        'requested_by_user_id' => User::factory()->create()->id, 'status' => $status, 'provider' => $provider,
        'provider_instance_id' => (string) Str::uuid(), 'start_sent_at' => now()->subMinutes(30),
    ], $attributes));
}

function rsrRoomOf(SessionRecording $recording): string
{
    return $recording->videoSession->provider_room_id;
}

// Not touched for longer than the reconciler waits.
function rsrStale(SessionRecording $recording): SessionRecording
{
    SessionRecording::query()->whereKey($recording->id)->toBase()->update(['updated_at' => now()->subMinutes(11)]);

    return $recording->fresh();
}

function rsrListed(string $id, RecordingProviderStateEnum $state = RecordingProviderStateEnum::ready, ?string $room = null, ?string $instanceId = null, $startedAt = null): ProviderRecording
{
    $item = new ProviderRecording($id, $room ?? rsrRoom()->provider_room_id, $instanceId, $state, $startedAt ?? now()->subMinutes(30));
    rsrFake()->addProviderRecording($item);

    return $item;
}

function rsrRun(): array
{
    return ReconcileSessionRecordingsAction::new()->execute();
}

// --- Provider recordings in our rooms we don't hold -------------------------------------------------------------------

test('a finished provider recording in our room we hold no row for is deleted', function () {
    rsrListed('rogue-1');

    expect(rsrRun()['unknownDiscarded'])->toBe(1)
        ->and(rsrFake()->discarded)->toBe(['rogue-1'])
        ->and(rsrFake()->providerRecordings())->toBe([]);
});

test('a running provider recording we hold no row for is stopped by its instance id, then deleted on a later run', function () {
    rsrListed('rogue-2', RecordingProviderStateEnum::in_progress, instanceId: (string) Str::uuid());

    rsrRun();
    expect(rsrFake()->providerRecordings())->toHaveKey('rogue-2');

    rsrRun();
    expect(rsrFake()->providerRecordings())->toBe([])
        ->and(rsrFake()->discarded)->toBe(['rogue-2', 'rogue-2']);
});

test('an unknown recording in our room is discarded whether recording is on or off -- nobody consented to it', function (bool $recordingOn) {
    config(['video.recording.enabled' => $recordingOn]);
    $item = rsrListed('rogue-any');
    Log::spy();

    expect(rsrRun()['unknownDiscarded'])->toBe(1)
        ->and(rsrFake()->discarded)->toBe(['rogue-any']);
    Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context = []) => $message === 'A provider recording we do not hold was stopped or deleted.'
        && $context['room'] === $item->roomName && $context['providerRecordingId'] === 'rogue-any');
})->with(['recording on' => true, 'recording off' => false]);

test('a running unknown recording without an instance id is never stopped room-wide; it is deleted once finished', function () {
    $room = rsrRoom()->provider_room_id;
    rsrListed('no-instance', RecordingProviderStateEnum::in_progress, room: $room);

    expect(rsrRun()['unstoppable'])->toBe(1)
        ->and(rsrFake()->discarded)->toBe([]);

    rsrFake()->addProviderRecording(new ProviderRecording('no-instance', $room, null, RecordingProviderStateEnum::ready, now()->subMinutes(30)));
    rsrRun();

    expect(rsrFake()->discarded)->toBe(['no-instance'])
        ->and(rsrFake()->providerRecordings())->toBe([]);
});

test('a provider recording with an instance id we never issued is not ours', function () {
    $recording = rsrRecording(SessionRecordingStatusEnum::recording);
    rsrListed('rogue-3', room: rsrRoomOf($recording), instanceId: (string) Str::uuid());

    rsrRun();

    expect(rsrFake()->discarded)->toBe(['rogue-3'])
        ->and($recording->fresh()->provider_recording_id)->toBeNull();
});

// --- Recordings that aren't in our rooms ------------------------------------------------------------------------------

test('a recording in a room we never created is never discarded or adopted', function (bool $recordingOn) {
    config(['video.recording.enabled' => $recordingOn]);
    $recording = rsrRecording(SessionRecordingStatusEnum::recording);
    rsrListed('elsewhere-1', room: 'a-room-we-never-made', startedAt: $recording->start_sent_at);
    Log::spy();

    $counts = rsrRun();

    expect($counts['foreignIgnored'])->toBe(1)
        ->and(rsrFake()->discarded)->toBe([])
        ->and(rsrFake()->providerRecordings())->toHaveKey('elsewhere-1')
        ->and($recording->fresh()->provider_recording_id)->toBeNull();
    Log::shouldHaveReceived('info')->withArgs(fn ($message) => str_contains($message, 'outside this environment\'s rooms'))->once();

    // Logged once a day, not every run.
    rsrRun();
    Log::shouldHaveReceived('info')->withArgs(fn ($message) => str_contains($message, 'outside this environment\'s rooms'))->once();
})->with(['recording on' => true, 'recording off' => false]);

test('on Daily, another environment\'s room is ignored even if its name is in our database', function () {
    config(['video.provider' => 'daily', 'services.daily.base_url' => 'https://api.daily.test/v1', 'video.room_prefix' => 'tt-production-']);
    // A room name without our prefix -- e.g. staging's, on a shared Daily domain.
    rsrRoom('daily', 'tt-staging-session-1-1');
    rsrRoom('daily', 'tt-production-session-2-2');
    Http::fake([
        'api.daily.test/v1/recordings?*' => Http::response(['total_count' => 2, 'data' => [
            ['id' => 'staging-rec', 'room_name' => 'tt-staging-session-1-1', 'start_ts' => now()->subMinutes(20)->timestamp, 'status' => 'finished'],
            ['id' => 'ours-rogue', 'room_name' => 'tt-production-session-2-2', 'start_ts' => now()->subMinutes(20)->timestamp, 'status' => 'finished'],
        ]]),
        'api.daily.test/v1/recordings/ours-rogue' => Http::response(['id' => 'ours-rogue', 'room_name' => 'tt-production-session-2-2', 'status' => 'finished']),
    ]);

    $counts = rsrRun();

    expect($counts['foreignIgnored'])->toBe(1)
        ->and($counts['unknownDiscarded'])->toBe(1);
    Http::assertSent(fn ($request) => $request->method() === 'DELETE' && str_ends_with($request->url(), '/recordings/ours-rogue'));
    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'staging-rec'));
});

// --- Matching and adoption --------------------------------------------------------------------------------------------

test('a provider recording of a deleted, failed or not-recorded recording is deleted, and the row records it', function (SessionRecordingStatusEnum $status, bool $recordingOn) {
    config(['video.recording.enabled' => $recordingOn]);
    $recording = rsrRecording($status, ['provider_recording_id' => 'dead-1', 'deleted_at' => now()]);
    rsrListed('dead-1', room: rsrRoomOf($recording));

    $counts = rsrRun();

    expect(rsrFake()->deleted)->toBe([$recording->id])
        ->and($recording->fresh()->provider_deleted_at)->not->toBeNull()
        ->and($counts['providerCopiesDeleted'])->toBe(1);
})->with([SessionRecordingStatusEnum::deleted, SessionRecordingStatusEnum::failed, SessionRecordingStatusEnum::not_recorded])
    ->with(['recording on' => true, 'recording off' => false]);

test('a provider recording still running for a deleted recording is stopped first', function () {
    $recording = rsrRecording(SessionRecordingStatusEnum::deleted, ['provider_recording_id' => 'dead-2']);
    rsrListed('dead-2', RecordingProviderStateEnum::in_progress, room: rsrRoomOf($recording));

    rsrRun();

    expect(rsrFake()->discarded)->toBe(['dead-2'])
        ->and($recording->fresh()->provider_deleted_at)->toBeNull();

    rsrRun();

    expect(rsrFake()->deleted)->toBe([$recording->id])
        ->and($recording->fresh()->provider_deleted_at)->not->toBeNull();
});

test('a dead recording whose provider copy is already deleted is left alone', function () {
    $recording = rsrRecording(SessionRecordingStatusEnum::deleted, ['provider_recording_id' => 'dead-3', 'provider_deleted_at' => now()]);
    rsrListed('dead-3', room: rsrRoomOf($recording));

    rsrRun();

    expect(rsrFake()->deleted)->toBe([])
        ->and(rsrFake()->discarded)->toBe([]);
});

test('a recording matched by our instance id learns the provider\'s id, and a live one is left alone', function () {
    $recording = rsrRecording(SessionRecordingStatusEnum::recording);
    rsrListed('ours-1', RecordingProviderStateEnum::in_progress, room: rsrRoomOf($recording), instanceId: $recording->provider_instance_id);

    $counts = rsrRun();

    expect($recording->fresh()->provider_recording_id)->toBe('ours-1')
        ->and($counts['adopted'])->toBe(1)
        ->and(rsrFake()->discarded)->toBe([])
        ->and($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::recording);
});

test('the instance id the list leaves out is fetched from the recording itself', function () {
    $recording = rsrRecording(SessionRecordingStatusEnum::recording, ['start_sent_at' => now()->subHours(2)]);
    $fake = Mockery::mock(FakeRecordingProvider::class)->makePartial();
    $fake->addProviderRecording(new ProviderRecording('ours-2', rsrRoomOf($recording), null, RecordingProviderStateEnum::in_progress, now()->subMinutes(30)));
    $fake->shouldReceive('findProviderRecording')->with('ours-2')->andReturn(
        new ProviderRecording('ours-2', rsrRoomOf($recording), $recording->provider_instance_id, RecordingProviderStateEnum::in_progress, now()->subMinutes(30)),
    );
    app()->instance(FakeRecordingProvider::class, $fake);

    rsrRun();

    // Adopted by instance id, though its start time is far from ours.
    expect($recording->fresh()->provider_recording_id)->toBe('ours-2');
});

test('without an instance id, a recording is adopted by the start we sent just before it', function () {
    $recording = rsrRecording(SessionRecordingStatusEnum::recording, ['start_sent_at' => now()->subMinutes(10)]);
    rsrListed('timed', RecordingProviderStateEnum::in_progress, room: rsrRoomOf($recording), startedAt: now()->subMinutes(10)->addSeconds(20));

    rsrRun();

    expect($recording->fresh()->provider_recording_id)->toBe('timed');
});

test('without an instance id, a recording that started too long after, or before, our start is not ours', function (int $offsetSeconds) {
    $recording = rsrRecording(SessionRecordingStatusEnum::recording, ['start_sent_at' => now()->subMinutes(10)]);
    rsrListed('untimely', RecordingProviderStateEnum::ready, room: rsrRoomOf($recording), startedAt: now()->subMinutes(10)->addSeconds($offsetSeconds));

    rsrRun();

    expect($recording->fresh()->provider_recording_id)->toBeNull()
        ->and(rsrFake()->discarded)->toBe(['untimely']);
})->with(['three minutes after' => 180, 'a minute before' => -60]);

test('an orphan from a failed start is deleted as that start\'s, and the next start adopts its own', function () {
    // A's start threw after Daily had started recording #1; B then started #2 in the same call.
    $videoSession = rsrRoom();
    $a = rsrRecording(SessionRecordingStatusEnum::failed, ['start_sent_at' => now()->subMinutes(10)], videoSession: $videoSession);
    $b = rsrRecording(SessionRecordingStatusEnum::recording, ['start_sent_at' => now()->subMinutes(8)], videoSession: $videoSession);
    rsrListed('orphan-1', RecordingProviderStateEnum::ready, room: $videoSession->provider_room_id, startedAt: now()->subMinutes(10)->addSeconds(5));
    rsrListed('second-2', RecordingProviderStateEnum::in_progress, room: $videoSession->provider_room_id, startedAt: now()->subMinutes(8)->addSeconds(5));

    rsrRun();

    expect($a->fresh()->provider_recording_id)->toBe('orphan-1')
        ->and($a->fresh()->provider_deleted_at)->not->toBeNull()
        ->and(rsrFake()->deleted)->toBe([$a->id])
        ->and($b->fresh()->provider_recording_id)->toBe('second-2')
        ->and($b->fresh()->status)->toBe(SessionRecordingStatusEnum::recording)
        ->and(rsrFake()->providerRecordings())->toHaveKey('second-2');
});

test('a recording that could be either of two of ours is left for a later run', function () {
    $videoSession = rsrRoom();
    $a = rsrRecording(SessionRecordingStatusEnum::failed, ['start_sent_at' => now()->subMinutes(10)], videoSession: $videoSession);
    $b = rsrRecording(SessionRecordingStatusEnum::recording, ['start_sent_at' => now()->subMinutes(10)->addSeconds(10)], videoSession: $videoSession);
    rsrListed('which', RecordingProviderStateEnum::in_progress, room: $videoSession->provider_room_id, startedAt: now()->subMinutes(10)->addSeconds(15));

    expect(rsrRun()['ambiguous'])->toBe(1)
        ->and($a->fresh()->provider_recording_id)->toBeNull()
        ->and($b->fresh()->provider_recording_id)->toBeNull()
        ->and(rsrFake()->discarded)->toBe([]);
});

test('a second unmatched recording in the same window makes the match ambiguous', function () {
    $recording = rsrRecording(SessionRecordingStatusEnum::recording, ['start_sent_at' => now()->subMinutes(10)]);
    rsrListed('twin-1', RecordingProviderStateEnum::in_progress, room: rsrRoomOf($recording), startedAt: now()->subMinutes(10)->addSeconds(5));
    rsrListed('twin-2', RecordingProviderStateEnum::in_progress, room: rsrRoomOf($recording), startedAt: now()->subMinutes(10)->addSeconds(40));

    expect(rsrRun()['ambiguous'])->toBe(2)
        ->and($recording->fresh()->provider_recording_id)->toBeNull()
        ->and(rsrFake()->discarded)->toBe([]);
});

test('a provider recording older than the lookback is not considered', function () {
    rsrListed('ancient', startedAt: now()->subHours(25));

    rsrRun();

    expect(rsrFake()->discarded)->toBe([]);
});

// SCRUM-493: once copied in, the provider's copy goes -- a copy-in that couldn't delete it leaves it to step 2.
test('an available recording\'s provider copy left behind by the copy-in is deleted, and one already deleted is left alone', function () {
    $recording = rsrRecording(SessionRecordingStatusEnum::available, ['provider_recording_id' => 'kept-1']);
    rsrListed('kept-1', room: rsrRoomOf($recording));
    $done = rsrRecording(SessionRecordingStatusEnum::available, ['provider_recording_id' => 'kept-2', 'provider_deleted_at' => now()]);
    rsrListed('kept-2', room: rsrRoomOf($done));

    rsrRun();

    expect(rsrFake()->deleted)->toBe([$recording->id])
        ->and(rsrFake()->discarded)->toBe([])
        ->and($recording->fresh()->provider_deleted_at)->not->toBeNull()
        ->and($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::available);
});

test('a provider copy the delete path couldn\'t delete is deleted by a later run', function () {
    $recording = rsrRecording(SessionRecordingStatusEnum::deleted, ['provider_recording_id' => 'left-1', 'deletion_reason' => SessionRecordingDeletionReasonEnum::participant_request]);

    rsrRun();

    expect(rsrFake()->deleted)->toBe([$recording->id])
        ->and($recording->fresh()->provider_deleted_at)->not->toBeNull();

    rsrRun();

    expect(rsrFake()->deleted)->toBe([$recording->id]);
});

test('one provider failure doesn\'t stop the rest, and failures are counted', function () {
    rsrListed('rogue-a');
    rsrListed('rogue-b');
    rsrFake()->failNext('discardProviderRecording');
    $left = rsrRecording(SessionRecordingStatusEnum::deleted, ['provider_recording_id' => 'left-2']);
    rsrFake()->failNext('deleteProviderCopy');

    $counts = rsrRun();

    expect($counts['errors'])->toBe(2)
        ->and(rsrFake()->discarded)->toBe(['rogue-b'])
        ->and($left->fresh()->provider_deleted_at)->toBeNull();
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

test('switching recording off stops what is still asked for or running', function () {
    config(['video.recording.enabled' => false]);
    $asked = rsrRecording(SessionRecordingStatusEnum::consenting);
    $running = rsrRecording(SessionRecordingStatusEnum::recording, ['provider_recording_id' => 'live-2']);
    $starting = rsrRecording(SessionRecordingStatusEnum::starting, ['provider_recording_id' => 'live-3']);

    expect(rsrRun()['stoppedSwitchedOff'])->toBe(3)
        ->and($asked->fresh()->status)->toBe(SessionRecordingStatusEnum::not_recorded)
        ->and($running->fresh()->status)->toBe(SessionRecordingStatusEnum::processing)
        ->and($starting->fresh()->stop_requested_at)->not->toBeNull()
        ->and(rsrFake()->stopped)->toBe([$running->id]);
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

test('a recording with no provider id is not judged by a listing that can\'t be trusted', function (Closure $breakListing) {
    $recording = rsrStale(rsrRecording(SessionRecordingStatusEnum::starting, ['start_sent_at' => now()->subMinutes(12)]));
    $breakListing($recording);

    expect(rsrRun()['awaitingProvider'])->toBe(0)
        ->and($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::starting);
})->with([
    'the listing failed' => [fn () => rsrFake()->failNext('listProviderRecordings')],
    'the listing was cut short' => [fn () => rsrFake()->listComplete = false],
    'an item in our room errored' => [function () {
        rsrListed('flaky');
        rsrFake()->failNext('findProviderRecording');
    }],
    'an item in its room was ambiguous' => [function (SessionRecording $recording) {
        rsrRecording(SessionRecordingStatusEnum::failed, ['start_sent_at' => now()->subMinutes(12)->addSeconds(5)], videoSession: $recording->videoSession);
        rsrListed('either', RecordingProviderStateEnum::in_progress, room: rsrRoomOf($recording), startedAt: now()->subMinutes(12)->addSeconds(10));
    }],
]);

test('a recording with no provider id is only failed after missing from three trusted listings', function () {
    $recording = rsrStale(rsrRecording(SessionRecordingStatusEnum::starting));

    rsrRun();
    rsrRun();

    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::starting);

    rsrRun();

    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::failed);
});

// --- Rooms, budget, providers -----------------------------------------------------------------------------------------

test('while the room setting is in use, rooms of recent recordings past their start are secured again', function () {
    config(['video.recording.daily_room_enable_for_start' => true]);
    $recording = rsrRecording(SessionRecordingStatusEnum::recording, ['provider_recording_id' => 'sec-1']);
    $starting = rsrRecording(SessionRecordingStatusEnum::starting, ['provider_recording_id' => 'sec-2']);

    expect(rsrRun()['roomsSecured'])->toBe(1)
        ->and(rsrFake()->secured)->toBe([$recording->video_session_id]);

    config(['video.recording.daily_room_enable_for_start' => false]);
    rsrRun();

    expect(rsrFake()->secured)->toHaveCount(1);
});

test('a run stops once its provider-call budget is spent', function () {
    config(['video.recording.reconcile_max_provider_calls' => 2]);
    foreach (range(1, 4) as $i) {
        rsrListed("budget-{$i}", instanceId: (string) Str::uuid());
    }

    rsrRun();

    // One call listed them; one more discarded the first.
    expect(rsrFake()->discarded)->toBe(['budget-1']);
});

test('a running recording matched to a dead row is stopped with that row\'s instance id on Daily', function () {
    config(['video.provider' => 'daily', 'services.daily.base_url' => 'https://api.daily.test/v1', 'video.room_prefix' => 'tt-test-']);
    $recording = rsrRecording(SessionRecordingStatusEnum::deleted, ['provider_recording_id' => 'dead-daily', 'provider_instance_id' => 'inst-dead'], 'daily', rsrRoom('daily', 'tt-test-session-3-3'));
    Http::fake([
        'api.daily.test/v1/recordings?*' => Http::response(['data' => [
            ['id' => 'dead-daily', 'room_name' => 'tt-test-session-3-3', 'start_ts' => now()->subMinutes(20)->timestamp, 'status' => 'in-progress'],
        ]]),
        '*' => Http::response(['status' => 'sent']),
    ]);

    rsrRun();

    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/rooms/tt-test-session-3-3/recordings/stop') && $request->data() === ['instanceId' => 'inst-dead']);
    expect($recording->fresh()->provider_deleted_at)->toBeNull();
});

test('a run stops at the provider\'s first 429', function () {
    config(['video.provider' => 'daily', 'services.daily.base_url' => 'https://api.daily.test/v1']);
    Http::fake(['*' => Http::response(['error' => 'rate-limit'], 429)]);
    rsrRecording(SessionRecordingStatusEnum::deleted, ['provider_recording_id' => 'left-a'], 'daily');
    rsrRecording(SessionRecordingStatusEnum::deleted, ['provider_recording_id' => 'left-b'], 'daily');
    Log::spy();

    rsrRun();

    Http::assertSentCount(1);
    Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context = []) => str_contains($message, 'stopped early') && str_contains($context['reason'] ?? '', '429'));
});

test('on a provider recording doesn\'t support, the reconciler does nothing', function () {
    config(['video.provider' => 'chime']);
    rsrListed('rogue-c');

    expect(array_sum(rsrRun()))->toBe(0)
        ->and(rsrFake()->discarded)->toBe([]);
});

test('after a switch to an unsupported provider, recordings made on a supported one are still cleaned up', function () {
    config(['video.provider' => 'chime']);
    $recording = rsrRecording(SessionRecordingStatusEnum::deleted, ['provider_recording_id' => 'old-1']);

    rsrRun();

    expect(rsrFake()->deleted)->toBe([$recording->id]);
});

// --- The command and its schedule -------------------------------------------------------------------------------------

test('the command runs the reconciler, unless its kill switch is off', function () {
    rsrListed('rogue-k');
    config(['video.recording.reconcile_enabled' => false]);

    $this->artisan('recordings:reconcile')->expectsOutputToContain('switched off')->assertSuccessful();
    expect(rsrFake()->discarded)->toBe([]);

    config(['video.recording.reconcile_enabled' => true]);
    $this->artisan('recordings:reconcile')->assertSuccessful();
    expect(rsrFake()->discarded)->toBe(['rogue-k']);
});

test('the kill switch is on unless set to false', function (?string $value, bool $expected) {
    if ($value !== null) {
        putenv("RECORDING_RECONCILE_ENABLED={$value}");
    }

    try {
        expect((require base_path('config/video.php'))['recording']['reconcile_enabled'])->toBe($expected);
    } finally {
        putenv('RECORDING_RECONCILE_ENABLED');
    }
})->with([[null, true], ['true', true], ['false', false]]);

test('the reconciler is scheduled every five minutes, on one server, without overlapping', function () {
    $this->artisan('schedule:list')->expectsOutputToContain('recordings:reconcile');
    $event = collect(app(Schedule::class)->events())->first(fn ($event) => $event->description === 'reconcile-session-recordings');

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('*/5 * * * *')
        ->and($event->onOneServer)->toBeTrue()
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->expiresAt)->toBe(30)
        ->and($event->runInBackground)->toBeTrue();
});
