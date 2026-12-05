<?php

use App\Actions\Video\ExpireIdleSpeakingGrantsAction;
use App\Contracts\VideoProviderInterface;
use App\Enums\SessionStatusEnum;
use App\Enums\SpeakingPermissionRevocationReasonEnum;
use App\Enums\TherapyStatusEnum;
use App\Events\SpeakingPermissionChangedEvent;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\Guardianship;
use App\Models\Session;
use App\Models\User;
use App\Models\VideoConsent;
use App\Models\VideoSession;
use App\Models\VideoSessionParticipant;
use App\Models\VideoSessionSpeakingGrant;
use App\Support\VideoJoinLock;
use App\Support\VideoParticipantKey;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;

// SCRUM-496: a counsellor's grant or revoke of someone's speaking permission, and the idle sweep, run
// under that person's join lock (VideoJoinLock), so neither can interleave with their join or
// automatic rejoin. The lock is taken at the entry points only -- the removals that already hold it
// and revoke inside it must keep working (the lock isn't re-entrant). Every test waits 0 s for the
// lock, so a self-deadlock shows up as a 409 or a skipped revoke, never a hang.

function sgjlProvider(): object
{
    $provider = new class implements VideoProviderInterface
    {
        public array $capabilities = [];

        public array $removed = [];

        public function createRoom(VideoSession $videoSession): array
        {
            return ['room_id' => "sgjl-room-{$videoSession->id}", 'meta' => []];
        }

        public function createParticipantCredentials(VideoSession $videoSession, User $user, string $displayName, bool $receiveOnly = false, bool $canSendVideo = true): array
        {
            return ['token' => "sgjl-token-{$user->id}", 'room_url' => 'https://example.test/room'];
        }

        public function endRoom(VideoSession $videoSession): void {}

        public function removeParticipant(VideoSession $videoSession, User $user): void
        {
            $this->removed[] = $user->id;
        }

        public function updateParticipantCapabilities(VideoSession $videoSession, User $user, bool $canSendAudio, bool $canSendVideo): void
        {
            $this->capabilities[] = [$user->id, $canSendAudio, $canSendVideo];
        }
    };
    app()->instance(VideoProviderInterface::class, $provider);

    return $provider;
}

// A live, public, non-anonymous group session with one active counsellor and the given members.
function sgjlGroup(array $members): array
{
    $counsellorUser = User::factory()->adult()->create();
    $counsellor = Counsellor::factory()->create(['user_id' => $counsellorUser->id, 'verified_at' => now()]);
    $group = GroupTherapy::factory()->create([
        'addedby_type' => User::class, 'addedby_id' => User::factory()->adult()->create()->id,
        'public' => true, 'anonymous' => false, 'status' => TherapyStatusEnum::in_session->value,
    ]);
    $group->counsellors()->attach($counsellor->id, ['state' => 'ACTIVE', 'role' => 'NORMAL']);
    foreach ($members as $member) {
        $group->allMemberships()->attach($member->id, ['anonymous' => false, 'was_minor_at_join' => ! $member->isAdult()]);
    }
    $session = Session::factory()->create([
        'for_type' => GroupTherapy::class, 'for_id' => $group->id, 'status' => SessionStatusEnum::in_session->value,
        'type' => 'ONLINE', 'start_time' => now()->subMinutes(5), 'end_time' => now()->addHour(),
    ]);

    return [$group, $session, $counsellorUser];
}

function sgjlInCall(Session $session, User $person): VideoSessionParticipant
{
    $room = VideoSession::query()->firstOrCreate(['session_id' => $session->id, 'ended_at' => null], ['provider' => 'daily', 'provider_room_id' => 'sgjl-room', 'started_at' => now()]);

    return VideoSessionParticipant::query()->create(['video_session_id' => $room->id, 'participant_type' => User::class, 'participant_id' => $person->id, 'joined_at' => now()]);
}

function sgjlGrantRow(VideoSessionParticipant $participant, User $grantedBy, array $overrides = []): VideoSessionSpeakingGrant
{
    return VideoSessionSpeakingGrant::factory()->create([
        'video_session_participant_id' => $participant->id,
        'granted_by_user_id' => $grantedBy->id,
        'granted_at' => now(),
        'last_activity_at' => now(),
        'revoked_at' => null,
        ...$overrides,
    ]);
}

function sgjlPost($test, string $action, Session $session, User $actingUser, User $target)
{
    return $test->actingAs($actingUser)->postJson(route("sessions.video.participants.{$action}", [
        'sessionId' => $session->id,
        'participantKey' => VideoParticipantKey::for($session->id, $target->id),
    ]));
}

