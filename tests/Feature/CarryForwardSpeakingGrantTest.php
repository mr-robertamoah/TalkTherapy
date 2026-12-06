<?php

use App\Actions\Video\CarryForwardSpeakingGrantAction;
use App\Actions\Video\EndVideoSessionAction;
use App\Actions\Video\EnsureMemberMayBeGrantedSpeakingAction;
use App\Actions\Video\ExpireIdleSpeakingGrantsAction;
use App\Actions\Video\RemovePersonFromLiveCallsAction;
use App\Actions\Video\ResumeCarriedSpeakingGrantAction;
use App\Contracts\VideoProviderInterface;
use App\Enums\SessionStatusEnum;
use App\Enums\SpeakingPermissionRevocationReasonEnum;
use App\Enums\TherapyStatusEnum;
use App\Events\SpeakingPermissionChangedEvent;
use App\Events\VideoSessionStatusChangedEvent;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\Guardianship;
use App\Models\Session;
use App\Models\User;
use App\Models\VideoConsent;
use App\Models\VideoSession;
use App\Models\VideoSessionParticipant;
use App\Models\VideoSessionSpeakingGrant;
use App\Services\Fake\FakeVideoProvider;
use App\Support\VideoParticipantKey;
use Illuminate\Support\Facades\Event;

// SCRUM-497 (TT-3.3-follow-up-1b): a receive-only group member's floor is carried across an AUTOMATIC rejoin
// (CarryForwardSpeakingGrantAction, in the join), minors included with their consent to speak checked again -- and
// only then. The rejoin's token stays receive-only (the user's decision D5); the browser gets the floor back from the
// resume endpoint once connected. Everything goes through the real HTTP routes with the fake provider adapter, which
// records the send rights each token was minted with (`canSend`), every live capability change and every eject.

function cfsgProvider(): object
{
    config(['video.provider' => 'fake', 'video.join_lock_wait_seconds' => 0]);

    $provider = new class extends FakeVideoProvider
    {
        // Per user id: the credentials of their latest join.
        public array $credentials = [];

        public array $capabilities = [];

        public array $removed = [];

        public int $mintFailures = 0;

        public bool $failsToMute = false;

        public bool $failsToUnmute = false;

        public function createParticipantCredentials(VideoSession $videoSession, User $user, string $displayName, bool $receiveOnly = false, bool $canSendVideo = true): array
        {
            if ($this->mintFailures > 0) {
                $this->mintFailures--;

                throw new RuntimeException('provider down');
            }

            return $this->credentials[$user->id] = parent::createParticipantCredentials($videoSession, $user, $displayName, $receiveOnly, $canSendVideo);
        }

        public function removeParticipant(VideoSession $videoSession, User $user): void
        {
            parent::removeParticipant($videoSession, $user);
            $this->removed[] = $user->id;
        }

        public function updateParticipantCapabilities(VideoSession $videoSession, User $user, bool $canSendAudio, bool $canSendVideo): void
        {
            if ($canSendAudio ? $this->failsToUnmute : $this->failsToMute) {
                throw new RuntimeException('provider down');
            }

            parent::updateParticipantCapabilities($videoSession, $user, $canSendAudio, $canSendVideo);
            $this->capabilities[] = [$user->id, $canSendAudio, $canSendVideo];
        }
    };
    app()->instance(VideoProviderInterface::class, $provider);

    return $provider;
}

// A live group session with one active counsellor and the given members (an anonymous membership for $anonymous).
function cfsgGroup(array $members, array $anonymous = []): array
{
    $counsellorUser = User::factory()->adult()->create();
    $counsellor = Counsellor::factory()->create(['user_id' => $counsellorUser->id, 'verified_at' => now()]);
    $group = GroupTherapy::factory()->create([
        'addedby_type' => User::class, 'addedby_id' => User::factory()->adult()->create()->id,
        'public' => true, 'anonymous' => false, 'status' => TherapyStatusEnum::in_session->value,
    ]);
    $group->counsellors()->attach($counsellor->id, ['state' => 'ACTIVE', 'role' => 'NORMAL']);
    foreach ([...$members, ...$anonymous] as $member) {
        $group->allMemberships()->attach($member->id, ['anonymous' => in_array($member, $anonymous, true), 'was_minor_at_join' => ! $member->isAdult()]);
    }
    $session = Session::factory()->create([
        'for_type' => GroupTherapy::class, 'for_id' => $group->id, 'status' => SessionStatusEnum::in_session->value,
        'type' => 'ONLINE', 'start_time' => now()->subMinutes(5), 'end_time' => now()->addHour(),
    ]);

    return [$group, $session, $counsellorUser];
}

function cfsgJoin($test, Session $session, User $user, ?int $rejoinVideoSessionId = null)
{
    return $test->actingAs($user)->postJson(
        route('sessions.video.join', ['sessionId' => $session->id]),
        $rejoinVideoSessionId ? ['rejoin' => true, 'videoSessionId' => $rejoinVideoSessionId] : [],
    );
}

function cfsgResume($test, Session $session, User $user)
{
    return $test->actingAs($user)->postJson(route('sessions.video.speaking.resume', ['sessionId' => $session->id]));
}

function cfsgPost($test, string $action, Session $session, User $actingUser, User $target)
{
    return $test->actingAs($actingUser)->postJson(route("sessions.video.participants.{$action}", [
        'sessionId' => $session->id,
        'participantKey' => VideoParticipantKey::for($session->id, $target->id),
    ]));
}

// $member joins, and the counsellor gives them the floor.
function cfsgWithFloor($test, Session $session, User $counsellorUser, User $member): array
{
    $videoSessionId = cfsgJoin($test, $session, $member)->assertOk()->json('videoSessionId');
    cfsgPost($test, 'grant_speaking', $session, $counsellorUser, $member)->assertOk();

    return [$videoSessionId, VideoSessionSpeakingGrant::query()->latest('id')->first()];
}

