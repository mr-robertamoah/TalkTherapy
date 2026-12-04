<?php

use App\Actions\Recording\EnsureRecordingIsAllowedForSessionAction;
use App\Enums\SessionRecordingConsentDecisionEnum;
use App\Enums\SessionRecordingStatusEnum;
use App\Exceptions\RecordingNotAllowedException;
use App\Exceptions\VideoException;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\Session;
use App\Models\SessionRecording;
use App\Models\SessionRecordingConsent;
use App\Models\Therapy;
use App\Models\User;
use App\Models\VideoConsent;
use App\Models\VideoSession;
use App\Support\RetentionPeriods;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

// SCRUM-489 (TT-3.4b): the recording data model, the eligibility gate and the recording config.

beforeEach(function () {
    config(['video.provider' => 'fake', 'video.recording.enabled' => true]);
});

function srecSession(array $therapyOverrides = [], array $sessionOverrides = [], ?User $client = null, ?User $counsellorUser = null): Session
{
    $client ??= User::factory()->adult()->create();
    $counsellorUser ??= User::factory()->adult()->create();
    $counsellor = Counsellor::factory()->create(['user_id' => $counsellorUser->id]);
    $therapy = Therapy::factory()->create(array_merge([
        'addedby_type' => User::class,
        'addedby_id' => $client->id,
        'counsellor_id' => $counsellor->id,
        'anonymous' => false,
        'public' => false,
    ], $therapyOverrides));

    return Session::factory()->create(array_merge([
        'for_id' => $therapy->id,
        'for_type' => Therapy::class,
        'type' => 'ONLINE',
        'status' => 'IN_SESSION',
        'start_time' => now(),
    ], $sessionOverrides));
}

function srecCounsellorOf(Session $session): User
{
    return $session->for->counsellor->user;
}

function srecVideoSession(Session $session): VideoSession
{
    return VideoSession::create(['session_id' => $session->id, 'provider' => 'fake', 'started_at' => now()]);
}

function srecRecording(VideoSession $videoSession, SessionRecordingStatusEnum $status): SessionRecording
{
    return SessionRecording::create([
        'video_session_id' => $videoSession->id,
        'session_id' => $videoSession->session_id,
        'requested_by_user_id' => srecCounsellorOf($videoSession->session)->id,
        'status' => $status,
        'provider' => 'fake',
    ]);
}

function srecConsent(Session $session, User $user, SessionRecordingConsentDecisionEnum $decision, array $overrides = []): SessionRecordingConsent
{
    return SessionRecordingConsent::create(array_merge([
        'session_id' => $session->id,
        'user_id' => $user->id,
        'decision' => $decision,
        'wording_version' => config('video.recording.consent_wording_version'),
    ], $overrides));
}

function srecAllow(Session $session, User $user): void
{
    EnsureRecordingIsAllowedForSessionAction::new()->execute($session->fresh(), $user);
}

// --- The eligibility gate --------------------------------------------------------------------------------------------

test('a 1:1 adult online session in progress can be recorded, asked by either person', function () {
    $session = srecSession();

    expect(fn () => srecAllow($session, srecCounsellorOf($session)))->not->toThrow(VideoException::class)
        ->and(fn () => srecAllow($session, $session->for->addedby))->not->toThrow(VideoException::class);
});

test('daily is a recording provider too', function () {
    config(['video.provider' => 'daily']);
    $session = srecSession();

    expect(fn () => srecAllow($session, srecCounsellorOf($session)))->not->toThrow(VideoException::class);
});

test('recording is refused while the flag is off', function () {
    config(['video.recording.enabled' => false]);
    $session = srecSession();

    expect(fn () => srecAllow($session, srecCounsellorOf($session)))
        ->toThrow(RecordingNotAllowedException::class, RecordingNotAllowedException::UNAVAILABLE);
});

test('recording is refused on a provider that does not support it, like Chime', function () {
    config(['video.provider' => 'chime']);
    $session = srecSession();

    expect(fn () => srecAllow($session, srecCounsellorOf($session)))
        ->toThrow(RecordingNotAllowedException::class, RecordingNotAllowedException::UNAVAILABLE);
});

test('a group session is never recorded', function () {
    $creator = User::factory()->adult()->create();
    $group = GroupTherapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $creator->id, 'anonymous' => false]);
    $session = Session::factory()->create([
        'for_id' => $group->id, 'for_type' => GroupTherapy::class, 'type' => 'ONLINE', 'status' => 'IN_SESSION', 'start_time' => now(),
    ]);

    // The video gate lets the creator in, so the refusal is recording's own.
    expect(fn () => srecAllow($session, $creator))
        ->toThrow(RecordingNotAllowedException::class, RecordingNotAllowedException::NOT_FOR_THIS_SESSION);
});

