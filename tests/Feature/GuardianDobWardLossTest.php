<?php

use App\Actions\User\ApplyVerifiedDobAction;
use App\Contracts\VideoProviderInterface;
use App\Enums\RequestStatusEnum;
use App\Enums\RequestTypeEnum;
use App\Enums\SessionStatusEnum;
use App\Enums\TherapyStatusEnum;
use App\Events\GuardianAccessChangedEvent;
use App\Events\TherapyAccessChangedEvent;
use App\Jobs\HandleGuardianLossJob;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\Guardianship;
use App\Models\Request as TherapyRequest;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\User;
use App\Models\VideoSession;
use App\Models\VideoSessionParticipant;
use App\Notifications\GuardianAccessPausedNotification;
use App\Notifications\GuardianAccessResumedNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

// SCRUM-502: only an adult guardian counts (Guardianship::scopeActive()), so an approved date-of-birth change that makes
// a guardian a minor leaves their wards without that guardian -- the wards' loss handling has to run, as for any other
// way a guardian stops counting; a correction back to an adult restores them. Helpers are file-local, gdw_-prefixed
// (--parallel).

function gdw_ward(?User $guardian = null): User
{
    $ward = User::factory()->create(['dob' => now()->subYears(15)->toDateString(), 'email_verified_at' => now()]);
    Guardianship::query()->create([
        'guardian_id' => ($guardian ?? User::factory()->adult()->create())->id, 'ward_id' => $ward->id, 'ward_was_minor_at_creation' => true,
    ]);

    return $ward;
}

function gdw_guardian_of(User $ward): User
{
    return User::query()->findOrFail(Guardianship::query()->where('ward_id', $ward->id)->value('guardian_id'));
}

// A private therapy of the ward, waiting for a counsellor and open to offers.
function gdw_open_therapy(User $client): Therapy
{
    return Therapy::factory()->create([
        'addedby_type' => User::class, 'addedby_id' => $client->id, 'public' => false, 'open_to_offers' => true,
        'offers_show_story' => true, 'anonymous' => false, 'status' => TherapyStatusEnum::pending->value, 'counsellor_id' => null,
        'client_was_minor_at_creation' => true,
    ]);
}

function gdw_offer(Therapy $therapy): TherapyRequest
{
    return TherapyRequest::query()->forceCreate([
        'data' => [], 'type' => RequestTypeEnum::therapy->value, 'status' => RequestStatusEnum::pending->value,
        'from_type' => Counsellor::class, 'from_id' => Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id])->id,
        'to_type' => User::class, 'to_id' => $therapy->addedby_id, 'for_type' => Therapy::class, 'for_id' => $therapy->id,
    ]);
}

// As both approval paths call it: inside their own transaction, the person's row locked.
function gdw_apply_dob(User $user, string $dob): void
{
    DB::transaction(function () use ($user, $dob) {
        $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
        ApplyVerifiedDobAction::new()->execute($locked, $dob);
    });
}

function gdw_job_field(HandleGuardianLossJob $job, string $field): mixed
{
    return (new ReflectionProperty($job, $field))->getValue($job);
}

function gdw_minor_dob(): string
{
    return now()->subYears(16)->toDateString();
}

function gdw_adult_dob(): string
{
    return now()->subYears(35)->toDateString();
}

beforeEach(function () {
    Notification::fake();
    Event::fake([GuardianAccessChangedEvent::class, TherapyAccessChangedEvent::class]);
});

test('a guardian corrected to a minor pauses a ward with no other cover, switches their offers off and alerts', function () {
    $ward = gdw_ward();
    $guardian = gdw_guardian_of($ward);
    $therapy = gdw_open_therapy($ward);
    $offer = gdw_offer($therapy);

    gdw_apply_dob($guardian, gdw_minor_dob());

    expect($ward->fresh()->isPausedForMissingGuardian())->toBeTrue();
    $therapy->refresh();
    expect($therapy->open_to_offers)->toBeFalse()
        ->and($therapy->offers_show_story)->toBeFalse()
        ->and($offer->fresh()->status)->toBe(RequestStatusEnum::inconsequencial->value);
    Notification::assertSentToTimes($ward, GuardianAccessPausedNotification::class, 1);
    Event::assertDispatched(GuardianAccessChangedEvent::class, fn ($e) => $e->broadcastAs() === GuardianAccessChangedEvent::PAUSED
        && $e->broadcastOn()[0]->name === "private-users.{$ward->id}");
});

test('the ward loss handling is queued after the commit, once per newly paused ward', function () {
    Queue::fake();
    $guardian = User::factory()->adult()->create();
    $first = gdw_ward($guardian);
    $second = gdw_ward($guardian);
    $covered = gdw_ward($guardian);
    Guardianship::query()->create(['guardian_id' => User::factory()->adult()->create()->id, 'ward_id' => $covered->id]);

    gdw_apply_dob($guardian, gdw_minor_dob());

    // Their two uncovered wards, and the guardian themself (now a minor with no guardian of their own).
    Queue::assertPushed(HandleGuardianLossJob::class, 3);
    Queue::assertPushed(HandleGuardianLossJob::class, fn ($job) => gdw_job_field($job, 'wardId') === $guardian->id && gdw_job_field($job, 'trigger') === 'dob_changed');
    foreach ([$first, $second] as $ward) {
        Queue::assertPushed(HandleGuardianLossJob::class, fn ($job) => gdw_job_field($job, 'wardId') === $ward->id && gdw_job_field($job, 'trigger') === 'guardian_dob_changed');
    }
});