// An under-18 in a group, with a guardian's consent to speak there.
function cfsgMinor($test): array
{
    $minor = User::factory()->create(['dob' => now()->subYears(15)->toDateString()]);
    $guardian = User::factory()->adult()->create();
    Guardianship::query()->create(['guardian_id' => $guardian->id, 'ward_id' => $minor->id, 'ward_was_minor_at_creation' => true]);
    [$group, $session, $counsellorUser] = cfsgGroup([$minor]);
    $test->actingAs($guardian)->postJson(route('group.therapies.video_consent.grant', ['groupTherapyId' => $group->id]), ['wardId' => $minor->id, 'scope' => 'group', 'level' => 'SPEAK'])
        ->assertOk();

    return [$minor, $guardian, $group, $session, $counsellorUser];
}

function cfsgAssertRevokeTold(string $reason): void
{
    Event::assertDispatched(SpeakingPermissionChangedEvent::class, fn ($event) => $event->broadcastWith()['canSendAudio'] === false
        && $event->broadcastWith()['reason'] === $reason);
}

// A rejoin's (or join's) response: minted and described receive-only. $carried: whether it carried a floor.
function cfsgAssertJoinedReceiveOnly($response, object $provider, User $member, bool $carried = false): void
{
    $response->assertOk()
        ->assertJsonPath('participant.receiveOnly', true)
        ->assertJsonPath('participant.canSendAudio', false)
        ->assertJsonPath('participant.canSendVideo', false)
        ->assertJsonPath('participant.speakingGrantCarried', $carried);
    expect($provider->credentials[$member->id]['canSend'])->toBe(['audio' => false, 'video' => false]);

    if (! $carried) {
        $response->assertJsonPath('participant.speakingGrantIdleRemaining', null);
        expect(VideoSessionSpeakingGrant::query()->whereNotNull('carried_from_grant_id')->exists())->toBeFalse();
    }
}

beforeEach(function () {
    config(['video.speaking_grant_idle_timeout' => 300]);
});

test('an automatic rejoin carries the floor: old grant closed as rejoined, same granter and idle clock, token still receive-only', function () {
    $this->freezeSecond();
    $provider = cfsgProvider();
    $member = User::factory()->adult()->create();
    [, $session, $counsellorUser] = cfsgGroup([$member]);
    [$videoSessionId, $oldGrant] = cfsgWithFloor($this, $session, $counsellorUser, $member);
    $provider->capabilities = [];
    $this->travel(100)->seconds();
    Event::fake([SpeakingPermissionChangedEvent::class]);

    $response = cfsgJoin($this, $session, $member, $videoSessionId);

    cfsgAssertJoinedReceiveOnly($response, $provider, $member, carried: true);
    $response->assertJsonPath('participant.canRaiseHand', false)
        ->assertJsonPath('participant.speakingGrantIdleRemaining', 200);
    $carried = VideoSession::find($videoSessionId)->activeParticipantFor($member->id)->currentSpeakingGrant();
    $oldGrant->refresh();
    expect($oldGrant->revocation_reason)->toBe(SpeakingPermissionRevocationReasonEnum::rejoined->value)
        ->and($oldGrant->revoked_by_user_id)->toBeNull()
        ->and($carried->carried_from_grant_id)->toBe($oldGrant->id)
        ->and($carried->carriedFrom->is($oldGrant))->toBeTrue()
        ->and($carried->granted_by_user_id)->toBe($counsellorUser->id)
        ->and($carried->granted_at->equalTo(now()))->toBeTrue()
        ->and($carried->last_activity_at->equalTo($oldGrant->last_activity_at))->toBeTrue()
        ->and($provider->capabilities)->toBe([])
        ->and(VideoSessionSpeakingGrant::query()->whereNull('revoked_at')->count())->toBe(1);
    Event::assertNotDispatched(SpeakingPermissionChangedEvent::class);

    // A counsellor joining now sees them as holding the floor (and can revoke it).
    $counsellorJoin = cfsgJoin($this, $session, $counsellorUser)->assertOk();
    expect($counsellorJoin->json('participant.speakerKeys'))->toBe([VideoParticipantKey::for($session->id, $member->id)]);
});

test('once connected, the member resumes the carried floor: the provider lets them speak and the call is told', function () {
    $this->freezeSecond();
    $provider = cfsgProvider();
    $member = User::factory()->adult()->create();
    [, $session, $counsellorUser] = cfsgGroup([$member]);
    [$videoSessionId] = cfsgWithFloor($this, $session, $counsellorUser, $member);
    $this->travel(100)->seconds();
    cfsgJoin($this, $session, $member, $videoSessionId)->assertOk();
    $provider->capabilities = [];
    Event::fake([SpeakingPermissionChangedEvent::class]);

    cfsgResume($this, $session, $member)->assertOk()
        ->assertExactJson(['canSendAudio' => true, 'canSendVideo' => true, 'speakingGrantIdleRemaining' => 200]);

    expect($provider->capabilities)->toBe([[$member->id, true, true]]);
    Event::assertDispatched(SpeakingPermissionChangedEvent::class, fn ($event) => $event->broadcastWith()['canSendAudio'] === true
        && $event->broadcastWith()['canSendVideo'] === true
        && $event->broadcastWith()['reason'] === null);
});

test('an anonymous member resumes a carried floor with audio only', function () {
    $provider = cfsgProvider();
    $member = User::factory()->adult()->create();
    [, $session, $counsellorUser] = cfsgGroup([], [$member]);
    [$videoSessionId] = cfsgWithFloor($this, $session, $counsellorUser, $member);
    cfsgJoin($this, $session, $member, $videoSessionId)->assertOk()->assertJsonPath('participant.isAnonymous', true);
    expect($provider->credentials[$member->id]['canSend'])->toBe(['audio' => false, 'video' => false]);
    $provider->capabilities = [];

    cfsgResume($this, $session, $member)->assertOk()->assertJsonPath('canSendAudio', true)->assertJsonPath('canSendVideo', false);

    expect($provider->capabilities)->toBe([[$member->id, true, false]]);
});

