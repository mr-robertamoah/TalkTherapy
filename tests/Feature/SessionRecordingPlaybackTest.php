<?php

use App\Actions\Recording\CopyInSessionRecordingAction;
use App\Actions\Recording\DeleteSessionRecordingAction;
use App\Actions\Recording\EnsureUserCanPlaySessionRecordingAction;
use App\Actions\Recording\ListSessionRecordingsAction;
use App\Actions\Recording\ReconcileSessionRecordingsAction;
use App\Actions\Recording\StopSessionRecordingAction;
use App\Actions\Recording\SweepExpiredSessionRecordingsAction;
use App\Actions\User\AnonymiseClosedAccountAction;
use App\Actions\User\ExportYourDataAction;
use App\Actions\User\GetYourDataAction;
use App\DTOs\Recording\RecordingArtifact;
use App\DTOs\Recording\RecordingStatusDTO;
use App\Enums\AdministratorTypeEnum;
use App\Enums\ReportStatusEnum;
use App\Enums\SessionRecordingConsentDecisionEnum;
use App\Enums\SessionRecordingDeletionReasonEnum;
use App\Enums\SessionRecordingStatusEnum;
use App\Exceptions\SessionRecordingUnavailableException;
use App\Jobs\CopyInSessionRecordingJob;
use App\Jobs\DeleteWithdrawnSessionRecordingsJob;
use App\Models\AdminContentAccess;
use App\Models\Administrator;
use App\Models\Counsellor;
use App\Models\Report;
use App\Models\Session;
use App\Models\SessionRecording;
use App\Models\SessionRecordingConsent;
use App\Models\Suspension;
use App\Models\Therapy;
use App\Models\User;
use App\Models\VideoSession;
use App\Services\Fake\FakeRecordingProvider;
use App\Services\Recording\RecordingProviderException;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

// SCRUM-493 (TT-3.4f): the copy-in, who may play a recording and how it streams, the recordings lists, the retention
// sweep, a participant's delete, account erasure and "What we hold about you" -- on the fake recording provider, with
// the session_recordings disk faked. Recording is on unless a test says otherwise.

beforeEach(function () {
    config(['video.provider' => 'fake', 'video.recording.enabled' => true]);
    Storage::fake('session_recordings');
});

// A 1:1 adult online session that has ended, its call ended.
function srpb_session(): array
{
    $client = User::factory()->adult()->create();
    $counsellorUser = User::factory()->adult()->create();
    $therapy = Therapy::factory()->create([
        'addedby_type' => User::class, 'addedby_id' => $client->id,
        'counsellor_id' => Counsellor::factory()->create(['user_id' => $counsellorUser->id])->id,
        'anonymous' => false, 'public' => false,
    ]);
    $session = Session::factory()->create([
        'for_id' => $therapy->id, 'for_type' => Therapy::class, 'type' => 'ONLINE', 'status' => 'HELD', 'start_time' => now()->subHour(),
    ]);
    $call = VideoSession::create([
        'session_id' => $session->id, 'provider' => 'fake', 'provider_room_id' => "fake-session-{$session->id}", 'started_at' => now()->subHour(), 'ended_at' => now(),
    ]);

    return compact('client', 'counsellorUser', 'therapy', 'session', 'call');
}

// A recording of the session in $status, both people having agreed to it.
function srpb_recording(array $f, SessionRecordingStatusEnum $status, array $attributes = []): SessionRecording
{
    $recording = SessionRecording::create(array_merge([
        'video_session_id' => $f['call']->id, 'session_id' => $f['session']->id, 'requested_by_user_id' => $f['counsellorUser']->id,
        'status' => $status, 'provider' => 'fake', 'provider_instance_id' => (string) Str::uuid(), 'provider_recording_id' => 'fake-rec-'.Str::random(8),
        'duration_seconds' => 3000,
    ], $attributes));

    foreach ([$f['client'], $f['counsellorUser']] as $person) {
        SessionRecordingConsent::record($f['session'], $person, SessionRecordingConsentDecisionEnum::agree, $recording);
    }

    return $recording;
}

// An available recording with its file on the (faked) disk, due in 30 days.
function srpb_available(array $f, array $attributes = []): SessionRecording
{
    $path = "{$f['session']->id}/".Str::random(10).'.m4a';
    Storage::disk('session_recordings')->put($path, '0123456789abcdefghij');

    return srpb_recording($f, SessionRecordingStatusEnum::available, array_merge([
        'disk' => 'session_recordings', 'path' => $path, 'available_at' => now(), 'expires_at' => now()->addDays(30), 'provider_deleted_at' => now(),
    ], $attributes));
}

function srpb_admin(): User
{
    return User::factory()->adult()->has(Administrator::factory()->state(['type' => AdministratorTypeEnum::super->value]))->create();
}

// A complaint by the client about the counsellor, about $about (the session or the therapy).
function srpb_complaint(array $f, $about, ReportStatusEnum $status = ReportStatusEnum::open, bool $namesSomeone = true): Report
{
    $report = new Report(['description' => 'A complaint.', 'data' => $namesSomeone ? ['userId' => $f['counsellorUser']->id] : []]);
    $report->addedby()->associate($f['client']);
    $report->reportable()->associate($about);
    $report->save();
    $report->forceFill(['status' => $status->value])->save();

    return $report;
}

function srpb_playLink(User $as, SessionRecording $recording)
{
    return test()->actingAs($as)->postJson(route('recordings.play', ['recordingId' => $recording->id]));
}

function srpb_adminPlayLink(User $as, Report $report, SessionRecording $recording)
{
    return test()->actingAs($as)->postJson(route('admin.reports.recordings.play', ['report' => $report->id, 'recordingId' => $recording->id]));
}

function srpb_fake(): FakeRecordingProvider
{
    return app(FakeRecordingProvider::class);
}

function srpb_delete(array $f, User $as, ?int $sessionId = null)
{
    return test()->actingAs($as)->deleteJson(route('sessions.recordings.destroy', ['sessionId' => $sessionId ?? $f['session']->id]));
}

// --- Copy-in ----------------------------------------------------------------------------------------------------------

test('a stopped recording is copied in: saved, checked, available, due in retention_days, the provider copy deleted', function () {
    test()->freezeSecond();
    $f = srpb_session();
    $recording = srpb_recording($f, SessionRecordingStatusEnum::recording);

    StopSessionRecordingAction::new()->execute($recording);

    $recording->refresh();
    $original = file_get_contents(resource_path(FakeRecordingProvider::ARTIFACT));

    expect($recording->status)->toBe(SessionRecordingStatusEnum::available)
        ->and($recording->disk)->toBe('session_recordings')
        ->and($recording->path)->toStartWith("{$f['session']->id}/{$recording->id}-")
        ->and(Storage::disk('session_recordings')->get($recording->path))->toBe($original)
        ->and($recording->available_at->timestamp)->toBe(now()->timestamp)
        ->and($recording->expires_at->timestamp)->toBe(now()->addDays(30)->timestamp)
        ->and($recording->provider_ready_at)->not->toBeNull()
        ->and($recording->provider_deleted_at->timestamp)->toBe(now()->timestamp)
        ->and(srpb_fake()->deleted)->toBe([$recording->id]);
});

test('reaching processing queues the copy-in, once', function () {
    Queue::fake([CopyInSessionRecordingJob::class]);
    $f = srpb_session();
    $recording = srpb_recording($f, SessionRecordingStatusEnum::recording);

    StopSessionRecordingAction::new()->execute($recording);
    StopSessionRecordingAction::new()->execute($recording->fresh());

    Queue::assertPushedTimes(CopyInSessionRecordingJob::class, 1);
    Queue::assertPushed(CopyInSessionRecordingJob::class, fn ($job) => $job->sessionRecordingId === $recording->id && $job->uniqueId() === (string) $recording->id);
    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::processing);
});

