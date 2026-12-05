<?php

use App\Actions\Video\EnsureVideoIsAvailableForSessionAction;
use App\Enums\SessionRecordingConsentDecisionEnum;
use App\Enums\SessionRecordingStatusEnum;
use App\Exceptions\RecordingWordingChangedException;
use App\Models\Counsellor;
use App\Models\Guardianship;
use App\Models\Session;
use App\Models\SessionRecording;
use App\Models\SessionRecordingConsent;
use App\Models\Therapy;
use App\Models\User;
use App\Models\VideoSession;
use App\Models\VideoSessionParticipant;
use Illuminate\Support\Facades\Lang;

// SCRUM-492 (TT-3.4e): GET sessions.video.recording.state -- the call panel's refresh after a recording-changed
// broadcast (the same `recording` state as the join payload) -- and the join payload's canWithdraw. Helpers are this
// file's own (Pest runs in parallel workers).

beforeEach(function () {
    config(['video.provider' => 'fake', 'video.recording.enabled' => true]);
});

// A 1:1 adult online session in progress with its fake call open (both people in it).
function srseSession(): array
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
    $call = VideoSession::create([
        'session_id' => $session->id, 'provider' => 'fake', 'provider_room_id' => "fake-session-{$session->id}", 'started_at' => now(),
    ]);

    foreach ([$client, $counsellorUser] as $person) {
        VideoSessionParticipant::query()->create(['video_session_id' => $call->id, 'participant_type' => User::class, 'participant_id' => $person->id, 'joined_at' => now()]);
    }

    return compact('client', 'counsellorUser', 'therapy', 'session', 'call');
}

function srseState(array $f, User $as, ?int $sessionId = null)
{
    return test()->actingAs($as)->getJson(route('sessions.video.recording.state', ['sessionId' => $sessionId ?? $f['session']->id]));
}

function srseAsk(array $f): SessionRecording
{
    test()->actingAs($f['counsellorUser'])->postJson(route('sessions.video.recording.ask', ['sessionId' => $f['session']->id]))->assertOk();

    return SessionRecording::query()->where('session_id', $f['session']->id)->latest('id')->firstOrFail();
}

function srseAgree(array $f, User $as, SessionRecording $recording, mixed $wordingVersion = 'current')
{
    $body = $wordingVersion === 'current' ? ['wordingVersion' => config('video.recording.consent_wording_version')] : ($wordingVersion === null ? [] : ['wordingVersion' => $wordingVersion]);

    return test()->actingAs($as)->postJson(route('sessions.video.recording.agree', ['sessionId' => $f['session']->id, 'recordingId' => $recording->id]), $body);
}

function srseRecordingIn(array $f, SessionRecordingStatusEnum $status): SessionRecording
{
    return SessionRecording::create([
        'video_session_id' => $f['call']->id, 'session_id' => $f['session']->id, 'requested_by_user_id' => $f['counsellorUser']->id,
        'status' => $status, 'provider' => 'fake', 'consent_expires_at' => now()->addMinutes(2),
    ]);
}

test('it answers each person in the call with the same state as their join', function () {
    $f = srseSession();

    srseState($f, $f['counsellorUser'])->assertOk()
        ->assertExactJson(['status' => 'not_recording', 'version' => 0, 'canAsk' => true, 'canWithdraw' => false, 'askAgainInSeconds' => null, 'pendingConsent' => null]);
    srseState($f, $f['client'])->assertOk()
        ->assertExactJson(['status' => 'not_recording', 'version' => 0, 'canAsk' => false, 'canWithdraw' => false, 'askAgainInSeconds' => null, 'pendingConsent' => null]);
});

test('after an ask, both people see the request to answer -- the broadcast alone does not carry it', function () {
    $f = srseSession();
    $recording = srseAsk($f);
    $pending = ['recordingId' => $recording->id, 'wordingVersion' => config('video.recording.consent_wording_version'), 'retentionDays' => (int) config('video.recording.retention_days')];

    expect(srseState($f, $f['client'])->assertOk()->json())
        ->toBe(['status' => 'requested', 'version' => 1, 'canAsk' => false, 'canWithdraw' => true, 'askAgainInSeconds' => null, 'pendingConsent' => $pending])
        ->and(srseState($f, $f['counsellorUser'])->json('pendingConsent'))->toBe($pending);
});

test('the client\'s agreement changes nothing the counsellor can see', function () {
    $f = srseSession();
    $recording = srseAsk($f);
    $before = srseState($f, $f['counsellorUser'])->json();

    srseAgree($f, $f['client'], $recording)->assertOk();

    expect(srseState($f, $f['counsellorUser'])->json())->toBe($before)
        ->and(srseState($f, $f['client'])->json('pendingConsent'))->toBeNull();
});