test('resume is the same quiet no-op whenever there is no usable carried floor', function () {
    $provider = cfsgProvider();
    $member = User::factory()->adult()->create();
    [, $session, $counsellorUser] = cfsgGroup([$member]);
    $nothing = ['canSendAudio' => false, 'canSendVideo' => false, 'speakingGrantIdleRemaining' => null];

    // Not in the call; in it with no floor; with a counsellor's own grant (not carried).
    cfsgResume($this, $session, $member)->assertOk()->assertExactJson($nothing);
    [$videoSessionId, $grant] = cfsgWithFloor($this, $session, $counsellorUser, $member);
    $provider->capabilities = [];
    cfsgResume($this, $session, $member)->assertOk()->assertExactJson($nothing);

    // A carried floor that went idle: left for the sweep, not resumed.
    cfsgJoin($this, $session, $member, $videoSessionId)->assertOk();
    $this->travel(301)->seconds();
    cfsgResume($this, $session, $member)->assertOk()->assertExactJson($nothing);

    expect($provider->capabilities)->toBe([])
        ->and(VideoSessionSpeakingGrant::query()->whereNull('revoked_at')->sole()->carried_from_grant_id)->toBe($grant->id);
});

test('resume asks again: a minor whose consent went down to "watch only" since the rejoin is muted, never resumed', function () {
    $provider = cfsgProvider();
    [$minor, , , $session, $counsellorUser] = cfsgMinor($this);
    [$videoSessionId] = cfsgWithFloor($this, $session, $counsellorUser, $minor);
    cfsgJoin($this, $session, $minor, $videoSessionId)->assertOk()->assertJsonPath('participant.speakingGrantCarried', true);
    $carried = VideoSessionSpeakingGrant::query()->whereNull('revoked_at')->sole();
    VideoConsent::query()->sole()->update(['level' => 'WATCH']);
    $provider->capabilities = [];
    Event::fake([SpeakingPermissionChangedEvent::class]);

    cfsgResume($this, $session, $minor)->assertOk()->assertJsonPath('canSendAudio', false);

    expect($carried->fresh()->revocation_reason)->toBe(SpeakingPermissionRevocationReasonEnum::guardian_consent->value)
        ->and($provider->capabilities)->toBe([[$minor->id, false, false]]);
    cfsgAssertRevokeTold(SpeakingPermissionRevocationReasonEnum::manual->value);
});

// Closed, then muted at the provider best effort (security re-review L1): a reused Chime attendee may still carry send
// rights, and a successful mute tells the call as a plain revoke.
test('a floor given by someone no longer a counsellor of the group is neither carried nor resumed, and is muted', function (string $when) {
    $provider = cfsgProvider();
    $member = User::factory()->adult()->create();
    [$group, $session, $counsellorUser] = cfsgGroup([$member]);
    [$videoSessionId] = cfsgWithFloor($this, $session, $counsellorUser, $member);
    $leaveGroup = fn () => $group->counsellors()->updateExistingPivot($counsellorUser->counsellor->id, ['state' => 'INACTIVE']);
    $provider->capabilities = [];
    Event::fake([SpeakingPermissionChangedEvent::class]);
    if ($when === 'before the rejoin') {
        $leaveGroup();
    }
    $response = cfsgJoin($this, $session, $member, $videoSessionId)->assertOk();
    if ($when === 'before the resume') {
        $leaveGroup();
    }

    cfsgResume($this, $session, $member)->assertOk()->assertJsonPath('canSendAudio', false);

    $response->assertJsonPath('participant.speakingGrantCarried', $when === 'before the resume');
    expect(VideoSessionSpeakingGrant::query()->latest('id')->first()->revocation_reason)->toBe(SpeakingPermissionRevocationReasonEnum::manual->value)
        ->and(VideoSessionSpeakingGrant::query()->whereNull('revoked_at')->exists())->toBeFalse()
        ->and($provider->capabilities)->toBe([[$member->id, false, false]]);
    cfsgAssertRevokeTold(SpeakingPermissionRevocationReasonEnum::manual->value);
})->with(['before the rejoin', 'before the resume']);

test('a floor already resumed, whose granter is then no longer a counsellor, is closed and muted on the next resume', function () {
    $provider = cfsgProvider();
    $member = User::factory()->adult()->create();
    [$group, $session, $counsellorUser] = cfsgGroup([$member]);
    [$videoSessionId] = cfsgWithFloor($this, $session, $counsellorUser, $member);
    cfsgJoin($this, $session, $member, $videoSessionId)->assertOk();
    cfsgResume($this, $session, $member)->assertOk()->assertJsonPath('canSendAudio', true);
    $carried = VideoSessionSpeakingGrant::query()->whereNull('revoked_at')->sole();
    $group->counsellors()->updateExistingPivot($counsellorUser->counsellor->id, ['state' => 'INACTIVE']);
    $provider->capabilities = [];

    cfsgResume($this, $session, $member)->assertOk()->assertJsonPath('canSendAudio', false);

    expect($carried->fresh()->revocation_reason)->toBe(SpeakingPermissionRevocationReasonEnum::manual->value)
        ->and($provider->capabilities)->toBe([[$member->id, false, false]]);
});

test('a resume the provider can\'t apply is muted, then the carried floor closed, and says so calmly', function () {
    $provider = cfsgProvider();
    $member = User::factory()->adult()->create();
    [, $session, $counsellorUser] = cfsgGroup([$member]);
    [$videoSessionId] = cfsgWithFloor($this, $session, $counsellorUser, $member);
    cfsgJoin($this, $session, $member, $videoSessionId)->assertOk();
    $carried = VideoSessionSpeakingGrant::query()->whereNull('revoked_at')->sole();
    $provider->failsToUnmute = true;
    $provider->capabilities = [];
    Event::fake([SpeakingPermissionChangedEvent::class]);

    cfsgResume($this, $session, $member)->assertStatus(502)->assertJsonPath('message', ResumeCarriedSpeakingGrantAction::COULD_NOT_RESUME);

    expect($carried->fresh()->revocation_reason)->toBe(SpeakingPermissionRevocationReasonEnum::manual->value)
        ->and($provider->capabilities)->toBe([[$member->id, false, false]]);
    cfsgAssertRevokeTold(SpeakingPermissionRevocationReasonEnum::manual->value);
});

