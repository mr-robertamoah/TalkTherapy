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
use Illuminate\Support\Facades\Log;

// SCRUM-496: a counsellor's grant or revoke of someone's speaking permission, and the idle sweep, run
// under that person's join lock (VideoJoinLock), so neither can interleave with their join or
// automatic rejoin. The lock is taken at the entry points only -- the removals that already hold it
// and revoke inside it must keep working (the lock isn't re-entrant). Every test waits 0 s for the
// lock, so a self-deadlock shows up as a 409 or a skipped revoke, never a hang.

function sgjlProvider(bool $failsToMute = false): object
{
    $provider = new class($failsToMute) implements VideoProviderInterface
    {
        public array $capabilities = [];

        public array $removed = [];

        public function __construct(private bool $failsToMute) {}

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
            if ($this->failsToMute && ! $canSendAudio) {
                throw new RuntimeException('provider down');
            }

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

// The serialization itself is what the 409 tests above prove: a grant or revoke can't run while the
// member's join holds the lock, so a rejoin lands either wholly before or wholly after it. This one
// pins the outcome when the rejoin lands first.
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
    $carried = $newRow->currentSpeakingGrant();
    expect($newRow->id)->not->toBe($oldGrant->video_session_participant_id)
        // SCRUM-497: the rejoin carried the floor onto the new row.
        ->and($carried?->carried_from_grant_id)->toBe($oldGrant->id)
        ->and($oldGrant->fresh()->revocation_reason)->toBe(SpeakingPermissionRevocationReasonEnum::rejoined->value);
    $provider->capabilities = [];

    sgjlPost($this, 'revoke_speaking', $session, $counsellorUser, $member)->assertOk();

    expect($carried->fresh()->revocation_reason)->toBe(SpeakingPermissionRevocationReasonEnum::manual->value)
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

// Security review M1: a rejoin leaves the replaced row's grant open, and a reused Chime attendee may
// still carry its send rights -- so closing it for the idle sweep or a guardian's "watch only" mutes
// the live join too.

// The browser rejoining by itself: the old row closed, a new one opened (JoinVideoSessionAction).
function sgjlRejoin(Session $session, VideoSessionParticipant $oldRow): VideoSessionParticipant
{
    $oldRow->update(['left_at' => now()]);

    return sgjlInCall($session, User::find($oldRow->participant_id));
}

// A minor in a group with consent to speak, given the floor, who then rejoined.
function sgjlMinorWithFloorAfterRejoin($test): array
{
    $minor = User::factory()->create(['dob' => now()->subYears(15)->toDateString()]);
    $guardian = User::factory()->adult()->create();
    Guardianship::query()->create(['guardian_id' => $guardian->id, 'ward_id' => $minor->id, 'ward_was_minor_at_creation' => true]);
    [$group, $session, $counsellorUser] = sgjlGroup([$minor]);
    $oldRow = sgjlInCall($session, $minor);
    $test->actingAs($guardian)->postJson(route('group.therapies.video_consent.grant', ['groupTherapyId' => $group->id]), ['wardId' => $minor->id, 'scope' => 'group', 'level' => 'SPEAK'])
        ->assertOk();
    sgjlPost($test, 'grant_speaking', $session, $counsellorUser, $minor)->assertOk();
    $newRow = sgjlRejoin($session, $oldRow);

    return compact('minor', 'guardian', 'group', 'session', 'oldRow', 'newRow');
}

function sgjlDowngradeToWatch($test, User $guardian, GroupTherapy $group)
{
    return $test->actingAs($guardian)->patchJson(route('group.therapies.video_consent.level', ['groupTherapyId' => $group->id, 'consentId' => VideoConsent::query()->sole()->id]), ['level' => 'WATCH']);
}

test('the idle sweep closing a floor left on a replaced join mutes the live join and tells the call', function () {
    Event::fake([SpeakingPermissionChangedEvent::class]);
    config(['video.speaking_grant_idle_timeout' => 300]);
    $provider = sgjlProvider();
    $member = User::factory()->adult()->create();
    [, $session, $counsellorUser] = sgjlGroup([$member]);
    $this->actingAs($member)->postJson(route('sessions.video.join', ['sessionId' => $session->id]))->assertOk();
    sgjlPost($this, 'grant_speaking', $session, $counsellorUser, $member)->assertOk();
    // SCRUM-497: their own join (a reload), so the floor isn't carried -- an automatic rejoin would carry it.
    $this->actingAs($member)->postJson(route('sessions.video.join', ['sessionId' => $session->id]))->assertOk();
    $provider->capabilities = [];

    $this->travel(301)->seconds();
    ExpireIdleSpeakingGrantsAction::new()->execute();

    expect(VideoSessionSpeakingGrant::query()->sole()->revocation_reason)->toBe(SpeakingPermissionRevocationReasonEnum::idle_auto_expiry->value)
        ->and($provider->capabilities)->toBe([[$member->id, false, false]]);
    Event::assertDispatched(SpeakingPermissionChangedEvent::class, fn ($event) => $event->broadcastWith()['canSendAudio'] === false
        && $event->broadcastWith()['reason'] === SpeakingPermissionRevocationReasonEnum::idle_auto_expiry->value);
});

test('a floor left on a replaced join stays open for the next sweep when the provider can\'t mute the live join', function () {
    config(['video.speaking_grant_idle_timeout' => 300]);
    $member = User::factory()->adult()->create();
    [, $session, $counsellorUser] = sgjlGroup([$member]);
    $grant = sgjlGrantRow(sgjlInCall($session, $member), $counsellorUser, ['granted_at' => now()->subHour(), 'last_activity_at' => now()->subSeconds(301)]);
    sgjlRejoin($session, $grant->videoSessionParticipant);
    sgjlProvider(failsToMute: true);

    ExpireIdleSpeakingGrantsAction::new()->execute();

    expect($grant->fresh()->isActive())->toBeTrue();
});

test('the idle sweep closing a floor on a replaced join leaves a live join with its own floor alone', function () {
    config(['video.speaking_grant_idle_timeout' => 300]);
    $provider = sgjlProvider();
    $member = User::factory()->adult()->create();
    [, $session, $counsellorUser] = sgjlGroup([$member]);
    $staleGrant = sgjlGrantRow(sgjlInCall($session, $member), $counsellorUser, ['granted_at' => now()->subHour(), 'last_activity_at' => now()->subSeconds(301)]);
    $liveGrant = sgjlGrantRow(sgjlRejoin($session, $staleGrant->videoSessionParticipant), $counsellorUser);

    ExpireIdleSpeakingGrantsAction::new()->execute();

    expect($staleGrant->fresh()->isActive())->toBeFalse()
        ->and($liveGrant->fresh()->isActive())->toBeTrue()
        ->and($provider->capabilities)->toBe([]);
});

test('a guardian going down to watch only mutes a minor whose floor was left on a replaced join, told as a plain revoke', function () {
    Event::fake([SpeakingPermissionChangedEvent::class]);
    $provider = sgjlProvider();
    $data = sgjlMinorWithFloorAfterRejoin($this);
    $provider->capabilities = [];

    sgjlDowngradeToWatch($this, $data['guardian'], $data['group'])->assertOk();

    expect($data['oldRow']->speakingGrants()->sole()->revocation_reason)->toBe(SpeakingPermissionRevocationReasonEnum::guardian_consent->value)
        ->and($provider->capabilities)->toBe([[$data['minor']->id, false, false]])
        ->and($provider->removed)->toBe([])
        ->and($data['newRow']->fresh()->left_at)->toBeNull();
    // Never that a guardian decided it: that would tell the group the participant is under 18.
    Event::assertDispatched(SpeakingPermissionChangedEvent::class, fn ($event) => $event->broadcastWith()['canSendAudio'] === false
        && $event->broadcastWith()['reason'] === SpeakingPermissionRevocationReasonEnum::manual->value);
});

test('a minor whose floor was left on a replaced join is taken out when the provider can\'t mute them', function () {
    Event::fake([SpeakingPermissionChangedEvent::class]);
    sgjlProvider();
    $data = sgjlMinorWithFloorAfterRejoin($this);
    $failing = sgjlProvider(failsToMute: true);

    sgjlDowngradeToWatch($this, $data['guardian'], $data['group'])->assertOk();

    expect($failing->removed)->toBe([$data['minor']->id])
        ->and($data['newRow']->fresh()->removed_at)->not->toBeNull();
});

// Security review L1: a skip is logged, and a grant long past its idle deadline is no longer skipped.
test('the sweep logs a member it skips for a busy join lock', function () {
    config(['video.speaking_grant_idle_timeout' => 300]);
    sgjlProvider();
    $member = User::factory()->adult()->create();
    [, $session, $counsellorUser] = sgjlGroup([$member]);
    $grant = sgjlGrantRow(sgjlInCall($session, $member), $counsellorUser, ['granted_at' => now()->subHour(), 'last_activity_at' => now()->subSeconds(301)]);
    sgjlHoldJoinLock($session, $member);
    Log::spy();

    ExpireIdleSpeakingGrantsAction::new()->execute();

    Log::shouldHaveReceived('warning')->once()->withArgs(fn ($message, $context) => $context === ['grantId' => $grant->id, 'userId' => $member->id]);
    expect($grant->fresh()->isActive())->toBeTrue();
});

test('a grant more than twice the timeout past its idle deadline waits for the lock instead of being skipped', function () {
    config(['video.speaking_grant_idle_timeout' => 300]);
    sgjlProvider();
    $member = User::factory()->adult()->create();
    [, $session, $counsellorUser] = sgjlGroup([$member]);
    $grant = sgjlGrantRow(sgjlInCall($session, $member), $counsellorUser, ['granted_at' => now()->subHour(), 'last_activity_at' => now()->subSeconds(901)]);
    $joining = sgjlHoldJoinLock($session, $member);
    Log::spy();

    // Waited for (0 s here) and timed out: a failure to log, not a skip.
    ExpireIdleSpeakingGrantsAction::new()->execute();

    Log::shouldNotHaveReceived('warning');
    Log::shouldHaveReceived('error')->once()->withArgs(fn ($message, $context) => $context['grantId'] === $grant->id);

    // Once the lock is free within the wait, it expires.
    $joining->release();
    ExpireIdleSpeakingGrantsAction::new()->execute();
    expect($grant->fresh()->revocation_reason)->toBe(SpeakingPermissionRevocationReasonEnum::idle_auto_expiry->value);
});