test('it uses the retention days from config in the request to answer', function () {
    config(['video.recording.retention_days' => 14]);
    $f = srseSession();
    srseAsk($f);

    expect(srseState($f, $f['client'])->json('pendingConsent.retentionDays'))->toBe(14);
});

test('withdraw is offered while there is a request or a recording, and not after a withdrawal', function (SessionRecordingStatusEnum $status, bool $canWithdraw) {
    $f = srseSession();
    srseRecordingIn($f, $status);

    expect(srseState($f, $f['client'])->json('canWithdraw'))->toBe($canWithdraw)
        ->and(srseState($f, $f['counsellorUser'])->json('canWithdraw'))->toBe($canWithdraw);
})->with([
    'consenting' => [SessionRecordingStatusEnum::consenting, true],
    'recording' => [SessionRecordingStatusEnum::recording, true],
    'processing' => [SessionRecordingStatusEnum::processing, true],
    'available' => [SessionRecordingStatusEnum::available, true],
    'not recorded' => [SessionRecordingStatusEnum::not_recorded, false],
    'failed' => [SessionRecordingStatusEnum::failed, false],
    'deleted' => [SessionRecordingStatusEnum::deleted, false],
]);

test('after a withdrawal neither person may ask or withdraw', function () {
    $f = srseSession();
    srseRecordingIn($f, SessionRecordingStatusEnum::recording);
    SessionRecordingConsent::record($f['session'], $f['client'], SessionRecordingConsentDecisionEnum::withdraw);

    expect(srseState($f, $f['client'])->json())->toMatchArray(['canAsk' => false, 'canWithdraw' => false, 'askAgainInSeconds' => null, 'pendingConsent' => null])
        ->and(srseState($f, $f['counsellorUser'])->json())->toMatchArray(['canAsk' => false, 'canWithdraw' => false, 'askAgainInSeconds' => null, 'pendingConsent' => null]);
});

test('with recording off and nothing in progress, there is nothing to show', function () {
    config(['video.recording.enabled' => false]);
    $f = srseSession();

    srseState($f, $f['counsellorUser'])->assertOk()
        ->assertExactJson(['status' => 'not_recording', 'version' => 0, 'canAsk' => false, 'canWithdraw' => false, 'askAgainInSeconds' => null, 'pendingConsent' => null]);
});

test('a stranger, or an unknown session, gets the video gate\'s generic denial', function () {
    $f = srseSession();

    srseState($f, User::factory()->adult()->create())->assertStatus(422)
        ->assertJsonPath('message', EnsureVideoIsAvailableForSessionAction::NOT_ALLOWED_TO_JOIN);
    srseState($f, $f['client'], 999999999)->assertStatus(422)
        ->assertJsonPath('message', EnsureVideoIsAvailableForSessionAction::NOT_ALLOWED_TO_JOIN);
});

// A participant who isn't in the call (any more) gets the idle state: the public status and version, nothing to act
// on -- no prompt, no ask, no withdraw (the panel's refresh after a call ends, which used to be a 422).
test('someone not in the open call gets only the idle state', function () {
    $f = srseSession();
    srseAsk($f);
    VideoSessionParticipant::query()->where('video_session_id', $f['call']->id)->where('participant_id', $f['client']->id)->update(['left_at' => now()]);

    srseState($f, $f['client'])->assertOk()
        ->assertExactJson(['status' => 'requested', 'version' => 1, 'canAsk' => false, 'canWithdraw' => false, 'askAgainInSeconds' => null, 'pendingConsent' => null]);

    $f['call']->update(['ended_at' => now()]);
    srseState($f, $f['counsellorUser'])->assertOk()
        ->assertJsonPath('canAsk', false)->assertJsonPath('canWithdraw', false)->assertJsonPath('pendingConsent', null);
});

test('it needs the session to be in progress', function () {
    $f = srseSession();
    $f['session']->update(['status' => 'HELD']);

    srseState($f, $f['client'])->assertStatus(422);
});

test('it needs a signed-in user', function () {
    $f = srseSession();

    $this->getJson(route('sessions.video.recording.state', ['sessionId' => $f['session']->id]))->assertUnauthorized();
});

test('it is rate limited on its own counter', function () {
    $f = srseSession();

    for ($i = 0; $i < 60; $i++) {
        expect(srseState($f, $f['client'])->status())->toBe(200);
    }

    srseState($f, $f['client'])->assertStatus(429);
    // The ask's own counter is untouched.
    $this->actingAs($f['counsellorUser'])->postJson(route('sessions.video.recording.ask', ['sessionId' => $f['session']->id]))->assertOk();
});