test('repeated rejoins never refresh the idle clock, and the sweep expires a carried floor from it', function () {
    Event::fake([SpeakingPermissionChangedEvent::class]);
    $this->freezeSecond();
    $provider = cfsgProvider();
    $member = User::factory()->adult()->create();
    [, $session, $counsellorUser] = cfsgGroup([$member]);
    [$videoSessionId, $grant] = cfsgWithFloor($this, $session, $counsellorUser, $member);
    $lastActivity = $grant->last_activity_at;

    $this->travel(100)->seconds();
    cfsgJoin($this, $session, $member, $videoSessionId)->assertOk()->assertJsonPath('participant.speakingGrantIdleRemaining', 200);
    $this->travel(100)->seconds();
    cfsgJoin($this, $session, $member, $videoSessionId)->assertOk()->assertJsonPath('participant.speakingGrantIdleRemaining', 100);

    $carried = VideoSessionSpeakingGrant::query()->whereNull('revoked_at')->sole();
    expect($carried->last_activity_at->equalTo($lastActivity))->toBeTrue()
        ->and($carried->carriedFrom->carried_from_grant_id)->toBe($grant->id);

    $provider->capabilities = [];
    $this->travel(101)->seconds();
    ExpireIdleSpeakingGrantsAction::new()->execute();

    // On the live row, so the sweep mutes the live join itself.
    expect($carried->fresh()->revocation_reason)->toBe(SpeakingPermissionRevocationReasonEnum::idle_auto_expiry->value)
        ->and($provider->capabilities)->toBe([[$member->id, false, false]]);
    cfsgAssertRevokeTold(SpeakingPermissionRevocationReasonEnum::idle_auto_expiry->value);
});

test('a minor with consent to speak keeps the floor across a rejoin; a later "watch only" takes the carried floor away', function () {
    Event::fake([SpeakingPermissionChangedEvent::class]);
    $provider = cfsgProvider();
    [$minor, $guardian, $group, $session, $counsellorUser] = cfsgMinor($this);
    [$videoSessionId] = cfsgWithFloor($this, $session, $counsellorUser, $minor);

    cfsgJoin($this, $session, $minor, $videoSessionId)->assertOk()->assertJsonPath('participant.speakingGrantCarried', true);
    cfsgResume($this, $session, $minor)->assertOk()->assertJsonPath('canSendAudio', true);
    $carried = VideoSessionSpeakingGrant::query()->whereNull('revoked_at')->sole();
    $provider->capabilities = [];

    $this->actingAs($guardian)->patchJson(route('group.therapies.video_consent.level', ['groupTherapyId' => $group->id, 'consentId' => VideoConsent::query()->sole()->id]), ['level' => 'WATCH'])
        ->assertOk();

    // The carried grant is the live row's own: closing it mutes once, told as a plain revoke.
    expect($carried->fresh()->revocation_reason)->toBe(SpeakingPermissionRevocationReasonEnum::guardian_consent->value)
        ->and($provider->capabilities)->toBe([[$minor->id, false, false]]);
    cfsgAssertRevokeTold(SpeakingPermissionRevocationReasonEnum::manual->value);
});

test('a person\'s own join never carries the floor; the grant left behind is the idle sweep\'s to close, muting the live join', function () {
    Event::fake([SpeakingPermissionChangedEvent::class]);
    $provider = cfsgProvider();
    $member = User::factory()->adult()->create();
    [, $session, $counsellorUser] = cfsgGroup([$member]);
    [, $grant] = cfsgWithFloor($this, $session, $counsellorUser, $member);

    cfsgAssertJoinedReceiveOnly(cfsgJoin($this, $session, $member)->assertJsonPath('participant.canRaiseHand', true), $provider, $member);
    expect($grant->fresh()->isActive())->toBeTrue();

    $provider->capabilities = [];
    $this->travel(301)->seconds();
    ExpireIdleSpeakingGrantsAction::new()->execute();

    expect($grant->fresh()->revocation_reason)->toBe(SpeakingPermissionRevocationReasonEnum::idle_auto_expiry->value)
        ->and($provider->capabilities)->toBe([[$member->id, false, false]]);
    cfsgAssertRevokeTold(SpeakingPermissionRevocationReasonEnum::idle_auto_expiry->value);
});

test('a reload and then an automatic rejoin carries nothing', function () {
    $provider = cfsgProvider();
    $member = User::factory()->adult()->create();
    [, $session, $counsellorUser] = cfsgGroup([$member]);
    [$videoSessionId, $grant] = cfsgWithFloor($this, $session, $counsellorUser, $member);
    $this->travel(1)->seconds();
    // The reload: their own join, which leaves the floor where it was (SCRUM-496's backstop).
    cfsgJoin($this, $session, $member)->assertOk();
    $this->travel(1)->seconds();

    cfsgAssertJoinedReceiveOnly(cfsgJoin($this, $session, $member, $videoSessionId), $provider, $member);

    expect($grant->fresh()->isActive())->toBeTrue();
});

test('leaving gives up the floor, so a forged rejoin afterwards carries nothing', function () {
    Event::fake([SpeakingPermissionChangedEvent::class]);
    $provider = cfsgProvider();
    $member = User::factory()->adult()->create();
    [, $session, $counsellorUser] = cfsgGroup([$member]);
    [$videoSessionId, $grant] = cfsgWithFloor($this, $session, $counsellorUser, $member);
    $provider->capabilities = [];

    $this->actingAs($member)->postJson(route('sessions.video.leave', ['sessionId' => $session->id]))->assertOk();

    expect($grant->fresh()->revocation_reason)->toBe(SpeakingPermissionRevocationReasonEnum::left->value)
        ->and($provider->capabilities)->toBe([[$member->id, false, false]]);
    cfsgAssertRevokeTold(SpeakingPermissionRevocationReasonEnum::left->value);

    cfsgAssertJoinedReceiveOnly(cfsgJoin($this, $session, $member, $videoSessionId), $provider, $member);
});