test('the due date is the earlier of now + retention_days and one it already has', function (Closure $existing, Closure $expected) {
    test()->freezeSecond();
    $f = srpb_session();
    $recording = srpb_recording($f, SessionRecordingStatusEnum::processing, ['expires_at' => $existing()]);

    CopyInSessionRecordingAction::new()->execute($recording);

    expect($recording->fresh()->expires_at->timestamp)->toBe($expected()->timestamp);
})->with([
    'a shortened date (a deleted therapy kept for a complaint) stays' => [fn () => now()->addDays(7), fn () => now()->addDays(7)],
    'a later one is brought forward' => [fn () => now()->addDays(90), fn () => now()->addDays(30)],
    'none is set to now + retention_days' => [fn () => null, fn () => now()->addDays(30)],
]);

test('the copy-in waits while the provider is still finishing the file', function () {
    $f = srpb_session();
    $recording = srpb_recording($f, SessionRecordingStatusEnum::processing);
    srpb_fake()->scriptStatus($recording->provider_recording_id, RecordingStatusDTO::inProgress());

    expect(CopyInSessionRecordingAction::new()->execute($recording))->toBe(CopyInSessionRecordingAction::NOT_READY)
        ->and($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::processing)
        ->and($recording->fresh()->path)->toBeNull()
        ->and(Storage::disk('session_recordings')->allFiles())->toBe([]);
});

test('the copy-in re-checks the recording toggle when it runs: switched off, nothing is fetched', function () {
    $f = srpb_session();
    $recording = srpb_recording($f, SessionRecordingStatusEnum::processing);
    config(['video.recording.enabled' => false]);

    expect(CopyInSessionRecordingAction::new()->execute($recording))->toBe(CopyInSessionRecordingAction::SKIPPED)
        ->and($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::processing)
        ->and(Storage::disk('session_recordings')->allFiles())->toBe([])
        ->and(srpb_fake()->deleted)->toBe([]);
});

test('a recording deleted while it was being copied in leaves no file behind (the conditional update)', function (SessionRecordingDeletionReasonEnum $reason) {
    $f = srpb_session();
    $recording = srpb_recording($f, SessionRecordingStatusEnum::processing);
    // The artifact is fetched, and a withdrawal (or a delete) lands before the copy is recorded.
    app()->instance(FakeRecordingProvider::class, new class($reason) extends FakeRecordingProvider
    {
        public function __construct(private SessionRecordingDeletionReasonEnum $reason) {}

        public function artifact(SessionRecording $recording): RecordingArtifact
        {
            DeleteSessionRecordingAction::new()->execute($recording->fresh(), $this->reason);

            return parent::artifact($recording);
        }
    });

    expect(CopyInSessionRecordingAction::new()->execute($recording))->toBe(CopyInSessionRecordingAction::SKIPPED)
        ->and($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::deleted)
        ->and($recording->fresh()->path)->toBeNull()
        ->and(Storage::disk('session_recordings')->allFiles())->toBe([]);
})->with([
    'a withdrawal' => [SessionRecordingDeletionReasonEnum::consent_withdrawn],
    'a participant\'s delete' => [SessionRecordingDeletionReasonEnum::participant_request],
]);

test('a recording no longer processing, already copied or set to be deleted by an administrator is never copied', function (array $attributes) {
    $f = srpb_session();
    $recording = srpb_recording($f, $attributes['status'] ?? SessionRecordingStatusEnum::processing, $attributes);

    expect(CopyInSessionRecordingAction::new()->execute($recording))->toBe(CopyInSessionRecordingAction::SKIPPED)
        ->and(Storage::disk('session_recordings')->allFiles())->toBe([]);
})->with([
    'deleted' => [['status' => SessionRecordingStatusEnum::deleted, 'deleted_at' => now()]],
    'failed' => [['status' => SessionRecordingStatusEnum::failed]],
    'an administrator\'s delete pending' => [['admin_delete_requested_at' => now()]],
]);

test('a provider download is fetched to our disk and checked against its length', function () {
    $f = srpb_session();
    $recording = srpb_recording($f, SessionRecordingStatusEnum::processing);
    app()->instance(FakeRecordingProvider::class, new class extends FakeRecordingProvider
    {
        public function artifact(SessionRecording $recording): RecordingArtifact
        {
            return RecordingArtifact::download('https://provider.example/recording.m4a?sig=secret');
        }
    });
    config(['video.recording.download_hosts' => ['example']]);
    Http::fake(['provider.example/*' => Http::response('downloaded-audio', 200, ['Content-Length' => '16'])]);

    expect(CopyInSessionRecordingAction::new()->execute($recording))->toBe(CopyInSessionRecordingAction::COPIED)
        ->and(Storage::disk('session_recordings')->get($recording->fresh()->path))->toBe('downloaded-audio');
});

test('a failed download is reported without the link, and nothing is stored', function () {
    $f = srpb_session();
    $recording = srpb_recording($f, SessionRecordingStatusEnum::processing);
    app()->instance(FakeRecordingProvider::class, new class extends FakeRecordingProvider
    {
        public function artifact(SessionRecording $recording): RecordingArtifact
        {
            return RecordingArtifact::download('https://provider.example/recording.m4a?sig=secret');
        }
    });
    config(['video.recording.download_hosts' => ['provider.example']]);
    Http::fake(['provider.example/*' => Http::response('', 403)]);

    try {
        CopyInSessionRecordingAction::new()->execute($recording);
        $this->fail('The copy-in should have failed.');
    } catch (Throwable $exception) {
        expect($exception->getMessage())->not->toContain('secret')->not->toContain('provider.example');
    }

    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::processing)
        ->and(Storage::disk('session_recordings')->allFiles())->toBe([]);
});

test('the reconciler queues the copy-in again for a ready recording left at processing', function () {
    Queue::fake([CopyInSessionRecordingJob::class]);
    $f = srpb_session();
    $stuck = srpb_recording($f, SessionRecordingStatusEnum::processing, ['provider_ready_at' => now()->subHour()]);
    SessionRecording::query()->whereKey($stuck->id)->update(['updated_at' => now()->subHour()]);

    $counts = ReconcileSessionRecordingsAction::new()->execute();

    expect($counts['copyInQueued'])->toBe(1);
    Queue::assertPushed(CopyInSessionRecordingJob::class, fn ($job) => $job->sessionRecordingId === $stuck->id);
});

// --- Who may play -----------------------------------------------------------------------------------------------------

test('both people may play by default; a stranger, a guardian-less admin and anyone else get the same 404', function () {
    $f = srpb_session();
    $recording = srpb_available($f);

    srpb_playLink($f['client'], $recording)->assertOk()->assertJsonStructure(['url', 'expiresInSeconds']);
    srpb_playLink($f['counsellorUser'], $recording)->assertOk();

    foreach ([User::factory()->adult()->create(), srpb_admin()] as $other) {
        srpb_playLink($other, $recording)->assertNotFound()->assertJson(['message' => SessionRecordingUnavailableException::MESSAGE]);
    }
});

test('who may play follows video.recording.viewers', function (array $viewers, bool $client, bool $counsellor) {
    config(['video.recording.viewers' => $viewers]);
    $f = srpb_session();
    $recording = srpb_available($f);

    srpb_playLink($f['client'], $recording)->assertStatus($client ? 200 : 404);
    srpb_playLink($f['counsellorUser'], $recording)->assertStatus($counsellor ? 200 : 404);
})->with([
    'client only' => [['client'], true, false],
    'counsellor only' => [['counsellor'], false, true],
    'nobody' => [[], false, false],
]);

test('a counsellor assigned later, who wasn\'t in the recording, may not play it', function () {
    $f = srpb_session();
    $recording = srpb_available($f);
    $newCounsellor = User::factory()->adult()->create();
    $f['therapy']->update(['counsellor_id' => Counsellor::factory()->create(['user_id' => $newCounsellor->id])->id]);

    srpb_playLink($newCounsellor, $recording)->assertNotFound();
    // And the counsellor who was there is no longer the therapy's.
    srpb_playLink($f['counsellorUser'], $recording)->assertNotFound();
});