test('an anonymous therapy is never recorded', function () {
    $session = srecSession(['anonymous' => true]);

    expect(fn () => srecAllow($session, srecCounsellorOf($session)))
        ->toThrow(RecordingNotAllowedException::class, RecordingNotAllowedException::NOT_FOR_THIS_SESSION);
});

test('an urgent help chat is never recorded', function () {
    $session = srecSession(['is_help_chat' => true], ['is_help_chat' => true]);

    expect(fn () => srecAllow($session, srecCounsellorOf($session)))
        ->toThrow(RecordingNotAllowedException::class, RecordingNotAllowedException::NOT_FOR_THIS_SESSION);
});

test('a minor client is never recorded, even with their guardian\'s video consent', function () {
    $minor = User::factory()->create(['dob' => now()->subYears(15)->toDateString()]);
    $session = srecSession(client: $minor);
    VideoConsent::factory()->create(['ward_id' => $minor->id, 'consentable_type' => Therapy::class, 'consentable_id' => $session->for_id]);

    expect(fn () => srecAllow($session, $minor))
        ->toThrow(RecordingNotAllowedException::class, RecordingNotAllowedException::NOT_FOR_THIS_SESSION)
        ->and(fn () => srecAllow($session, srecCounsellorOf($session)))
        ->toThrow(RecordingNotAllowedException::class, RecordingNotAllowedException::NOT_FOR_THIS_SESSION);
});

test('a client who was a minor when the therapy began is not recorded, whatever their date of birth says now', function () {
    $session = srecSession(['client_was_minor_at_creation' => true]);

    expect(fn () => srecAllow($session, srecCounsellorOf($session)))
        ->toThrow(RecordingNotAllowedException::class, RecordingNotAllowedException::NOT_FOR_THIS_SESSION);
});

test('a client with no date of birth counts as a minor (fails closed)', function () {
    $session = srecSession(['client_was_minor_at_creation' => false], client: User::factory()->create(['dob' => null]));

    expect(fn () => srecAllow($session, srecCounsellorOf($session)))
        ->toThrow(RecordingNotAllowedException::class, RecordingNotAllowedException::NOT_FOR_THIS_SESSION);
});

test('a minor on the counsellor side is never recorded', function () {
    $session = srecSession(counsellorUser: User::factory()->create(['dob' => now()->subYears(17)->toDateString()]));

    expect(fn () => srecAllow($session, $session->for->addedby))
        ->toThrow(RecordingNotAllowedException::class, RecordingNotAllowedException::NOT_FOR_THIS_SESSION);
});

test('a therapy without exactly a client and a different counsellor is not recorded', function () {
    // The counsellor's own account as the client: only one person.
    $person = User::factory()->adult()->create();
    $session = srecSession(client: $person, counsellorUser: $person);

    expect(fn () => srecAllow($session, $person))
        ->toThrow(RecordingNotAllowedException::class, RecordingNotAllowedException::NOT_FOR_THIS_SESSION);
});

test('a non-participant gets the video gate\'s generic denial, whatever the reason recording would be refused', function (array $therapyOverrides, bool $enabled) {
    config(['video.recording.enabled' => $enabled]);
    $session = srecSession($therapyOverrides);
    $stranger = User::factory()->adult()->create();

    try {
        srecAllow($session, $stranger);
        $this->fail('Expected a refusal.');
    } catch (VideoException $e) {
        expect($e)->not->toBeInstanceOf(RecordingNotAllowedException::class)
            ->and($e->getMessage())->toBe('You are not allowed to join this session.');
    }
})->with([
    'allowed' => [[], true],
    'flag off' => [[], false],
    'anonymous' => [['anonymous' => true], true],
    'help chat' => [['is_help_chat' => true], true],
]);

test('the video gate still applies: a session not in progress is refused before recording is considered', function () {
    $session = srecSession(sessionOverrides: ['status' => 'PENDING']);

    expect(fn () => srecAllow($session, srecCounsellorOf($session)))
        ->toThrow(VideoException::class, 'Video is only available while the session is in progress.');
});

// --- One recording in progress per video session ---------------------------------------------------------------------

test('a second recording in progress for the same video session is refused by the database', function () {
    $videoSession = srecVideoSession(srecSession());
    srecRecording($videoSession, SessionRecordingStatusEnum::recording);

    expect(fn () => srecRecording($videoSession, SessionRecordingStatusEnum::requested))
        ->toThrow(UniqueConstraintViolationException::class);
});