test('a forged rejoin after leaving carries nothing even from a grant leaving didn\'t close', function () {
    $provider = cfsgProvider();
    $member = User::factory()->adult()->create();
    [, $session, $counsellorUser] = cfsgGroup([$member]);
    [$videoSessionId, $grant] = cfsgWithFloor($this, $session, $counsellorUser, $member);
    // A row closed as before SCRUM-497's Leave change, its grant still open.
    $grant->videoSessionParticipant->update(['left_at' => now()]);
    $this->travel(1)->seconds();

    cfsgAssertJoinedReceiveOnly(cfsgJoin($this, $session, $member, $videoSessionId), $provider, $member);
});

test('a rejoin after being removed is refused; the removal already closed the floor and told the call', function () {
    Event::fake([SpeakingPermissionChangedEvent::class]);
    cfsgProvider();
    $member = User::factory()->adult()->create();
    [, $session, $counsellorUser] = cfsgGroup([$member]);
    [$videoSessionId, $grant] = cfsgWithFloor($this, $session, $counsellorUser, $member);
    cfsgPost($this, 'remove', $session, $counsellorUser, $member)->assertOk();

    cfsgJoin($this, $session, $member, $videoSessionId)->assertStatus(422)->assertJsonPath('rejoinRefused', 'removed');

    expect($grant->fresh()->revocation_reason)->toBe(SpeakingPermissionRevocationReasonEnum::participant_removed->value)
        ->and(VideoSessionSpeakingGrant::query()->count())->toBe(1);
    cfsgAssertRevokeTold(SpeakingPermissionRevocationReasonEnum::participant_removed->value);
});

test('a floor revoked during the gap is not carried', function () {
    Event::fake([SpeakingPermissionChangedEvent::class]);
    $provider = cfsgProvider();
    $member = User::factory()->adult()->create();
    [, $session, $counsellorUser] = cfsgGroup([$member]);
    [$videoSessionId, $grant] = cfsgWithFloor($this, $session, $counsellorUser, $member);
    cfsgPost($this, 'revoke_speaking', $session, $counsellorUser, $member)->assertOk();

    cfsgAssertJoinedReceiveOnly(cfsgJoin($this, $session, $member, $videoSessionId)->assertJsonPath('participant.canRaiseHand', true), $provider, $member);

    expect($grant->fresh()->revocation_reason)->toBe(SpeakingPermissionRevocationReasonEnum::manual->value);
    cfsgAssertRevokeTold(SpeakingPermissionRevocationReasonEnum::manual->value);
});

test('a revoke while the member is between joins closes the floor, so the next rejoin carries nothing', function () {
    $provider = cfsgProvider();
    $member = User::factory()->adult()->create();
    [, $session, $counsellorUser] = cfsgGroup([$member]);
    [$videoSessionId, $grant] = cfsgWithFloor($this, $session, $counsellorUser, $member);
    $grant->videoSessionParticipant->update(['left_at' => now()]);
    $provider->capabilities = [];

    cfsgPost($this, 'revoke_speaking', $session, $counsellorUser, $member)->assertOk();

    $grant->refresh();
    expect($grant->revocation_reason)->toBe(SpeakingPermissionRevocationReasonEnum::manual->value)
        ->and($grant->revoked_by_user_id)->toBe($counsellorUser->id)
        ->and($provider->capabilities)->toBe([]);
});

test('a mint failure, then a revoke, then a rejoin carries nothing', function () {
    $provider = cfsgProvider();
    $member = User::factory()->adult()->create();
    [, $session, $counsellorUser] = cfsgGroup([$member]);
    [$videoSessionId, $grant] = cfsgWithFloor($this, $session, $counsellorUser, $member);
    $provider->mintFailures = 1;
    cfsgJoin($this, $session, $member, $videoSessionId)->assertStatus(502);

    cfsgPost($this, 'revoke_speaking', $session, $counsellorUser, $member)->assertOk();
    cfsgAssertJoinedReceiveOnly(cfsgJoin($this, $session, $member, $videoSessionId), $provider, $member);

    expect($grant->fresh()->revocation_reason)->toBe(SpeakingPermissionRevocationReasonEnum::manual->value);
});

test('a floor the idle sweep expired during the gap is not carried', function () {
    Event::fake([SpeakingPermissionChangedEvent::class]);
    $provider = cfsgProvider();
    $member = User::factory()->adult()->create();
    [, $session, $counsellorUser] = cfsgGroup([$member]);
    [$videoSessionId, $grant] = cfsgWithFloor($this, $session, $counsellorUser, $member);
    $this->travel(301)->seconds();
    ExpireIdleSpeakingGrantsAction::new()->execute();

    cfsgAssertJoinedReceiveOnly(cfsgJoin($this, $session, $member, $videoSessionId), $provider, $member);

    expect($grant->fresh()->revocation_reason)->toBe(SpeakingPermissionRevocationReasonEnum::idle_auto_expiry->value);
    cfsgAssertRevokeTold(SpeakingPermissionRevocationReasonEnum::idle_auto_expiry->value);
});

test('a floor already idle when the rejoin lands is left for the sweep, which mutes the live join', function () {
    Event::fake([SpeakingPermissionChangedEvent::class]);
    $provider = cfsgProvider();
    $member = User::factory()->adult()->create();
    [, $session, $counsellorUser] = cfsgGroup([$member]);
    [$videoSessionId, $grant] = cfsgWithFloor($this, $session, $counsellorUser, $member);
    $this->travel(301)->seconds();

    cfsgAssertJoinedReceiveOnly(cfsgJoin($this, $session, $member, $videoSessionId), $provider, $member);
    expect($grant->fresh()->isActive())->toBeTrue();

    $provider->capabilities = [];
    ExpireIdleSpeakingGrantsAction::new()->execute();

    expect($grant->fresh()->revocation_reason)->toBe(SpeakingPermissionRevocationReasonEnum::idle_auto_expiry->value)
        ->and($provider->capabilities)->toBe([[$member->id, false, false]]);
    cfsgAssertRevokeTold(SpeakingPermissionRevocationReasonEnum::idle_auto_expiry->value);
});