test('a recording set to be deleted, kept for a review, not yet available or deleted is refused to both people', function (array $attributes) {
    $f = srpb_session();
    $recording = srpb_available($f, $attributes);

    srpb_playLink($f['client'], $recording)->assertNotFound();
    srpb_playLink($f['counsellorUser'], $recording)->assertNotFound();
})->with([
    'withdrawal pending' => [['withdrawal_pending_at' => now()]],
    'kept after its therapy was deleted' => [['kept_after_therapy_deletion_at' => now()]],
    'an administrator\'s delete pending' => [['admin_delete_requested_at' => now(), 'admin_delete_requested_by' => 1]],
    'still processing' => [['status' => SessionRecordingStatusEnum::processing]],
    'no file' => [['path' => null]],
    'deleted' => [['status' => SessionRecordingStatusEnum::deleted, 'deleted_at' => now()]],
]);

test('with recording switched off, participants can\'t play (decision-log SCRUM-493)', function () {
    $f = srpb_session();
    $recording = srpb_available($f);
    config(['video.recording.enabled' => false]);

    srpb_playLink($f['client'], $recording)->assertNotFound();
});

// --- Administrators, only through the complaint review --------------------------------------------------------------

test('an administrator reviewing an open complaint plays the recording, and every play link is logged', function (string $about) {
    $f = srpb_session();
    $recording = srpb_available($f);
    $report = srpb_complaint($f, $f[$about]);
    $admin = srpb_admin();

    srpb_adminPlayLink($admin, $report, $recording)->assertOk();
    srpb_adminPlayLink($admin, $report, $recording)->assertOk();

    $reads = AdminContentAccess::query()->where('resource', AdminContentAccess::SESSION_RECORDING)->get();
    expect($reads)->toHaveCount(2)
        ->and($reads->first()->admin_user_id)->toBe($admin->id)
        ->and($reads->first()->subject_type)->toBe((new Session)->getMorphClass())
        ->and($reads->first()->subject_id)->toBe($f['session']->id);
})->with(['about the session' => ['session'], 'about the therapy' => ['therapy']]);

test('the administrator\'s way in is refused, and nothing logged, when it doesn\'t apply', function (Closure $setUp) {
    $f = srpb_session();
    $recording = srpb_available($f);
    [$admin, $report] = $setUp($f);

    srpb_adminPlayLink($admin, $report, $recording)->assertNotFound();
    expect(AdminContentAccess::query()->where('resource', AdminContentAccess::SESSION_RECORDING)->count())->toBe(0);
})->with([
    'the setting is off' => [function (array $f) {
        config(['video.recording.admin_via_complaint_review' => false]);

        return [srpb_admin(), srpb_complaint($f, $f['session'])];
    }],
    'the complaint is resolved' => [fn (array $f) => [srpb_admin(), srpb_complaint($f, $f['session'], ReportStatusEnum::resolved)]],
    'the complaint names nobody' => [fn (array $f) => [srpb_admin(), srpb_complaint($f, $f['session'], namesSomeone: false)]],
    'the complaint is about another session' => [fn (array $f) => [srpb_admin(), srpb_complaint(srpb_session(), srpb_session()['session'])]],
    'a participant using the admin route' => [function (array $f) {
        Administrator::factory()->create(['user_id' => $f['client']->id, 'type' => AdministratorTypeEnum::super->value]);

        return [$f['client']->fresh(), srpb_complaint($f, $f['session'])];
    }],
]);

test('the administrator\'s route is for administrators only', function () {
    $f = srpb_session();
    $recording = srpb_available($f);

    srpb_adminPlayLink(User::factory()->adult()->create(), srpb_complaint($f, $f['session']), $recording)->assertForbidden();
    srpb_adminPlayLink(srpb_admin(), srpb_complaint($f, $f['session']), srpb_available(srpb_session()))->assertNotFound();
    expect(AdminContentAccess::query()->count())->toBe(0);
});

test('an administrator can\'t play a recording another administrator asked to delete, even under a complaint', function () {
    $f = srpb_session();
    $recording = srpb_available($f, ['admin_delete_requested_at' => now(), 'admin_delete_requested_by' => 1]);

    srpb_adminPlayLink(srpb_admin(), srpb_complaint($f, $f['session']), $recording)->assertNotFound();
});

// The user's decision D1 (and review M1/R3 for participants only).
test('the complaint review may play what participants can\'t: a deferred withdrawal, past its due date, after a withdrawal', function (Closure $setUp) {
    $f = srpb_session();
    $recording = srpb_available($f);
    $setUp($f, $recording);

    srpb_adminPlayLink(srpb_admin(), srpb_complaint($f, $f['session']), $recording)->assertOk();
    srpb_playLink($f['client'], $recording)->assertNotFound();
    srpb_playLink($f['counsellorUser'], $recording)->assertNotFound();
})->with([
    'a deferred withdrawal' => [fn ($f, $recording) => $recording->update(['withdrawal_pending_at' => now()])],
    'past its due date' => [fn ($f, $recording) => $recording->update(['expires_at' => now()->subMinute()])],
    'someone withdrew in the session' => [fn ($f) => SessionRecordingConsent::record($f['session'], $f['counsellorUser'], SessionRecordingConsentDecisionEnum::withdraw)],
]);

test('an administrator who took part in the session can\'t review its recording', function (Closure $part) {
    $f = srpb_session();
    $recording = srpb_available($f);
    $admin = srpb_admin();
    $part($f, $admin, $recording);

    srpb_adminPlayLink($admin, srpb_complaint($f, $f['session']), $recording)->assertNotFound();
})->with([
    'a consent answer in the session' => [fn ($f, $admin) => SessionRecordingConsent::record($f['session'], $admin, SessionRecordingConsentDecisionEnum::withdraw)],
    'asked for one of its recordings' => [fn ($f, $admin) => srpb_recording($f, SessionRecordingStatusEnum::not_recorded, ['requested_by_user_id' => $admin->id])],
]);

test('a recording kept after its therapy was deleted plays only for an administrator reviewing the complaint', function () {
    $f = srpb_session();
    $recording = srpb_available($f, ['kept_after_therapy_deletion_at' => now()]);
    $report = srpb_complaint($f, $f['therapy']);
    $f['session']->delete();
    $f['therapy']->delete();

    srpb_adminPlayLink(srpb_admin(), $report, $recording)->assertOk();
    srpb_playLink($f['client'], $recording)->assertNotFound();
    srpb_playLink($f['counsellorUser'], $recording)->assertNotFound();
});

test('an administrator plays with recording switched off (a review needs the evidence)', function () {
    $f = srpb_session();
    $recording = srpb_available($f);
    config(['video.recording.enabled' => false]);

    srpb_adminPlayLink(srpb_admin(), srpb_complaint($f, $f['session']), $recording)->assertOk();
});