test('finished recordings never block a new one, and moving one back to in progress is refused while another is', function () {
    $videoSession = srecVideoSession(srecSession());
    srecRecording($videoSession, SessionRecordingStatusEnum::not_recorded);
    srecRecording($videoSession, SessionRecordingStatusEnum::deleted);
    $available = srecRecording($videoSession, SessionRecordingStatusEnum::available);
    srecRecording($videoSession, SessionRecordingStatusEnum::failed);
    srecRecording($videoSession, SessionRecordingStatusEnum::consenting);

    expect(SessionRecording::where('video_session_id', $videoSession->id)->count())->toBe(5)
        ->and(fn () => $available->update(['status' => SessionRecordingStatusEnum::stopping]))
        ->toThrow(UniqueConstraintViolationException::class);
});

test('different video sessions each have their own recording in progress', function () {
    $first = srecVideoSession(srecSession());
    $second = srecVideoSession(srecSession());

    srecRecording($first, SessionRecordingStatusEnum::recording);
    srecRecording($second, SessionRecordingStatusEnum::recording);

    expect(SessionRecording::whereNonTerminal()->count())->toBe(2);
});

test('the generated column follows the enum: set only while a status is non-terminal', function () {
    $videoSession = srecVideoSession(srecSession());

    foreach (SessionRecordingStatusEnum::cases() as $status) {
        $recording = srecRecording($videoSession, $status);
        $active = DB::table('session_recordings')->where('id', $recording->id)->value('active_video_session_id');

        expect($active)->toBe($status->isTerminal() ? null : $videoSession->id, $status->value);

        if (! $status->isTerminal()) {
            $recording->update(['status' => SessionRecordingStatusEnum::failed]);
        }
    }
});

test('the status helpers split every case into terminal and non-terminal', function () {
    expect(array_merge(SessionRecordingStatusEnum::nonTerminal(), SessionRecordingStatusEnum::terminal()))
        ->toEqualCanonicalizing(SessionRecordingStatusEnum::cases())
        ->and(SessionRecordingStatusEnum::terminal())->toEqualCanonicalizing([
            SessionRecordingStatusEnum::available, SessionRecordingStatusEnum::deleted,
            SessionRecordingStatusEnum::not_recorded, SessionRecordingStatusEnum::failed,
        ]);
});

test('a deleted recording keeps its row as a tombstone', function () {
    $recording = srecRecording(srecVideoSession(srecSession()), SessionRecordingStatusEnum::available);
    $recording->update(['status' => SessionRecordingStatusEnum::deleted, 'deleted_at' => now(), 'deletion_reason' => 'CONSENT_WITHDRAWN']);

    expect(SessionRecording::find($recording->id))->not->toBeNull()
        ->and($recording->fresh()->deleted_at)->not->toBeNull()
        ->and($recording->fresh()->isTerminal())->toBeTrue();
});

// --- Consents --------------------------------------------------------------------------------------------------------

test('each person\'s current consent is their latest row', function () {
    $session = srecSession();
    $client = $session->for->addedby;
    $counsellor = srecCounsellorOf($session);

    srecConsent($session, $client, SessionRecordingConsentDecisionEnum::agree, ['created_at' => now()->subMinutes(5)]);
    srecConsent($session, $client, SessionRecordingConsentDecisionEnum::withdraw, ['created_at' => now()->subMinute()]);
    srecConsent($session, $counsellor, SessionRecordingConsentDecisionEnum::agree);
    // Another session's answer is never this one's.
    srecConsent(srecSession(client: $client), $client, SessionRecordingConsentDecisionEnum::agree, ['created_at' => now()->addMinute()]);

    $current = SessionRecordingConsent::currentForSession($session->id);

    expect($current)->toHaveCount(2)
        ->and($current[$client->id]->decision)->toBe(SessionRecordingConsentDecisionEnum::withdraw)
        ->and($current[$counsellor->id]->isAgreement())->toBeTrue()
        ->and(SessionRecordingConsent::currentFor($session->id, $client->id)->decision)->toBe(SessionRecordingConsentDecisionEnum::withdraw)
        ->and(SessionRecordingConsent::currentFor($session->id, User::factory()->create()->id))->toBeNull();
});

test('two answers in the same second: the later row wins', function () {
    $session = srecSession();
    $client = $session->for->addedby;
    $at = now()->startOfSecond();

    srecConsent($session, $client, SessionRecordingConsentDecisionEnum::withdraw, ['created_at' => $at]);
    $later = srecConsent($session, $client, SessionRecordingConsentDecisionEnum::agree, ['created_at' => $at]);

    expect(SessionRecordingConsent::currentFor($session->id, $client->id)->id)->toBe($later->id)
        ->and(SessionRecordingConsent::currentForSession($session->id)[$client->id]->id)->toBe($later->id);
});