test('a rejoin after the call ended is refused and carries nothing', function () {
    Event::fake([SpeakingPermissionChangedEvent::class, VideoSessionStatusChangedEvent::class]);
    cfsgProvider();
    $member = User::factory()->adult()->create();
    [, $session, $counsellorUser] = cfsgGroup([$member]);
    [$videoSessionId] = cfsgWithFloor($this, $session, $counsellorUser, $member);
    EndVideoSessionAction::new()->execute($session, $counsellorUser);
    $rows = VideoSessionParticipant::query()->count();

    cfsgJoin($this, $session, $member, $videoSessionId)->assertStatus(422)->assertJsonPath('rejoinRefused', 'ended');

    // The call itself was told it ended; its grants are inert (the sweep only looks at open calls).
    expect(VideoSessionParticipant::query()->count())->toBe($rows)
        ->and(VideoSessionSpeakingGrant::query()->count())->toBe(1);
    Event::assertDispatched(VideoSessionStatusChangedEvent::class, fn ($event) => $event->broadcastWith()['status'] === 'ended');
});

test('a minor whose guardian went down to "watch only" during the gap rejoins to watch', function () {
    Event::fake([SpeakingPermissionChangedEvent::class]);
    $provider = cfsgProvider();
    [$minor, $guardian, $group, $session, $counsellorUser] = cfsgMinor($this);
    [$videoSessionId, $grant] = cfsgWithFloor($this, $session, $counsellorUser, $minor);
    $this->actingAs($guardian)->patchJson(route('group.therapies.video_consent.level', ['groupTherapyId' => $group->id, 'consentId' => VideoConsent::query()->sole()->id]), ['level' => 'WATCH'])
        ->assertOk();

    cfsgAssertJoinedReceiveOnly(cfsgJoin($this, $session, $minor, $videoSessionId), $provider, $minor);

    expect($grant->fresh()->revocation_reason)->toBe(SpeakingPermissionRevocationReasonEnum::guardian_consent->value);
    cfsgAssertRevokeTold(SpeakingPermissionRevocationReasonEnum::manual->value);
});

// Consent that changed without the guardian path closing the floor (e.g. its retry still queued): the rejoin itself
// asks again under the lock and closes the floor as that path would -- muting the live join at the provider and telling
// the call, as a plain revoke, never naming a guardian.
test('a minor no longer allowed to speak has the floor closed and muted by the rejoin itself', function (string $change) {
    $provider = cfsgProvider();
    [$minor, , $group, $session, $counsellorUser] = cfsgMinor($this);
    [$videoSessionId, $grant] = cfsgWithFloor($this, $session, $counsellorUser, $minor);
    $consent = VideoConsent::query()->sole();
    match ($change) {
        'watch only' => $consent->update(['level' => 'WATCH']),
        'speak withdrawn' => [
            $consent->update(['revoked_at' => now()]),
            VideoConsent::query()->create([...$consent->only(['ward_id', 'guardian_id', 'consentable_type', 'consentable_id']), 'level' => 'WATCH', 'granted_at' => now()]),
        ],
        'anonymous' => $group->allMemberships()->updateExistingPivot($minor->id, ['anonymous' => true]),
    };
    Event::fake([SpeakingPermissionChangedEvent::class]);

    $response = cfsgJoin($this, $session, $minor, $videoSessionId);

    cfsgAssertJoinedReceiveOnly($response->assertJsonPath('participant.canRaiseHand', false), $provider, $minor);
    expect($response->json('participant.speakingNote'))->toBe($change === 'anonymous'
        ? EnsureMemberMayBeGrantedSpeakingAction::ANONYMOUS_MINOR
        : EnsureMemberMayBeGrantedSpeakingAction::NEEDS_SPEAK_CONSENT)
        ->and($grant->fresh()->revocation_reason)->toBe(SpeakingPermissionRevocationReasonEnum::guardian_consent->value)
        ->and($provider->capabilities)->toBe([[$minor->id, true, true], [$minor->id, false, false]]);
    cfsgAssertRevokeTold(SpeakingPermissionRevocationReasonEnum::manual->value);
    Event::assertDispatchedTimes(SpeakingPermissionChangedEvent::class, 1);
})->with(['watch only', 'speak withdrawn', 'anonymous']);

test('a minor who rejoins while a "watch only" removal is pending is muted, and the removal then finds nothing left to do', function () {
    $provider = cfsgProvider();
    [$minor, , , $session, $counsellorUser] = cfsgMinor($this);
    [$videoSessionId, $grant] = cfsgWithFloor($this, $session, $counsellorUser, $minor);
    // Saved, but its removal hasn't run yet (queued for a retry).
    VideoConsent::query()->sole()->update(['level' => 'WATCH']);
    $provider->capabilities = [];

    cfsgJoin($this, $session, $minor, $videoSessionId)->assertOk();
    RemovePersonFromLiveCallsAction::new()->execute($minor, RemovePersonFromLiveCallsAction::VIDEO_CONSENT_WITHDRAWN);

    expect($grant->fresh()->revocation_reason)->toBe(SpeakingPermissionRevocationReasonEnum::guardian_consent->value)
        ->and($provider->capabilities)->toBe([[$minor->id, false, false]])
        ->and($provider->removed)->toBe([])
        ->and(VideoSession::find($videoSessionId)->activeParticipantFor($minor->id))->not->toBeNull();
});