test('the report page lists the recordings the administrator may play', function () {
    $f = srpb_session();
    $recording = srpb_available($f);
    srpb_available($f, ['admin_delete_requested_at' => now(), 'admin_delete_requested_by' => 1]);
    $report = srpb_complaint($f, $f['session']);

    test()->actingAs(srpb_admin())->get(route('administrator.reports.show', ['report' => $report->id]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('reviewRecordings', 1)->where('reviewRecordings.0.id', $recording->id));
});

// --- The stream -------------------------------------------------------------------------------------------------------

test('the stream is inline, uncached, unsniffable audio with Range support', function () {
    $f = srpb_session();
    $recording = srpb_available($f);
    $url = srpb_playLink($f['client'], $recording)->json('url');

    $response = test()->actingAs($f['client'])->get($url)->assertOk();

    expect($response->streamedContent())->toBe('0123456789abcdefghij')
        ->and($response->headers->get('Content-Type'))->toBe('audio/mp4')
        ->and($response->headers->get('Content-Disposition'))->toStartWith('inline')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')->toContain('private')
        ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($response->headers->get('Accept-Ranges'))->toBe('bytes')
        ->and($response->headers->get('Content-Length'))->toBe('20');
});

test('a Range request gets just those bytes', function (string $range, string $contentRange, string $body) {
    $f = srpb_session();
    $recording = srpb_available($f);
    $url = srpb_playLink($f['client'], $recording)->json('url');

    $response = test()->actingAs($f['client'])->get($url, ['Range' => $range])->assertStatus(206);

    expect($response->streamedContent())->toBe($body)
        ->and($response->headers->get('Content-Range'))->toBe($contentRange)
        ->and($response->headers->get('Content-Length'))->toBe((string) strlen($body));
})->with([
    'a start and end' => ['bytes=0-3', 'bytes 0-3/20', '0123'],
    'from a point' => ['bytes=15-', 'bytes 15-19/20', 'fghij'],
    'the last bytes' => ['bytes=-4', 'bytes 16-19/20', 'ghij'],
    'an end past the file' => ['bytes=18-99', 'bytes 18-19/20', 'ij'],
]);

test('a range that can\'t be met is a 416; one we don\'t understand is ignored', function () {
    $f = srpb_session();
    $recording = srpb_available($f);
    $url = srpb_playLink($f['client'], $recording)->json('url');

    test()->actingAs($f['client'])->get($url, ['Range' => 'bytes=20-'])->assertStatus(416)->assertHeader('Content-Range', 'bytes */20');
    test()->actingAs($f['client'])->get($url, ['Range' => 'bytes=0-1,4-5'])->assertOk();
});

test('the play link lasts five minutes at most', function () {
    $f = srpb_session();
    $recording = srpb_available($f);
    $response = srpb_playLink($f['client'], $recording);
    $url = $response->json('url');
    parse_str(parse_url($url, PHP_URL_QUERY), $query);

    expect($response->json('expiresInSeconds'))->toBeLessThanOrEqual(300)
        ->and((int) $query['expires'])->toBeLessThanOrEqual(now()->addSeconds(300)->timestamp);

    test()->travel(301)->seconds();
    test()->actingAs($f['client'])->get($url)->assertForbidden();
});

test('a tampered link is refused', function (Closure $tamper) {
    $f = srpb_session();
    $recording = srpb_available($f);
    $other = srpb_available($f);
    $url = srpb_playLink($f['client'], $recording)->json('url');

    test()->actingAs($f['client'])->get($tamper($url, $recording, $other))->assertForbidden();
})->with([
    'another recording' => [fn (string $url, $recording, $other) => str_replace("/recordings/{$recording->id}/", "/recordings/{$other->id}/", $url)],
    'another viewer' => [fn (string $url) => preg_replace('/viewer=\d+/', 'viewer=999999', $url)],
    'a later expiry' => [fn (string $url) => preg_replace('/expires=\d+/', 'expires='.(time() + 86400), $url)],
    'no signature' => [fn (string $url) => preg_replace('/&?signature=[a-f0-9]+/', '', $url)],
]);

test('the link needs the person it was made for to be signed in', function () {
    $f = srpb_session();
    $recording = srpb_available($f);
    $url = srpb_playLink($f['client'], $recording)->json('url');

    // The counsellor may play it too, but not through the client's link.
    test()->actingAs($f['counsellorUser'])->get($url)->assertNotFound();
    auth()->logout();
    test()->get($url)->assertRedirect(route('login'));
});

test('access is checked again on every request, Range requests included', function (Closure $change) {
    $f = srpb_session();
    $recording = srpb_available($f);
    $url = srpb_playLink($f['client'], $recording)->json('url');
    test()->actingAs($f['client'])->get($url, ['Range' => 'bytes=0-1'])->assertStatus(206);

    $change($f, $recording);

    test()->actingAs($f['client'])->get($url, ['Range' => 'bytes=2-3'])->assertNotFound();
})->with([
    'the viewers setting changed' => [fn () => config(['video.recording.viewers' => ['counsellor']])],
    'set to be deleted' => [fn ($f, $recording) => $recording->update(['withdrawal_pending_at' => now()])],
    'deleted' => [fn ($f, $recording) => DeleteSessionRecordingAction::new()->execute($recording, SessionRecordingDeletionReasonEnum::participant_request)],
    'recording switched off' => [fn () => config(['video.recording.enabled' => false])],
]);

test('an administrator\'s link stops working once the complaint is closed', function () {
    $f = srpb_session();
    $recording = srpb_available($f);
    $report = srpb_complaint($f, $f['session']);
    $admin = srpb_admin();
    $url = srpb_adminPlayLink($admin, $report, $recording)->assertOk()->json('url');
    test()->actingAs($admin)->get($url)->assertOk();

    $report->forceFill(['status' => ReportStatusEnum::resolved->value])->save();

    test()->actingAs($admin)->get($url)->assertNotFound();
});

// --- The therapy page's list ----------------------------------------------------------------------------------------

test('the therapy page lists the recordings only to people allowed to play them', function () {
    config(['video.recording.viewers' => ['client']]);
    $f = srpb_session();
    $recording = srpb_available($f);
    srpb_available($f, ['withdrawal_pending_at' => now()]);

    test()->actingAs($f['client'])->get(route('therapies.get', ['therapyId' => $f['therapy']->id]))
        ->assertInertia(fn ($page) => $page->has('sessionRecordings', 1)
            ->where('sessionRecordings.0.id', $recording->id)
            ->where('sessionRecordings.0.sessionId', $f['session']->id)
            ->where('sessionRecordings.0.durationSeconds', 3000)
            ->where('sessionRecordings.0.deletesAt', $recording->expires_at->toIso8601String())
            ->where('sessionRecordings.0.canPlay', true));

    test()->actingAs($f['counsellorUser'])->get(route('therapies.get', ['therapyId' => $f['therapy']->id]))
        ->assertInertia(fn ($page) => $page->where('sessionRecordings', []));
});

// --- The retention sweep ----------------------------------------------------------------------------------------------

test('the sweep deletes recordings past their due date -- our copy and the provider\'s -- with recording off too', function () {
    $f = srpb_session();
    $expired = srpb_available($f, ['expires_at' => now()->subMinute(), 'provider_deleted_at' => null]);
    $current = srpb_available($f);
    config(['video.recording.enabled' => false]);

    $counts = SweepExpiredSessionRecordingsAction::new()->execute();

    expect($expired->fresh()->status)->toBe(SessionRecordingStatusEnum::deleted)
        ->and($expired->fresh()->deletion_reason)->toBe(SessionRecordingDeletionReasonEnum::retention_expired)
        ->and($expired->fresh()->provider_deleted_at)->not->toBeNull()
        ->and($current->fresh()->status)->toBe(SessionRecordingStatusEnum::available)
        ->and($counts['deleted'])->toBe(1);
    Storage::disk('session_recordings')->assertMissing($expired->path);
    Storage::disk('session_recordings')->assertExists($current->path);
});

test('the sweep skips a recording an open complaint holds, until the hold\'s cap', function () {
    config(['video.recording.complaint_hold_max_days' => 90]);
    $f = srpb_session();
    $held = srpb_available($f, ['expires_at' => now()->subDays(10)]);
    $pastCap = srpb_available($f, ['expires_at' => now()->subDays(91)]);
    srpb_complaint($f, $f['session']);
    Log::spy();

    $counts = SweepExpiredSessionRecordingsAction::new()->execute();

    expect($held->fresh()->status)->toBe(SessionRecordingStatusEnum::available)
        ->and($pastCap->fresh()->status)->toBe(SessionRecordingStatusEnum::deleted)
        ->and($counts['held'])->toBe(1);
    Log::shouldHaveReceived('notice')->withArgs(fn ($message, $context) => str_contains($message, 'the hold reached its limit') && $context['session_recording_id'] === $pastCap->id)->once();
});

test('once the complaint closes, a held recording past its due date goes on the next sweep', function () {
    $f = srpb_session();
    $held = srpb_available($f, ['expires_at' => now()->subDays(10)]);
    $report = srpb_complaint($f, $f['therapy']);
    SweepExpiredSessionRecordingsAction::new()->execute();
    expect($held->fresh()->status)->toBe(SessionRecordingStatusEnum::available);

    $report->forceFill(['status' => ReportStatusEnum::dismissed->value])->save();
    SweepExpiredSessionRecordingsAction::new()->execute();

    expect($held->fresh()->status)->toBe(SessionRecordingStatusEnum::deleted);
});

test('a recording with no due date is given created_at + retention_days, and goes when that has passed', function () {
    test()->freezeSecond();
    $f = srpb_session();
    $old = srpb_available($f, ['expires_at' => null]);
    SessionRecording::query()->whereKey($old->id)->update(['created_at' => now()->subDays(31)]);
    $recent = srpb_available($f, ['expires_at' => null]);
    $processing = srpb_recording($f, SessionRecordingStatusEnum::processing);

    $counts = SweepExpiredSessionRecordingsAction::new()->execute();

    expect($old->fresh()->status)->toBe(SessionRecordingStatusEnum::deleted)
        ->and($recent->fresh()->status)->toBe(SessionRecordingStatusEnum::available)
        ->and($recent->fresh()->expires_at->timestamp)->toBe($recent->created_at->copy()->addDays(30)->timestamp)
        ->and($processing->fresh()->expires_at)->not->toBeNull()
        ->and($counts['dueDatesSet'])->toBe(3);
});

test('a due date with a hold and no expiry is capped once it has one', function () {
    config(['video.recording.complaint_hold_max_days' => 10]);
    $f = srpb_session();
    $recording = srpb_available($f, ['expires_at' => null]);
    SessionRecording::query()->whereKey($recording->id)->update(['created_at' => now()->subDays(50)]);
    srpb_complaint($f, $f['session']);

    SweepExpiredSessionRecordingsAction::new()->execute();

    // Due 20 days ago, so past the 10-day cap: deleted despite the open complaint.
    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::deleted);
});