// The lock a join of $person into $session holds -- taken here as if their join were in progress.
function sgjlHoldJoinLock(Session $session, User $person)
{
    $lock = Cache::store(config('cache.scheduler_store'))->lock("video-join:{$session->id}:{$person->id}", 30);
    expect($lock->get())->toBeTrue();

    return $lock;
}

beforeEach(function () {
    config(['video.join_lock_wait_seconds' => 0]);
});

test('a grant waits for the member\'s join lock and says so calmly when it is busy', function () {
    $provider = sgjlProvider();
    $member = User::factory()->adult()->create();
    [, $session, $counsellorUser] = sgjlGroup([$member]);
    $participant = sgjlInCall($session, $member);
    $joining = sgjlHoldJoinLock($session, $member);

    sgjlPost($this, 'grant_speaking', $session, $counsellorUser, $member)
        ->assertStatus(409)
        ->assertJsonPath('message', VideoJoinLock::PERSON_JOINING);
    expect($participant->speakingGrants()->count())->toBe(0)
        ->and($provider->capabilities)->toBe([]);

    $joining->release();
    sgjlPost($this, 'grant_speaking', $session, $counsellorUser, $member)->assertOk();
    expect($participant->currentSpeakingGrant())->not->toBeNull();
});

test('a revoke waits for the member\'s join lock and says so calmly when it is busy', function () {
    $provider = sgjlProvider();
    $member = User::factory()->adult()->create();
    [, $session, $counsellorUser] = sgjlGroup([$member]);
    $grant = sgjlGrantRow(sgjlInCall($session, $member), $counsellorUser);
    $joining = sgjlHoldJoinLock($session, $member);

    sgjlPost($this, 'revoke_speaking', $session, $counsellorUser, $member)
        ->assertStatus(409)
        ->assertJsonPath('message', VideoJoinLock::PERSON_JOINING);
    expect($grant->fresh()->isActive())->toBeTrue()
        ->and($provider->capabilities)->toBe([]);

    $joining->release();
    sgjlPost($this, 'revoke_speaking', $session, $counsellorUser, $member)->assertOk();
    expect($grant->fresh()->revocation_reason)->toBe(SpeakingPermissionRevocationReasonEnum::manual->value)
        ->and($provider->capabilities)->toBe([[$member->id, false, false]]);
});

test('someone who may not moderate gets the usual refusal, never a hint that the person is joining', function () {
    sgjlProvider();
    $member = User::factory()->adult()->create();
    $otherMember = User::factory()->adult()->create();
    [, $session] = sgjlGroup([$member, $otherMember]);
    sgjlInCall($session, $member);
    sgjlHoldJoinLock($session, $member);

    foreach (['grant_speaking', 'revoke_speaking'] as $action) {
        sgjlPost($this, $action, $session, $otherMember, $member)->assertStatus(422);
    }
});

test('the idle sweep skips a member whose join holds the lock and expires them on the next run', function () {
    Event::fake([SpeakingPermissionChangedEvent::class]);
    $this->freezeTime();
    config(['video.speaking_grant_idle_timeout' => 300]);
    $provider = sgjlProvider();
    $joiningMember = User::factory()->adult()->create();
    $idleMember = User::factory()->adult()->create();
    [, $session, $counsellorUser] = sgjlGroup([$joiningMember, $idleMember]);
    $stale = ['granted_at' => now()->subHour(), 'last_activity_at' => now()->subSeconds(301)];
    $joiningGrant = sgjlGrantRow(sgjlInCall($session, $joiningMember), $counsellorUser, $stale);
    $idleGrant = sgjlGrantRow(sgjlInCall($session, $idleMember), $counsellorUser, $stale);
    $joining = sgjlHoldJoinLock($session, $joiningMember);

    ExpireIdleSpeakingGrantsAction::new()->execute();

    // Skipped, not waited for: the other member still expires in the same run.
    expect($joiningGrant->fresh()->isActive())->toBeTrue()
        ->and($idleGrant->fresh()->revocation_reason)->toBe(SpeakingPermissionRevocationReasonEnum::idle_auto_expiry->value)
        ->and($provider->capabilities)->toBe([[$idleMember->id, false, false]]);

    $joining->release();
    ExpireIdleSpeakingGrantsAction::new()->execute();

    expect($joiningGrant->fresh()->revocation_reason)->toBe(SpeakingPermissionRevocationReasonEnum::idle_auto_expiry->value)
        ->and($provider->capabilities)->toBe([[$idleMember->id, false, false], [$joiningMember->id, false, false]]);
    // The sweep released the lock it took: the member's next join can have it.
    sgjlHoldJoinLock($session, $joiningMember);
});