test('a minor who rejoins while a "watch only" removal is pending is taken out when the provider can\'t mute them, and may join again to watch', function () {
    $provider = cfsgProvider();
    [$minor, , , $session, $counsellorUser] = cfsgMinor($this);
    [$videoSessionId, $grant] = cfsgWithFloor($this, $session, $counsellorUser, $minor);
    VideoConsent::query()->sole()->update(['level' => 'WATCH']);
    $provider->failsToMute = true;

    cfsgJoin($this, $session, $minor, $videoSessionId)->assertStatus(422)->assertJsonPath('rejoinRefused', 'removed');
    RemovePersonFromLiveCallsAction::new()->execute($minor, RemovePersonFromLiveCallsAction::VIDEO_CONSENT_WITHDRAWN);

    expect($provider->removed)->toBe([$minor->id])
        ->and($grant->fresh()->isActive())->toBeFalse()
        ->and(VideoSession::find($videoSessionId)->activeParticipantFor($minor->id))->toBeNull();

    cfsgAssertJoinedReceiveOnly(cfsgJoin($this, $session, $minor), $provider, $minor);
});

test('someone who left the group can\'t rejoin; leaving closed the floor and told the call', function () {
    Event::fake([SpeakingPermissionChangedEvent::class]);
    cfsgProvider();
    $member = User::factory()->adult()->create();
    [$group, $session, $counsellorUser] = cfsgGroup([$member]);
    [$videoSessionId, $grant] = cfsgWithFloor($this, $session, $counsellorUser, $member);
    $group->allMemberships()->detach($member->id);
    RemovePersonFromLiveCallsAction::new()->execute($member, RemovePersonFromLiveCallsAction::NO_LONGER_MEMBER);

    expect(cfsgJoin($this, $session, $member, $videoSessionId)->status())->toBeGreaterThanOrEqual(400);

    expect($grant->fresh()->revocation_reason)->toBe(SpeakingPermissionRevocationReasonEnum::participant_removed->value)
        ->and(VideoSessionSpeakingGrant::query()->count())->toBe(1);
    cfsgAssertRevokeTold(SpeakingPermissionRevocationReasonEnum::participant_removed->value);
});

// The join checks membership before its lock; the carry asks again under it, for a leave landing in between, and the
// join then closes the floor with a provider mute.
test('the carry leaves the floor of someone no longer in the group for the join to close and mute', function () {
    Event::fake([SpeakingPermissionChangedEvent::class]);
    $provider = cfsgProvider();
    $member = User::factory()->adult()->create();
    [$group, $session, $counsellorUser] = cfsgGroup([$member]);
    [$videoSessionId, $grant] = cfsgWithFloor($this, $session, $counsellorUser, $member);
    $group->allMemberships()->detach($member->id);
    $videoSession = VideoSession::find($videoSessionId);
    $openRowIds = [$grant->video_session_participant_id];
    $grant->videoSessionParticipant->update(['left_at' => now()]);
    $newRow = VideoSessionParticipant::query()->create(['video_session_id' => $videoSessionId, 'participant_type' => User::class, 'participant_id' => $member->id, 'joined_at' => now()]);
    $carryForward = CarryForwardSpeakingGrantAction::new();
    $provider->capabilities = [];

    $carry = $carryForward->execute($session->fresh(), $videoSession, $member, $newRow, $openRowIds, fn () => null);

    expect($carry->carried)->toBeNull()
        ->and($carry->closeFloorFor)->toBe(SpeakingPermissionRevocationReasonEnum::participant_removed)
        ->and($grant->fresh()->isActive())->toBeTrue();

    $carryForward->closeFloor($videoSession, $member, $newRow, $carry->closeFloorFor);

    expect($grant->fresh()->revocation_reason)->toBe(SpeakingPermissionRevocationReasonEnum::participant_removed->value)
        ->and($provider->capabilities)->toBe([[$member->id, false, false]]);
    cfsgAssertRevokeTold(SpeakingPermissionRevocationReasonEnum::participant_removed->value);
});

test('a creator never carries a grant: one left open is closed as rejoined, with nothing to tell the call', function () {
    cfsgProvider();
    [$group, $session, $counsellorUser] = cfsgGroup([]);
    $creator = $group->creatorUser();
    $videoSessionId = cfsgJoin($this, $session, $creator)->assertOk()->json('videoSessionId');
    $videoSession = VideoSession::find($videoSessionId);
    $oldRow = $videoSession->activeParticipantFor($creator->id);
    $grant = VideoSessionSpeakingGrant::factory()->create(['video_session_participant_id' => $oldRow->id, 'granted_by_user_id' => $counsellorUser->id, 'last_activity_at' => now()]);
    $newRow = VideoSessionParticipant::query()->create(['video_session_id' => $videoSessionId, 'participant_type' => User::class, 'participant_id' => $creator->id, 'joined_at' => now()]);
    $carryForward = CarryForwardSpeakingGrantAction::new();

    $carry = $carryForward->execute($session->fresh(), $videoSession, $creator, $newRow, [$oldRow->id], fn () => null);
    $carryForward->closeFloor($videoSession, $creator, $newRow, $carry->closeFloorFor);

    expect($carry->closeFloorFor)->toBe(SpeakingPermissionRevocationReasonEnum::rejoined)
        ->and($grant->fresh()->revocation_reason)->toBe(SpeakingPermissionRevocationReasonEnum::rejoined->value);
});

test('a rejoin whose token can\'t be minted leaves things as they were, and the next rejoin carries the floor', function () {
    $this->freezeSecond();
    $provider = cfsgProvider();
    $member = User::factory()->adult()->create();
    [, $session, $counsellorUser] = cfsgGroup([$member]);
    [$videoSessionId, $grant] = cfsgWithFloor($this, $session, $counsellorUser, $member);
    $provider->mintFailures = 1;

    cfsgJoin($this, $session, $member, $videoSessionId)->assertStatus(502);
    expect($grant->fresh()->isActive())->toBeTrue()
        ->and($grant->videoSessionParticipant->fresh()->left_at)->toBeNull();

    $this->travel(10)->seconds();
    cfsgJoin($this, $session, $member, $videoSessionId)->assertOk()->assertJsonPath('participant.speakingGrantCarried', true);

    $carried = VideoSession::find($videoSessionId)->activeParticipantFor($member->id)->currentSpeakingGrant();
    expect($carried->carried_from_grant_id)->toBe($grant->id)
        ->and($grant->fresh()->revocation_reason)->toBe(SpeakingPermissionRevocationReasonEnum::rejoined->value)
        ->and($carried->granted_by_user_id)->toBe($counsellorUser->id)
        ->and($carried->last_activity_at->equalTo($grant->last_activity_at))->toBeTrue()
        ->and(VideoSessionSpeakingGrant::query()->whereNull('revoked_at')->count())->toBe(1);
});