test('the sweep never moves a shortened due date', function () {
    $f = srpb_session();
    $kept = srpb_available($f, ['expires_at' => now()->addDays(3), 'kept_after_therapy_deletion_at' => now()]);

    SweepExpiredSessionRecordingsAction::new()->execute();

    expect($kept->fresh()->expires_at->toDateString())->toBe(now()->addDays(3)->toDateString())
        ->and($kept->fresh()->status)->toBe(SessionRecordingStatusEnum::available);
});

test('a deleted therapy\'s kept recording past its brought-forward date goes as therapy_deleted once nothing holds it', function () {
    $f = srpb_session();
    $kept = srpb_available($f, ['expires_at' => now()->subMinute(), 'kept_after_therapy_deletion_at' => now()->subDays(7)]);
    $f['therapy']->delete();

    SweepExpiredSessionRecordingsAction::new()->execute();

    expect($kept->fresh()->status)->toBe(SessionRecordingStatusEnum::deleted)
        ->and($kept->fresh()->deletion_reason)->toBe(SessionRecordingDeletionReasonEnum::therapy_deleted);
});

test('the sweep is scheduled hourly as recordings:sweep', function () {
    $event = collect(app(Schedule::class)->events())->first(fn ($event) => $event->description === 'sweep-session-recordings');

    expect($event)->not->toBeNull()
        ->and($event->command)->toContain('recordings:sweep')
        ->and($event->expression)->toBe('0 * * * *')
        ->and($event->onOneServer)->toBeTrue();

    test()->artisan('recordings:sweep')->assertSuccessful();
});

// --- A participant's delete -------------------------------------------------------------------------------------------

test('either person deletes the session\'s recording: deleted at once, recorded as their withdrawal, with recording off', function (string $who) {
    $f = srpb_session();
    $recording = srpb_available($f);
    config(['video.recording.enabled' => false]);
    $consents = SessionRecordingConsent::query()->count();

    srpb_delete($f, $f[$who])->assertOk();

    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::deleted)
        ->and($recording->fresh()->deletion_reason)->toBe(SessionRecordingDeletionReasonEnum::participant_request)
        ->and(SessionRecordingConsent::currentFor($f['session']->id, $f[$who]->id)->decision)->toBe(SessionRecordingConsentDecisionEnum::withdraw)
        // Consents are append-only: one more row, none gone.
        ->and(SessionRecordingConsent::query()->count())->toBe($consents + 1)
        ->and(SessionRecordingConsent::sessionHasWithdrawal($f['session']->id))->toBeTrue();
    Storage::disk('session_recordings')->assertMissing($recording->path);
})->with(['the client' => ['client'], 'the counsellor' => ['counsellorUser']]);

test('under an open complaint the client\'s delete is at once, the counsellor\'s deferred', function () {
    $f = srpb_session();
    $recording = srpb_available($f);
    srpb_complaint($f, $f['session']);

    srpb_delete($f, $f['counsellorUser'])->assertOk();

    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::available)
        ->and($recording->fresh()->withdrawal_pending_at)->not->toBeNull();
    // Set to be deleted: nobody plays it any more.
    srpb_playLink($f['client'], $recording)->assertNotFound();
    srpb_playLink($f['counsellorUser'], $recording)->assertNotFound();

    srpb_delete($f, $f['client'])->assertOk();

    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::deleted)
        ->and($recording->fresh()->deletion_reason)->toBe(SessionRecordingDeletionReasonEnum::participant_request);
});

test('a deleted therapy\'s recording can still be deleted by its people', function () {
    $f = srpb_session();
    $recording = srpb_available($f, ['kept_after_therapy_deletion_at' => now()]);
    $f['session']->delete();
    $f['therapy']->delete();

    srpb_delete($f, $f['client'])->assertOk();

    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::deleted);
});

test('nobody else can delete a session\'s recording', function (Closure $who) {
    $f = srpb_session();
    $recording = srpb_available($f);

    srpb_delete($f, $who($f))->assertStatus(422);
    srpb_delete($f, $f['client'], 999999)->assertStatus(422);

    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::available);
})->with([
    'a stranger' => [fn () => User::factory()->adult()->create()],
    'an administrator' => [fn () => srpb_admin()],
]);

// --- Account erasure -------------------------------------------------------------------------------------------------

test('closing an account deletes every recording the person was in -- for the other person too', function (string $who) {
    $f = srpb_session();
    $recording = srpb_available($f);
    $consents = SessionRecordingConsent::query()->count();

    $f[$who]->delete();

    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::deleted)
        ->and($recording->fresh()->deletion_reason)->toBe(SessionRecordingDeletionReasonEnum::account_erased)
        ->and(SessionRecordingConsent::query()->count())->toBe($consents + 1);
    Storage::disk('session_recordings')->assertMissing($recording->path);
    $other = $who === 'client' ? $f['counsellorUser'] : $f['client'];
    srpb_playLink($other, $recording)->assertNotFound();
})->with(['the client' => ['client'], 'the counsellor' => ['counsellorUser']]);

test('closing one\'s own account from the profile deletes their recordings', function () {
    $f = srpb_session();
    $recording = srpb_available($f);
    $f['client']->forceFill(['password' => bcrypt('secret-password')])->save();

    test()->actingAs($f['client'])->delete(route('profile.destroy'), ['password' => 'secret-password'])->assertRedirect('/');

    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::deleted);
});

test('a counsellor\'s erasure under an open complaint is deferred, as their withdrawal would be', function () {
    $f = srpb_session();
    $recording = srpb_available($f);
    srpb_complaint($f, $f['therapy']);

    $f['counsellorUser']->delete();

    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::available)
        ->and($recording->fresh()->withdrawal_pending_at)->not->toBeNull();
});

test('anonymising a closed account deletes recordings left from before', function () {
    $f = srpb_session();
    $recording = srpb_available($f);
    // Closed without the model events (as an account closed before SCRUM-493 was).
    User::query()->whereKey($f['client']->id)->update(['deleted_at' => now()]);

    AnonymiseClosedAccountAction::new()->execute(User::withTrashed()->find($f['client']->id));

    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::deleted)
        ->and($recording->fresh()->deletion_reason)->toBe(SessionRecordingDeletionReasonEnum::account_erased);
});

// --- What we hold about you -------------------------------------------------------------------------------------------