test('a ward with another active guardian is unaffected', function () {
    $ward = gdw_ward();
    $guardian = gdw_guardian_of($ward);
    Guardianship::query()->create(['guardian_id' => User::factory()->adult()->create()->id, 'ward_id' => $ward->id]);
    $therapy = gdw_open_therapy($ward);
    $offer = gdw_offer($therapy);

    gdw_apply_dob($guardian, gdw_minor_dob());

    expect($ward->fresh()->isPausedForMissingGuardian())->toBeFalse()
        ->and($therapy->fresh()->open_to_offers)->toBeTrue()
        ->and($offer->fresh()->status)->toBe(RequestStatusEnum::pending->value);
    Notification::assertNotSentTo($ward, GuardianAccessPausedNotification::class);
    Event::assertNotDispatched(GuardianAccessChangedEvent::class);
});

test('a correction back to an adult restores cover and tells the ward once', function () {
    $ward = gdw_ward();
    $guardian = gdw_guardian_of($ward);
    gdw_open_therapy($ward);
    gdw_apply_dob($guardian, gdw_minor_dob());

    gdw_apply_dob($guardian, gdw_adult_dob());

    expect($ward->fresh()->isPausedForMissingGuardian())->toBeFalse();
    Notification::assertSentToTimes($ward, GuardianAccessPausedNotification::class, 1);
    Notification::assertSentToTimes($ward, GuardianAccessResumedNotification::class, 1);
});

test('no double handling: a change that does not cross 18, or a ward already paused, announces nothing more', function () {
    $ward = gdw_ward();
    $guardian = gdw_guardian_of($ward);
    gdw_open_therapy($ward);

    // An adult to another adult date: nothing.
    gdw_apply_dob($guardian, gdw_adult_dob());
    Notification::assertNothingSentTo($ward);

    // Crossing once pauses once; a second minor date (the ward already paused) adds nothing.
    gdw_apply_dob($guardian, gdw_minor_dob());
    gdw_apply_dob($guardian, now()->subYears(15)->toDateString());
    Notification::assertSentToTimes($ward, GuardianAccessPausedNotification::class, 1);

    // Back to an adult resumes once; another adult date adds nothing.
    gdw_apply_dob($guardian, gdw_adult_dob());
    gdw_apply_dob($guardian, now()->subYears(40)->toDateString());
    Notification::assertSentToTimes($ward, GuardianAccessResumedNotification::class, 1);
});

test('a ward who was not paused by the guardian\'s minor date is not "resumed" when it is corrected', function () {
    $ward = gdw_ward();
    $guardian = gdw_guardian_of($ward);
    gdw_open_therapy($ward);
    gdw_apply_dob($guardian, gdw_minor_dob());
    // Another guardian arrives meanwhile (that path announces its own resume).
    Guardianship::query()->create(['guardian_id' => User::factory()->adult()->create()->id, 'ward_id' => $ward->id]);

    gdw_apply_dob($guardian, gdw_adult_dob());

    Notification::assertNotSentTo($ward, GuardianAccessResumedNotification::class);
});

test('a still-covered ward in a group call on the now-minor guardian\'s consent alone is taken out of the call', function () {
    $provider = new class implements VideoProviderInterface
    {
        public array $removed = [];

        public function createRoom(VideoSession $videoSession): array
        {
            return ['room_id' => 'room', 'meta' => []];
        }

        public function createParticipantCredentials(VideoSession $videoSession, User $user, string $displayName, bool $receiveOnly = false, bool $canSendVideo = true): array
        {
            return ['token' => 't', 'room_url' => 'https://example.test/room'];
        }

        public function endRoom(VideoSession $videoSession): void {}

        public function removeParticipant(VideoSession $videoSession, User $user): void
        {
            $this->removed[] = $user->id;
        }

        public function updateParticipantCapabilities(VideoSession $videoSession, User $user, bool $canSendAudio, bool $canSendVideo): void {}
    };
    app()->instance(VideoProviderInterface::class, $provider);

    $guardian = User::factory()->adult()->create(['email_verified_at' => now()]);
    $ward = gdw_ward($guardian);
    Guardianship::query()->create(['guardian_id' => User::factory()->adult()->create()->id, 'ward_id' => $ward->id]);
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id, 'verified_at' => now()]);
    $group = GroupTherapy::factory()->create([
        'addedby_type' => User::class, 'addedby_id' => User::factory()->adult()->create()->id, 'status' => TherapyStatusEnum::in_session->value,
    ]);
    $group->counsellors()->attach($counsellor->id, ['state' => 'ACTIVE', 'role' => 'NORMAL']);
    $group->allMemberships()->attach($ward->id, ['anonymous' => false, 'was_minor_at_join' => true]);
    $session = Session::factory()->create([
        'for_type' => GroupTherapy::class, 'for_id' => $group->id, 'status' => SessionStatusEnum::in_session->value,
        'type' => 'ONLINE', 'start_time' => now()->subMinutes(5), 'end_time' => now()->addHour(),
    ]);
    $room = VideoSession::query()->create(['session_id' => $session->id, 'provider' => 'daily', 'started_at' => now()]);
    VideoSessionParticipant::query()->create(['video_session_id' => $room->id, 'participant_type' => User::class, 'participant_id' => $ward->id, 'joined_at' => now()]);
    $this->actingAs($guardian)->postJson(route('group.therapies.video_consent.grant', ['groupTherapyId' => $group->id]), [
        'wardId' => $ward->id, 'scope' => 'group', 'level' => 'SPEAK',
    ])->assertOk();

    gdw_apply_dob($guardian, gdw_minor_dob());

    expect($ward->fresh()->isPausedForMissingGuardian())->toBeFalse()
        ->and($provider->removed)->toBe([$ward->id]);
});