test('two tabs: a rejoin from the one without the floor carries nothing and leaves the other\'s grant for the sweep', function () {
    Event::fake([SpeakingPermissionChangedEvent::class]);
    $this->freezeSecond();
    $provider = cfsgProvider();
    $member = User::factory()->adult()->create();
    [, $session, $counsellorUser] = cfsgGroup([$member]);
    [$videoSessionId, $grant] = cfsgWithFloor($this, $session, $counsellorUser, $member);
    $this->travel(1)->seconds();
    // A second tab joins (their own join), then its connection drops and it rejoins.
    cfsgJoin($this, $session, $member)->assertOk();
    $this->travel(1)->seconds();

    cfsgAssertJoinedReceiveOnly(cfsgJoin($this, $session, $member, $videoSessionId), $provider, $member);
    expect($grant->fresh()->isActive())->toBeTrue();

    // SCRUM-496's backstop: the live join holds no grant, so the sweep mutes it when closing the other tab's.
    $provider->capabilities = [];
    $this->travel(301)->seconds();
    ExpireIdleSpeakingGrantsAction::new()->execute();

    expect($grant->fresh()->revocation_reason)->toBe(SpeakingPermissionRevocationReasonEnum::idle_auto_expiry->value)
        ->and($provider->capabilities)->toBe([[$member->id, false, false]]);
    cfsgAssertRevokeTold(SpeakingPermissionRevocationReasonEnum::idle_auto_expiry->value);
});

test('a rejoin carrying the floor from the latest row also closes the other tab\'s grant', function () {
    $this->freezeSecond();
    cfsgProvider();
    $member = User::factory()->adult()->create();
    [, $session, $counsellorUser] = cfsgGroup([$member]);
    [$videoSessionId, $otherTabGrant] = cfsgWithFloor($this, $session, $counsellorUser, $member);
    $this->travel(1)->seconds();
    cfsgJoin($this, $session, $member)->assertOk();
    $latestTabGrant = VideoSessionSpeakingGrant::factory()->create([
        'video_session_participant_id' => VideoSession::find($videoSessionId)->activeParticipantFor($member->id)->id,
        'granted_by_user_id' => $counsellorUser->id,
        'last_activity_at' => now(),
    ]);
    $this->travel(1)->seconds();

    cfsgJoin($this, $session, $member, $videoSessionId)->assertOk()->assertJsonPath('participant.speakingGrantCarried', true);

    expect($otherTabGrant->fresh()->revocation_reason)->toBe(SpeakingPermissionRevocationReasonEnum::rejoined->value)
        ->and($latestTabGrant->fresh()->revocation_reason)->toBe(SpeakingPermissionRevocationReasonEnum::rejoined->value)
        ->and(VideoSessionSpeakingGrant::query()->whereNull('revoked_at')->sole()->carried_from_grant_id)->toBe($latestTabGrant->id);
});

test('a resume the provider can neither apply nor undo leaves the carried floor for the idle sweep', function () {
    $provider = cfsgProvider();
    $member = User::factory()->adult()->create();
    [, $session, $counsellorUser] = cfsgGroup([$member]);
    [$videoSessionId] = cfsgWithFloor($this, $session, $counsellorUser, $member);
    cfsgJoin($this, $session, $member, $videoSessionId)->assertOk();
    $carried = VideoSessionSpeakingGrant::query()->whereNull('revoked_at')->sole();
    $provider->failsToUnmute = true;
    $provider->failsToMute = true;
    Event::fake([SpeakingPermissionChangedEvent::class]);

    cfsgResume($this, $session, $member)->assertStatus(502)->assertJsonPath('message', ResumeCarriedSpeakingGrantAction::COULD_NOT_RESUME);

    // Never closed unmuted: the sweep retries the mute once it goes idle.
    expect($carried->fresh()->isActive())->toBeTrue();
    Event::assertNotDispatched(SpeakingPermissionChangedEvent::class);

    $provider->failsToMute = false;
    $provider->capabilities = [];
    $this->travel(301)->seconds();
    ExpireIdleSpeakingGrantsAction::new()->execute();

    expect($carried->fresh()->revocation_reason)->toBe(SpeakingPermissionRevocationReasonEnum::idle_auto_expiry->value)
        ->and($provider->capabilities)->toBe([[$member->id, false, false]]);
});

// SCRUM-497 (security re-review Info 1): a dropped row stays open until the rejoin's token is minted (review M1), so a
// revoke in the gap acts on it as on any live join -- a provider failure is the counsellor's 502, and the grant stays
// open, so the next rejoin still carries it (a counsellor told "revoked" while the member can speak is the worst case).
test('a revoke on the dropped row that the provider can\'t apply is a 502 and leaves the floor to be carried', function () {
    $provider = cfsgProvider();
    $member = User::factory()->adult()->create();
    [, $session, $counsellorUser] = cfsgGroup([$member]);
    [$videoSessionId, $grant] = cfsgWithFloor($this, $session, $counsellorUser, $member);
    $provider->failsToMute = true;

    cfsgPost($this, 'revoke_speaking', $session, $counsellorUser, $member)->assertStatus(502);

    expect($grant->fresh()->isActive())->toBeTrue();
    cfsgJoin($this, $session, $member, $videoSessionId)->assertOk()->assertJsonPath('participant.speakingGrantCarried', true);
    expect(VideoSessionSpeakingGrant::query()->whereNull('revoked_at')->sole()->carried_from_grant_id)->toBe($grant->id);
});