test('"What we hold about you" counts the recordings the person was in, with their deletion dates', function () {
    $f = srpb_session();
    $available = srpb_available($f);
    $processing = srpb_recording($f, SessionRecordingStatusEnum::processing);
    srpb_recording($f, SessionRecordingStatusEnum::deleted, ['deleted_at' => now()]);
    srpb_recording($f, SessionRecordingStatusEnum::not_recorded);

    foreach (['client', 'counsellorUser'] as $who) {
        $data = GetYourDataAction::new()->execute($f[$who])['recordings'];
        $items = collect($data['items'])->keyBy('id');

        expect($data['count'])->toBe(2)
            ->and($items[$available->id])->toBe([
                'id' => $available->id, 'sessionId' => $f['session']->id, 'recordedAt' => $available->created_at->toIso8601String(),
                'durationSeconds' => 3000, 'deletesAt' => $available->expires_at->toIso8601String(), 'state' => 'available', 'canPlay' => true,
            ])
            ->and($items[$processing->id]['state'])->toBe('preparing')
            ->and($items[$processing->id]['canPlay'])->toBeFalse();
    }

    expect(GetYourDataAction::new()->execute(User::factory()->adult()->create())['recordings'])->toBe(['count' => 0, 'items' => []]);
});

// The user's decision D3.
test('a recording a deferred withdrawal set to be deleted is listed only for the person who withdrew', function () {
    $f = srpb_session();
    $recording = srpb_available($f);
    srpb_complaint($f, $f['session']);

    srpb_delete($f, $f['counsellorUser'])->assertOk();

    $counsellor = GetYourDataAction::new()->execute($f['counsellorUser'])['recordings'];
    expect($recording->fresh()->withdrawal_pending_at)->not->toBeNull()
        ->and($counsellor['count'])->toBe(1)
        ->and($counsellor['items'][0]['state'])->toBe('set_to_delete')
        ->and($counsellor['items'][0]['deletesAt'])->toBeNull()
        ->and($counsellor['items'][0]['canPlay'])->toBeFalse()
        ->and(GetYourDataAction::new()->execute($f['client'])['recordings'])->toBe(['count' => 0, 'items' => []]);
});

// Browser QA: until the queued delete runs, a withdrawn session's recording shows as set to be deleted, not as still there.
test('a recording whose session was withdrawn from shows as set to be deleted until the queued delete runs', function () {
    $f = srpb_session();
    $recording = srpb_available($f);
    Queue::fake();

    srpb_delete($f, $f['client'])->assertOk();

    $client = GetYourDataAction::new()->execute($f['client'])['recordings'];
    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::available)
        ->and($client['count'])->toBe(1)
        ->and($client['items'][0]['state'])->toBe('set_to_delete')
        ->and($client['items'][0]['deletesAt'])->toBeNull()
        ->and($client['items'][0]['canPlay'])->toBeFalse();
});

test('a recording kept after its therapy was deleted is listed only for the person who deleted it', function () {
    $f = srpb_session();
    $kept = srpb_available($f);
    srpb_complaint($f, $f['session']);

    test()->actingAs($f['client'])->delete(route('therapies.delete', ['therapyId' => $f['therapy']->id]));

    $client = GetYourDataAction::new()->execute($f['client'])['recordings'];
    expect($kept->fresh()->kept_after_therapy_deletion_at)->not->toBeNull()
        ->and($kept->fresh()->therapy_deleted_by)->toBe($f['client']->id)
        ->and($client['count'])->toBe(1)
        ->and($client['items'][0]['id'])->toBe($kept->id)
        ->and($client['items'][0]['state'])->toBe('set_to_delete')
        ->and($client['items'][0]['canPlay'])->toBeFalse()
        ->and(GetYourDataAction::new()->execute($f['counsellorUser'])['recordings']['count'])->toBe(0);
});

test('a recording kept after an administrator deleted the therapy is listed for nobody', function () {
    $f = srpb_session();
    $kept = srpb_available($f);
    srpb_complaint($f, $f['session']);

    test()->actingAs(srpb_admin())->delete(route('therapies.delete', ['therapyId' => $f['therapy']->id]));

    expect($kept->fresh()->kept_after_therapy_deletion_at)->not->toBeNull()
        ->and($kept->fresh()->therapy_deleted_by)->toBeNull()
        ->and(GetYourDataAction::new()->execute($f['client'])['recordings']['count'])->toBe(0)
        ->and(GetYourDataAction::new()->execute($f['counsellorUser'])['recordings']['count'])->toBe(0);
});

test('the recordings list takes the same number of queries however many there are', function () {
    $one = srpb_session();
    srpb_available($one);
    $three = srpb_session();
    srpb_available($three);
    srpb_available($three);
    srpb_recording($three, SessionRecordingStatusEnum::processing);

    $count = function (User $user) {
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(ListSessionRecordingsAction::class)->forPerson($user);
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    };

    expect($count($one['client']))->toBe($count($three['client']));
});

test('the copy of their data carries the same recordings summary', function () {
    $f = srpb_session();
    srpb_available($f);

    $json = json_decode(implode('', iterator_to_array(ExportYourDataAction::new()->execute($f['client']), false)), true);

    expect($json['summary']['recordings']['count'])->toBe(1);
});

test('the play check gives the same answer as the list', function () {
    $f = srpb_session();
    $recording = srpb_available($f);

    expect(EnsureUserCanPlaySessionRecordingAction::new()->allows($f['client'], $recording))->toBeTrue()
        ->and(EnsureUserCanPlaySessionRecordingAction::new()->allows(User::factory()->adult()->create(), $recording))->toBeFalse();
});

// --- SCRUM-493 review fixes -------------------------------------------------------------------------------------------

function srpb_suspend(User $user, string $scope, array $f): void
{
    Suspension::create(['user_id' => $user->id, 'report_id' => srpb_complaint($f, $f['session'], ReportStatusEnum::resolved)->id, 'scope' => $scope, 'starts_at' => now(), 'public_reason' => 'For the test.']);
}

// R1
test('deleting a recording removes every copy-in file under its prefix, and nothing else', function () {
    $f = srpb_session();
    $recording = srpb_available($f);
    $disk = Storage::disk('session_recordings');
    $orphan = "{$f['session']->id}/{$recording->id}-leftover.m4a";
    $neighbour = "{$f['session']->id}/".($recording->id + 1000).'-other.m4a';
    $disk->put($orphan, 'x');
    $disk->put($neighbour, 'y');

    DeleteSessionRecordingAction::new()->execute($recording, SessionRecordingDeletionReasonEnum::participant_request);

    $disk->assertMissing($recording->path);
    $disk->assertMissing($orphan);
    $disk->assertExists($neighbour);
});

// R1/R2
test('the sweep deletes files a deleted recording left behind, and re-runs a delete whose file stayed', function () {
    $f = srpb_session();
    $disk = Storage::disk('session_recordings');
    $recent = srpb_recording($f, SessionRecordingStatusEnum::deleted, ['deleted_at' => now()->subHour(), 'deletion_reason' => SessionRecordingDeletionReasonEnum::participant_request, 'provider_deleted_at' => now()]);
    $late = "{$f['session']->id}/{$recent->id}-written-after.m4a";
    $disk->put($late, 'x');
    $stuck = srpb_recording($f, SessionRecordingStatusEnum::deleted, [
        'deleted_at' => now()->subDays(3), 'deletion_reason' => SessionRecordingDeletionReasonEnum::retention_expired,
        'disk' => 'session_recordings', 'path' => "{$f['session']->id}/stuck.m4a", 'provider_deleted_at' => now(),
    ]);
    $disk->put($stuck->path, 'y');

    $counts = SweepExpiredSessionRecordingsAction::new()->execute();

    $disk->assertMissing($late);
    $disk->assertMissing("{$f['session']->id}/stuck.m4a");
    expect($stuck->fresh()->path)->toBeNull()
        ->and($stuck->fresh()->deletion_reason)->toBe(SessionRecordingDeletionReasonEnum::retention_expired)
        ->and($counts['filesCleaned'])->toBe(1);
});