test('a consent can name the recording it was given for', function () {
    $session = srecSession();
    $recording = srecRecording(srecVideoSession($session), SessionRecordingStatusEnum::consenting);
    $consent = srecConsent($session, $session->for->addedby, SessionRecordingConsentDecisionEnum::agree, ['session_recording_id' => $recording->id]);

    expect($consent->recording->is($recording))->toBeTrue()
        ->and($recording->consents()->count())->toBe(1)
        ->and($consent->wording_version)->toBe('2026-12-04');
});

test('consents are append-only, in the model and in the database', function () {
    $session = srecSession();
    $consent = srecConsent($session, $session->for->addedby, SessionRecordingConsentDecisionEnum::agree);

    expect(fn () => $consent->update(['decision' => SessionRecordingConsentDecisionEnum::withdraw]))->toThrow(LogicException::class)
        ->and(fn () => $consent->delete())->toThrow(LogicException::class)
        ->and(fn () => DB::table('session_recording_consents')->where('id', $consent->id)->update(['decision' => 'WITHDRAW']))
        ->toThrow(QueryException::class)
        ->and(fn () => DB::table('session_recording_consents')->where('id', $consent->id)->delete())
        ->toThrow(QueryException::class);

    expect($consent->fresh()->decision)->toBe(SessionRecordingConsentDecisionEnum::agree);
});

// --- Config ----------------------------------------------------------------------------------------------------------

function srecConfigWith(array $env): array
{
    foreach ($env as $name => $value) {
        putenv("{$name}={$value}");
    }

    try {
        return (require base_path('config/video.php'))['recording'];
    } finally {
        foreach (array_keys($env) as $name) {
            putenv($name);
        }
    }
}

test('the recording defaults are safe: off, 30 days, client and counsellor, complaint review on, chime unsupported', function () {
    $recording = srecConfigWith([]);

    expect($recording['enabled'])->toBeFalse()
        ->and($recording['retention_days'])->toBe(30)
        ->and($recording['viewers'])->toBe(['client', 'counsellor'])
        ->and($recording['admin_via_complaint_review'])->toBeTrue()
        ->and($recording['consent_wording_version'])->toBe('2026-12-04')
        ->and($recording['supported_providers'])->toBe(['daily', 'fake'])
        ->and($recording['webhook_secret'])->toBe('');
});

test('the flag only turns on when set to true', function (string $value, bool $expected) {
    expect(srecConfigWith(['RECORDING_ENABLED' => $value])['enabled'])->toBe($expected);
})->with([['true', true], ['1', true], ['false', false], ['yes please', false], ['', false]]);

test('retention days outside 1-365 mean the default', function (string $value, int $expected) {
    expect(srecConfigWith(['RECORDING_RETENTION_DAYS' => $value])['retention_days'])->toBe($expected);
})->with([['1', 1], ['365', 365], ['90', 90], ['0', 30], ['-4', 30], ['366', 30], ['forever', 30], ['', 30]]);

test('viewers keep only known values, so a typo or an attempt to add anyone else grants nothing', function (string $value, array $expected) {
    expect(srecConfigWith(['RECORDING_VIEWERS' => $value])['viewers'])->toBe($expected);
})->with([
    ['client', ['client']],
    [' counsellor , client ', ['client', 'counsellor']],
    ['client,admin', ['client']],
    ['counselor', []],
    ['admin,guardian', []],
    ['', []],
]);

test('the complaint-review unlock can be switched off', function () {
    expect(srecConfigWith(['RECORDING_ADMIN_VIA_COMPLAINT_REVIEW' => 'false'])['admin_via_complaint_review'])->toBeFalse();
});

test('the retention period is listed with the others, from config', function () {
    config(['video.recording.retention_days' => 45]);

    expect(RetentionPeriods::days()['sessionRecording'])->toBe(45);
});

test('the session_recordings disk is private and never linked into public/', function () {
    expect(config('filesystems.disks.session_recordings.driver'))->toBe('local')
        ->and(config('filesystems.disks.session_recordings.throw'))->toBeTrue()
        ->and(config('filesystems.disks.session_recordings'))->not->toHaveKey('url')
        ->and(config('filesystems.disks.session_recordings.root'))->toContain('app/private/')
        ->and(implode(',', config('filesystems.links')))->not->toContain('session-recordings');

    expect(Storage::disk('session_recordings'))->not->toBeNull();
});