// --- Review fixes ---------------------------------------------------------------------------------------------------

test('a guardian of the client gets the generic denial', function () {
    $f = srseSession();
    $guardian = User::factory()->adult()->create();
    Guardianship::query()->create(['guardian_id' => $guardian->id, 'ward_id' => $f['client']->id]);

    srseState($f, $guardian)->assertStatus(422)->assertJsonPath('message', EnsureVideoIsAvailableForSessionAction::NOT_ALLOWED_TO_JOIN);
});

test('someone taken out of the call gets only the idle state', function () {
    $f = srseSession();
    srseAsk($f);
    VideoSessionParticipant::query()->where('video_session_id', $f['call']->id)->where('participant_id', $f['client']->id)
        ->update(['left_at' => now(), 'removed_at' => now()]);

    srseState($f, $f['client'])->assertOk()->assertJsonPath('pendingConsent', null)->assertJsonPath('canWithdraw', false);
});

test('an agreement to the current wording version counts', function () {
    $f = srseSession();
    $recording = srseAsk($f);

    srseAgree($f, $f['client'], $recording)->assertOk();

    expect(SessionRecordingConsent::hasAgreedTo($recording, $f['client']->id))->toBeTrue();
});

test('an agreement to other wording, or naming none, is refused and records nothing', function (?string $version) {
    $f = srseSession();
    $recording = srseAsk($f);

    srseAgree($f, $f['client'], $recording, $version)->assertStatus(409)
        ->assertJsonPath('code', RecordingWordingChangedException::CODE)
        ->assertJsonPath('message', RecordingWordingChangedException::MESSAGE);

    expect(SessionRecordingConsent::query()->where('session_id', $f['session']->id)->exists())->toBeFalse()
        ->and(srseState($f, $f['client'])->json('pendingConsent.recordingId'))->toBe($recording->id);
})->with([
    'an older version' => ['2020-01-01'],
    'none' => [null],
]);

test('a stranger naming the right wording still gets the generic denial', function () {
    $f = srseSession();
    $recording = srseAsk($f);

    srseAgree($f, User::factory()->adult()->create(), $recording, '2020-01-01')->assertStatus(422)
        ->assertJsonPath('message', EnsureVideoIsAvailableForSessionAction::NOT_ALLOWED_TO_JOIN);
});

test('withdraw is offered only to someone the withdraw action lets in', function () {
    $f = srseSession();
    // A request someone else asked for, which this counsellor never answered: they may not withdraw it.
    SessionRecording::create([
        'video_session_id' => $f['call']->id, 'session_id' => $f['session']->id, 'requested_by_user_id' => $f['client']->id,
        'status' => SessionRecordingStatusEnum::available, 'provider' => 'fake',
    ]);

    expect(srseState($f, $f['counsellorUser'])->json('canWithdraw'))->toBeFalse()
        ->and(srseState($f, $f['client'])->json('canWithdraw'))->toBeTrue();
});

test('after a request runs out unanswered, the counsellor is told when they may ask again', function () {
    $this->freezeTime();
    $f = srseSession();
    srseAsk($f);
    $window = (int) config('video.recording.consent_window_seconds');

    $this->travel($window + 10)->seconds();

    expect(srseState($f, $f['counsellorUser'])->json())->toMatchArray(['canAsk' => false, 'askAgainInSeconds' => $window - 10])
        ->and(srseState($f, $f['client'])->json('askAgainInSeconds'))->toBeNull();

    $this->travel($window)->seconds();
    expect(srseState($f, $f['counsellorUser'])->json())->toMatchArray(['canAsk' => true, 'askAgainInSeconds' => null]);
});

test('the ask limit is not a pause: no time to wait for', function () {
    config(['video.recording.max_asks_per_session' => 1]);
    $this->freezeTime();
    $f = srseSession();
    srseAsk($f);
    $this->travel((int) config('video.recording.consent_window_seconds') + 10)->seconds();

    expect(srseState($f, $f['counsellorUser'])->json())->toMatchArray(['canAsk' => false, 'askAgainInSeconds' => null]);
});

// Review 6: the call panel has the consent wording for the version the server asks for.
test('the frontend and lang/en have the current consent wording version', function () {
    $version = (string) config('video.recording.consent_wording_version');
    $key = 'video.recording.consent.v'.str_replace('-', '_', $version);

    foreach (['title', 'intro', 'audio_only', 'continues', 'retention', 'stop', 'decline'] as $line) {
        expect(Lang::has("{$key}.{$line}", 'en', false))->toBeTrue("{$key}.{$line}");
    }

    expect(file_get_contents(resource_path('js/Components/VideoRecordingControls.vue')))->toContain("'{$version}'")->toContain("'{$key}.title'");
});