test('stale temporary downloads are pruned; recent ones are left', function () {
    $dir = CopyInSessionRecordingAction::tempDir();
    @mkdir($dir, 0770, true);
    file_put_contents($old = "{$dir}/tt-recording-old".Str::random(6), 'x');
    touch($old, time() - 7200);
    file_put_contents($new = "{$dir}/tt-recording-new".Str::random(6), 'x');

    try {
        expect(CopyInSessionRecordingAction::pruneTempFiles())->toBeGreaterThanOrEqual(1)
            ->and(file_exists($old))->toBeFalse()
            ->and(file_exists($new))->toBeTrue();
    } finally {
        @unlink($new);
    }
});

// R3
test('once anyone withdraws in the session, neither person can play its recordings', function () {
    Queue::fake([DeleteWithdrawnSessionRecordingsJob::class]);
    $f = srpb_session();
    $recording = srpb_available($f);

    test()->actingAs($f['client'])->postJson(route('sessions.video.recording.withdraw', ['sessionId' => $f['session']->id]))->assertOk();

    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::available);
    srpb_playLink($f['client'], $recording)->assertNotFound();
    srpb_playLink($f['counsellorUser'], $recording)->assertNotFound();
    test()->actingAs($f['client'])->get(route('therapies.get', ['therapyId' => $f['therapy']->id]))
        ->assertInertia(fn ($page) => $page->where('sessionRecordings', []));
});

// M1
test('a recording past its due date is neither playable nor listed on the therapy page, even while held', function () {
    $f = srpb_session();
    $recording = srpb_available($f, ['expires_at' => now()->subMinute()]);
    srpb_complaint($f, $f['session']);

    srpb_playLink($f['client'], $recording)->assertNotFound();
    test()->actingAs($f['client'])->get(route('therapies.get', ['therapyId' => $f['therapy']->id]))
        ->assertInertia(fn ($page) => $page->where('sessionRecordings', []));
});

// M4
test('a counsellor suspended as a counsellor can\'t play', function () {
    $f = srpb_session();
    $recording = srpb_available($f);
    srpb_suspend($f['counsellorUser'], 'counsellor', $f);

    srpb_playLink($f['counsellorUser'], $recording)->assertNotFound();
    srpb_playLink($f['client'], $recording)->assertOk();
});

// L2
test('a download link that isn\'t https to an allowed host is refused before anything is fetched', function (string $url) {
    $f = srpb_session();
    $recording = srpb_recording($f, SessionRecordingStatusEnum::processing);
    app()->instance(FakeRecordingProvider::class, new class($url) extends FakeRecordingProvider
    {
        public function __construct(private string $url) {}

        public function artifact(SessionRecording $recording): RecordingArtifact
        {
            return RecordingArtifact::download($this->url);
        }
    });
    Http::fake();

    expect(fn () => CopyInSessionRecordingAction::new()->execute($recording))->toThrow(RecordingProviderException::class);
    Http::assertNothingSent();
    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::processing);
})->with([
    'plain http' => ['http://recordings.daily.co/file.m4a'],
    'another host' => ['https://evil.example/file.m4a'],
    'a look-alike host' => ['https://notdaily.co/file.m4a'],
]);

// R4
test('the therapy page list takes the same number of queries however many recordings there are', function () {
    $one = srpb_session();
    srpb_available($one);
    $three = srpb_session();
    srpb_available($three);
    srpb_available($three);
    srpb_available($three);

    $count = function (array $f) {
        $therapy = $f['therapy']->fresh();
        $user = $f['client']->fresh();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $items = ListSessionRecordingsAction::new()->forTherapy($therapy, $user);
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return [$queries, count($items)];
    };

    [$a, $itemsA] = $count($one);
    [$b, $itemsB] = $count($three);

    expect($itemsA)->toBe(1)->and($itemsB)->toBe(3)->and($a)->toBe($b);
});

// R5
test('the copy-in runs on its own recordings connection and queue', function () {
    Queue::fake([CopyInSessionRecordingJob::class]);
    $f = srpb_session();
    StopSessionRecordingAction::new()->execute(srpb_recording($f, SessionRecordingStatusEnum::recording));

    Queue::assertPushed(CopyInSessionRecordingJob::class, fn ($job) => $job->connection === 'recordings' && $job->queue === 'recordings' && $job->timeout === 600 && $job->uniqueFor === 1800);
});

test('the reconciler gives up on a copy-in after repeated re-queues and fails the recording', function () {
    Queue::fake([CopyInSessionRecordingJob::class]);
    Log::spy();
    $f = srpb_session();
    $stuck = srpb_recording($f, SessionRecordingStatusEnum::processing, ['provider_ready_at' => now()->subHour(), 'provider_deleted_at' => now()]);
    $age = fn () => SessionRecording::query()->whereKey($stuck->id)->update(['updated_at' => now()->subHour()]);

    foreach (range(1, ReconcileSessionRecordingsAction::COPY_IN_REQUEUES_BEFORE_FAILED) as $run) {
        $age();
        expect(ReconcileSessionRecordingsAction::new()->execute()['copyInQueued'])->toBe(1);
    }
    $age();
    $last = ReconcileSessionRecordingsAction::new()->execute();

    expect($last['copyInGaveUp'])->toBe(1)
        ->and($last['copyInQueued'])->toBe(0)
        ->and($stuck->fresh()->status)->toBe(SessionRecordingStatusEnum::failed);
    Log::shouldHaveReceived('error')->withArgs(fn ($message) => str_contains($message, 'could not be copied in after repeated attempts'))->once();
});

// R6
test('a copy-in that lands after the delete has read the row leaves no file behind', function () {
    $f = srpb_session();
    $recording = srpb_recording($f, SessionRecordingStatusEnum::processing);
    $armed = true;
    $copyIn = null;
    // The copy-in runs right after the delete's first read of the row -- the delete holds a stale "no path" row.
    DB::listen(function ($query) use (&$armed, &$copyIn, $recording) {
        if ($armed && str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, 'session_recordings')) {
            $armed = false;
            $copyIn = CopyInSessionRecordingAction::new()->execute(SessionRecording::query()->find($recording->id));
        }
    });

    DeleteSessionRecordingAction::new()->execute($recording, SessionRecordingDeletionReasonEnum::consent_withdrawn);

    expect($copyIn)->toBe(CopyInSessionRecordingAction::COPIED)
        ->and($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::deleted)
        ->and($recording->fresh()->path)->toBeNull()
        ->and(Storage::disk('session_recordings')->allFiles())->toBe([]);
});

// R10
test('the due date counts from when the recording was made, in the copy-in as in the sweep', function () {
    test()->freezeSecond();
    $f = srpb_session();
    $recording = srpb_recording($f, SessionRecordingStatusEnum::processing);
    SessionRecording::query()->whereKey($recording->id)->update(['created_at' => now()->subDays(5)]);

    CopyInSessionRecordingAction::new()->execute($recording);

    expect($recording->fresh()->expires_at->timestamp)->toBe(now()->subDays(5)->addDays(30)->timestamp);
});

// R14
test('a reversed range is ignored: the whole file', function () {
    $f = srpb_session();
    $recording = srpb_available($f);
    $url = srpb_playLink($f['client'], $recording)->json('url');

    $response = test()->actingAs($f['client'])->get($url, ['Range' => 'bytes=9-3'])->assertOk();

    expect($response->streamedContent())->toBe('0123456789abcdefghij');
});

// R17
test('deleting when there is nothing left to delete writes no withdrawal', function () {
    $f = srpb_session();
    srpb_recording($f, SessionRecordingStatusEnum::deleted, ['deleted_at' => now()]);
    $consents = SessionRecordingConsent::query()->count();

    srpb_delete($f, $f['client'])->assertOk();

    expect(SessionRecordingConsent::query()->count())->toBe($consents)
        ->and(SessionRecordingConsent::sessionHasWithdrawal($f['session']->id))->toBeFalse();
});

