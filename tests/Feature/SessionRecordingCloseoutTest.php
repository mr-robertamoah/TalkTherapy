<?php

use App\Actions\Recording\EnsureRecordingIsAllowedForSessionAction;
use App\Actions\Recording\EnsureUserCanPlaySessionRecordingAction;
use App\Actions\Recording\ListSessionRecordingsAction;
use App\Enums\SessionRecordingConsentDecisionEnum;
use App\Enums\SessionRecordingStatusEnum;
use App\Models\Session;
use App\Models\SessionRecording;
use App\Models\SessionRecordingConsent;
use App\Models\Therapy;
use App\Models\User;
use Database\Seeders\SessionRecordingDemoSeeder;
use Illuminate\Support\Facades\Storage;

// SCRUM-494 (TT-3.4g): the closeout of session recording (SCRUM-29) -- the seeded recording demo is playable by both
// people on the fake provider, and the privacy policy's recording section gets its numbers from config.

beforeEach(function () {
    config(['video.provider' => 'fake', 'video.recording.enabled' => true]);
    Storage::fake('session_recordings');
});

function srcl_seeded(): array
{
    test()->seed(SessionRecordingDemoSeeder::class);

    $client = User::query()->where('username', SessionRecordingDemoSeeder::CLIENT)->sole();
    $counsellorUser = User::query()->where('username', SessionRecordingDemoSeeder::COUNSELLOR)->sole();
    $therapy = Therapy::query()->where('name', SessionRecordingDemoSeeder::THERAPY)->sole();
    $session = Session::query()->where('name', SessionRecordingDemoSeeder::SESSION)->sole();
    $recording = SessionRecording::query()->where('session_id', $session->id)->sole();

    return compact('client', 'counsellorUser', 'therapy', 'session', 'recording');
}

test('the recording demo seeds a 1:1 adult therapy with one stored fake recording, both people agreed to it', function () {
    $f = srcl_seeded();
    $recording = $f['recording'];

    expect($f['therapy']->anonymous)->toBeFalsy()
        ->and($f['therapy']->addedby_id)->toBe($f['client']->id)
        ->and($f['therapy']->counsellor->user_id)->toBe($f['counsellorUser']->id)
        ->and($f['client']->isAdult())->toBeTrue()
        ->and($f['counsellorUser']->isAdult())->toBeTrue()
        ->and($f['counsellorUser']->counsellor->isVerified())->toBeTrue()
        ->and($recording->status)->toBe(SessionRecordingStatusEnum::available)
        ->and($recording->disk)->toBe('session_recordings')
        ->and($recording->provider)->toBe('fake')
        ->and($recording->provider_deleted_at)->not->toBeNull()
        ->and($recording->duration_seconds)->toBeGreaterThan(0)
        ->and($recording->expires_at->equalTo($recording->created_at->copy()->addDays((int) config('video.recording.retention_days'))))->toBeTrue()
        ->and($recording->path)->toStartWith("{$f['session']->id}/{$recording->id}-")
        ->and(Storage::disk('session_recordings')->get($recording->path))->toBe(file_get_contents(resource_path('recording/fake-silent.m4a')));

    $consents = SessionRecordingConsent::query()->where('session_id', $f['session']->id)->get();
    expect($consents)->toHaveCount(2)
        ->and($consents->pluck('user_id')->all())->toEqualCanonicalizing([$f['client']->id, $f['counsellorUser']->id])
        ->and($consents->every(fn ($row) => $row->decision === SessionRecordingConsentDecisionEnum::agree && $row->session_recording_id === $recording->id
            && $row->wording_version === config('video.recording.consent_wording_version')))->toBeTrue();
});

test('both people can play the seeded recording and see it on the therapy page; nobody else can', function () {
    $f = srcl_seeded();
    $play = EnsureUserCanPlaySessionRecordingAction::new();

    foreach ([$f['client'], $f['counsellorUser']] as $person) {
        expect($play->allows($person, $f['recording']))->toBeTrue();

        $listed = ListSessionRecordingsAction::new()->forTherapy($f['therapy'], $person);
        expect($listed)->toHaveCount(1)
            ->and($listed[0]['id'])->toBe($f['recording']->id)
            ->and($listed[0]['canPlay'])->toBeTrue();

        // A play link over HTTP too, each person signed in on their own.
        $this->flushSession();
        app('auth')->forgetGuards();
        $this->actingAs($person)->postJson(route('recordings.play', ['recordingId' => $f['recording']->id]))->assertOk();
    }

    $stranger = User::factory()->adult()->create();
    expect($play->allows($stranger, $f['recording']))->toBeFalse()
        ->and(ListSessionRecordingsAction::new()->forTherapy($f['therapy'], $stranger))->toBe([]);

    // Switched off, nobody plays it (playback is part of the feature).
    config(['video.recording.enabled' => false]);
    expect($play->allows($f['client'], $f['recording']))->toBeFalse();
});

test('the live demo session can be recorded: the eligibility gate lets both people through', function () {
    $f = srcl_seeded();
    $live = Session::query()->where('name', SessionRecordingDemoSeeder::LIVE_SESSION)->sole();

    foreach ([$f['client'], $f['counsellorUser']] as $person) {
        EnsureRecordingIsAllowedForSessionAction::new()->execute($live, $person);
    }

    expect($live->for_id)->toBe($f['therapy']->id);
});

test('running the recording demo again adds nothing, and puts back a stored file that has gone', function () {
    $f = srcl_seeded();
    Storage::disk('session_recordings')->delete($f['recording']->path);

    $this->seed(SessionRecordingDemoSeeder::class);

    expect(User::query()->where('username', SessionRecordingDemoSeeder::CLIENT)->count())->toBe(1)
        ->and(SessionRecording::query()->count())->toBe(1)
        ->and(SessionRecordingConsent::query()->count())->toBe(2)
        ->and(Storage::disk('session_recordings')->exists($f['recording']->path))->toBeTrue();
});

test('the privacy policy has a session recording section with the retention and hold limit from config', function () {
    config(['video.recording.retention_days' => 21, 'video.recording.complaint_hold_max_days' => 45]);

    $this->get(route('privacy'))->assertOk()->assertInertia(fn ($page) => $page
        ->where('retentionDays.sessionRecording', 21)
        ->where('retentionDays.sessionRecordingHoldMax', 45));

    $privacy = file_get_contents(resource_path('js/Pages/Privacy.vue'));
    foreach (['title', 'what', 'provider', 'kept', 'deleted', 'concern', 'who'] as $key) {
        expect(__("legal.privacy.recordings.{$key}"))->not->toBe("legal.privacy.recordings.{$key}")
            ->and($privacy)->toContain("k=\"legal.privacy.recordings.{$key}\"");
    }

    expect(__('legal.privacy.recordings.kept', ['days' => 21]))->toContain('21 days')
        ->and(__('legal.privacy.recordings.concern', ['hold_days' => 45]))->toContain('45 days')
        ->and(__('legal.privacy.recordings.provider'))->toContain('Daily')
        ->and($privacy)->toContain('{ days: retentionDays.sessionRecording }')
        ->and($privacy)->toContain('{ hold_days: retentionDays.sessionRecordingHoldMax }')
        ->and($privacy)->toContain('href="#session-recordings"');
});