test('a revoke after an automatic rejoin still mutes the member at the provider and tells the call', function () {
    Event::fake([SpeakingPermissionChangedEvent::class]);
    $provider = sgjlProvider();
    $member = User::factory()->adult()->create();
    [, $session, $counsellorUser] = sgjlGroup([$member]);
    $videoSessionId = $this->actingAs($member)->postJson(route('sessions.video.join', ['sessionId' => $session->id]))->assertOk()->json('videoSessionId');
    sgjlPost($this, 'grant_speaking', $session, $counsellorUser, $member)->assertOk();
    $oldGrant = VideoSessionSpeakingGrant::query()->sole();

    // The connection dropped; the browser rejoins (closing the old row, opening a new one).
    $this->actingAs($member)->postJson(route('sessions.video.join', ['sessionId' => $session->id]), ['rejoin' => true, 'videoSessionId' => $videoSessionId])->assertOk();
    $newRow = VideoSession::find($videoSessionId)->activeParticipantFor($member->id);
    expect($newRow->id)->not->toBe($oldGrant->video_session_participant_id)
        // The floor isn't carried across a rejoin (yet -- SCRUM-497): nothing open on the new row.
        ->and($newRow->currentSpeakingGrant())->toBeNull();
    $provider->capabilities = [];

    sgjlPost($this, 'revoke_speaking', $session, $counsellorUser, $member)->assertOk();

    expect($oldGrant->fresh()->revocation_reason)->toBe(SpeakingPermissionRevocationReasonEnum::manual->value)
        ->and(VideoSessionSpeakingGrant::query()->whereNull('revoked_at')->exists())->toBeFalse()
        ->and($provider->capabilities)->toBe([[$member->id, false, false]]);
    Event::assertDispatched(SpeakingPermissionChangedEvent::class, fn ($event) => $event->broadcastWith()['canSendAudio'] === false
        && $event->broadcastWith()['reason'] === SpeakingPermissionRevocationReasonEnum::manual->value);
});

test('a counsellor\'s removal of a member with the floor still works -- no 409, no deadlock', function () {
    $provider = sgjlProvider();
    $member = User::factory()->adult()->create();
    [, $session, $counsellorUser] = sgjlGroup([$member]);
    $participant = sgjlInCall($session, $member);
    sgjlPost($this, 'grant_speaking', $session, $counsellorUser, $member)->assertOk();

    sgjlPost($this, 'remove', $session, $counsellorUser, $member)->assertOk();

    expect($participant->speakingGrants()->sole()->revocation_reason)->toBe(SpeakingPermissionRevocationReasonEnum::participant_removed->value)
        ->and($participant->fresh()->left_at)->not->toBeNull()
        ->and($provider->removed)->toBe([$member->id]);
});

test('a guardian going down to watch only still takes the floor away -- no deadlock with the join lock', function () {
    Event::fake([SpeakingPermissionChangedEvent::class]);
    $provider = sgjlProvider();
    $minor = User::factory()->create(['dob' => now()->subYears(15)->toDateString()]);
    $guardian = User::factory()->adult()->create();
    Guardianship::query()->create(['guardian_id' => $guardian->id, 'ward_id' => $minor->id, 'ward_was_minor_at_creation' => true]);
    [$group, $session, $counsellorUser] = sgjlGroup([$minor]);
    $participant = sgjlInCall($session, $minor);
    $this->actingAs($guardian)->postJson(route('group.therapies.video_consent.grant', ['groupTherapyId' => $group->id]), ['wardId' => $minor->id, 'scope' => 'group', 'level' => 'SPEAK'])
        ->assertOk();
    sgjlPost($this, 'grant_speaking', $session, $counsellorUser, $minor)->assertOk();

    $this->actingAs($guardian)->patchJson(route('group.therapies.video_consent.level', ['groupTherapyId' => $group->id, 'consentId' => VideoConsent::query()->sole()->id]), ['level' => 'WATCH'])
        ->assertOk();

    expect($participant->speakingGrants()->sole()->revocation_reason)->toBe(SpeakingPermissionRevocationReasonEnum::guardian_consent->value)
        ->and(end($provider->capabilities))->toBe([$minor->id, false, false])
        ->and($provider->removed)->toBe([])
        ->and($participant->fresh()->left_at)->toBeNull();
});