// D2
test('a suspended account can delete and withdraw recordings, and sees them on the suspended page, but can\'t play', function () {
    $f = srpb_session();
    $recording = srpb_available($f);
    srpb_suspend($f['client'], 'account', $f);

    test()->actingAs($f['client'])->get(route('suspended.show'))
        ->assertInertia(fn ($page) => $page->has('recordings', 1)->where('recordings.0.id', $recording->id)->where('recordings.0.canPlay', false));
    test()->actingAs($f['client'])->postJson(route('recordings.play', ['recordingId' => $recording->id]))->assertForbidden();
    test()->actingAs($f['client'])->get(route('profile.your-data'))->assertRedirect(route('suspended.show'));

    srpb_delete($f, $f['client'])->assertOk();

    // D4: a suspended person's delete is deferred until nothing holds the recording -- with no complaint open, the
    // reconciler's next run deletes it.
    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::available)
        ->and($recording->fresh()->withdrawal_pending_at)->not->toBeNull();

    ReconcileSessionRecordingsAction::new()->execute();

    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::deleted);
});

test('a suspended account can withdraw from a recording', function () {
    Queue::fake([DeleteWithdrawnSessionRecordingsJob::class]);
    $f = srpb_session();
    srpb_available($f);
    srpb_suspend($f['counsellorUser'], 'account', $f);

    test()->actingAs($f['counsellorUser'])->postJson(route('sessions.video.recording.withdraw', ['sessionId' => $f['session']->id]))->assertOk();

    expect(SessionRecordingConsent::sessionHasWithdrawal($f['session']->id))->toBeTrue();
});

// --- SCRUM-493 second review round ------------------------------------------------------------------------------------

// An open complaint by the counsellor about the client (the client is the reported person).
function srpb_complaintAboutClient(array $f, $about): Report
{
    $report = new Report(['description' => 'A complaint.', 'data' => ['userId' => $f['client']->id]]);
    $report->addedby()->associate($f['counsellorUser']);
    $report->reportable()->associate($about);
    $report->save();

    return $report;
}

// D4
test('the client\'s delete is deferred when they are the person an open complaint names', function (string $about) {
    $f = srpb_session();
    $recording = srpb_available($f);
    srpb_complaintAboutClient($f, $f[$about]);

    srpb_delete($f, $f['client'])->assertOk();

    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::available)
        ->and($recording->fresh()->withdrawal_pending_at)->not->toBeNull();
    // Still held: the reconciler leaves it.
    ReconcileSessionRecordingsAction::new()->execute();
    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::available);
})->with(['about the session' => ['session'], 'about the therapy' => ['therapy']]);

test('a suspended client\'s delete is deferred too, and goes once nothing holds it', function () {
    $f = srpb_session();
    $recording = srpb_available($f);
    srpb_suspend($f['client'], 'account', $f);
    $report = srpb_complaint($f, $f['session']);

    srpb_delete($f, $f['client'])->assertOk();

    expect($recording->fresh()->withdrawal_pending_at)->not->toBeNull();
    ReconcileSessionRecordingsAction::new()->execute();
    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::available);

    $report->forceFill(['status' => ReportStatusEnum::resolved->value])->save();
    ReconcileSessionRecordingsAction::new()->execute();

    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::deleted)
        ->and($recording->fresh()->deletion_reason)->toBe(SessionRecordingDeletionReasonEnum::consent_withdrawn);
});

test('the hold\'s cap still ends a deferral', function () {
    config(['video.recording.complaint_hold_max_days' => 10]);
    $f = srpb_session();
    $recording = srpb_available($f);
    srpb_complaintAboutClient($f, $f['session']);
    srpb_delete($f, $f['client'])->assertOk();
    $recording->forceFill(['withdrawal_pending_at' => now()->subDays(11)])->save();

    ReconcileSessionRecordingsAction::new()->execute();

    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::deleted);
});

test('a reported client\'s account erasure is deferred the same way', function () {
    $f = srpb_session();
    $recording = srpb_available($f);
    srpb_complaintAboutClient($f, $f['therapy']);

    $f['client']->delete();

    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::available)
        ->and($recording->fresh()->withdrawal_pending_at)->not->toBeNull();
});

test('a client complained about under someone else\'s name still deletes at once (D4 is about the named person)', function () {
    $f = srpb_session();
    $recording = srpb_available($f);
    srpb_complaint($f, $f['session']);

    srpb_delete($f, $f['client'])->assertOk();

    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::deleted);
});

// N1
test('a copy-in given up leaves no file of ours', function () {
    Queue::fake([CopyInSessionRecordingJob::class]);
    $f = srpb_session();
    $stuck = srpb_recording($f, SessionRecordingStatusEnum::processing, ['provider_ready_at' => now()->subHour(), 'provider_deleted_at' => now()]);
    $partial = "{$f['session']->id}/{$stuck->id}-partial.m4a";
    Storage::disk('session_recordings')->put($partial, 'x');

    foreach (range(1, ReconcileSessionRecordingsAction::COPY_IN_REQUEUES_BEFORE_FAILED + 1) as $run) {
        SessionRecording::query()->whereKey($stuck->id)->update(['updated_at' => now()->subHour()]);
        ReconcileSessionRecordingsAction::new()->execute();
    }

    expect($stuck->fresh()->status)->toBe(SessionRecordingStatusEnum::failed);
    Storage::disk('session_recordings')->assertMissing($partial);
});

test('a processing recording the provider failed leaves no file of ours', function () {
    Queue::fake([CopyInSessionRecordingJob::class]);
    $f = srpb_session();
    $recording = srpb_recording($f, SessionRecordingStatusEnum::processing);
    SessionRecording::query()->whereKey($recording->id)->update(['updated_at' => now()->subHour()]);
    srpb_fake()->scriptStatus($recording->provider_recording_id, RecordingStatusDTO::failed());
    $partial = "{$f['session']->id}/{$recording->id}-partial.m4a";
    Storage::disk('session_recordings')->put($partial, 'x');

    ReconcileSessionRecordingsAction::new()->execute();

    expect($recording->fresh()->status)->toBe(SessionRecordingStatusEnum::failed);
    Storage::disk('session_recordings')->assertMissing($partial);
});

test('the sweep prefix-cleans recently failed recordings, and leaves old ones alone', function () {
    $f = srpb_session();
    $recent = srpb_recording($f, SessionRecordingStatusEnum::failed, ['provider_deleted_at' => now()]);
    $old = srpb_recording($f, SessionRecordingStatusEnum::failed, ['provider_deleted_at' => now()]);
    SessionRecording::query()->whereKey($old->id)->update(['updated_at' => now()->subDays(3)]);
    $disk = Storage::disk('session_recordings');
    $disk->put($recentFile = "{$f['session']->id}/{$recent->id}-left.m4a", 'x');
    $disk->put($oldFile = "{$f['session']->id}/{$old->id}-left.m4a", 'x');

    SweepExpiredSessionRecordingsAction::new()->execute();

    $disk->assertMissing($recentFile);
    $disk->assertExists($oldFile);
    expect($recent->fresh()->status)->toBe(SessionRecordingStatusEnum::failed);
});

// N4
test('the sweep\'s re-run over deleted rows leaves the provider\'s copy to the reconciler', function () {
    $f = srpb_session();
    $deleted = srpb_recording($f, SessionRecordingStatusEnum::deleted, ['deleted_at' => now()->subHour(), 'deletion_reason' => SessionRecordingDeletionReasonEnum::participant_request]);

    SweepExpiredSessionRecordingsAction::new()->execute();

    expect(srpb_fake()->deleted)->toBe([])
        ->and($deleted->fresh()->provider_deleted_at)->toBeNull();
});

// N2, M1/M2, L1
test('downloads default to Daily\'s own domain, go to private storage, and stop at 300 MB', function () {
    $config = (require base_path('config/video.php'))['recording'];

    expect($config['download_hosts'])->toBe(['daily.co'])
        ->and(CopyInSessionRecordingAction::tempDir())->toBe(storage_path('app/private/tmp/recording-downloads'))
        ->and(CopyInSessionRecordingAction::MAX_BYTES)->toBe(300 * 1024 * 1024);
});
