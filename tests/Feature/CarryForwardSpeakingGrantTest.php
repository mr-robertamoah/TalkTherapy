<?php

use App\Actions\Video\CarryForwardSpeakingGrantAction;
use App\Actions\Video\EndVideoSessionAction;
use App\Actions\Video\EnsureMemberMayBeGrantedSpeakingAction;
use App\Actions\Video\ExpireIdleSpeakingGrantsAction;
use App\Actions\Video\RemovePersonFromLiveCallsAction;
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
// (CarryForwardSpeakingGrantAction, inside the join), minors included with their consent to speak checked again --
// and only then. Everything goes through the real HTTP routes with the fake provider adapter, which records the
// send rights each token was minted with (`canSend`) and every live capability change.

function cfsgProvider(): object
{
    config(['video.provider' => 'fake', 'video.join_lock_wait_seconds' => 0]);

    $provider = new class extends FakeVideoProvider
    {
        // Per user id: the credentials of their latest join.
        public array $credentials = [];

        public array $capabilities = [];

        public int $mintFailures = 0;

        public function createParticipantCredentials(VideoSession $videoSession, User $user, string $displayName, bool $receiveOnly = false, bool $canSendVideo = true): array
        {
            if ($this->mintFailures > 0) {
                $this->mintFailures--;

                throw new RuntimeException('provider down');
            }

            return $this->credentials[$user->id] = parent::createParticipantCredentials($videoSession, $user, $displayName, $receiveOnly, $canSendVideo);
        }

        public function updateParticipantCapabilities(VideoSession $videoSession, User $user, bool $canSendAudio, bool $canSendVideo): void
        {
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
function cfsgMinor($test, bool $anonymous = false): array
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

// The rejoin's own response, minted and described receive-only, with nothing carried.
function cfsgAssertJoinedReceiveOnly($response, object $provider, User $member): void
{
    $response->assertOk()
        ->assertJsonPath('participant.receiveOnly', true)
        ->assertJsonPath('participant.canSendAudio', false)
        ->assertJsonPath('participant.speakingGrantIdleRemaining', null);
    expect($provider->credentials[$member->id]['canSend'])->toBe(['audio' => false, 'video' => false])
        ->and(VideoSessionSpeakingGrant::query()->whereNotNull('carried_from_grant_id')->exists())->toBeFalse();
}

beforeEach(function () {
    config(['video.speaking_grant_idle_timeout' => 300]);
});

test('an automatic rejoin carries the floor: old grant closed as rejoined, same granter and idle clock, sent in the token', function () {
    $this->freezeSecond();
    $provider = cfsgProvider();
    $member = User::factory()->adult()->create();
    [, $session, $counsellorUser] = cfsgGroup([$member]);
    [$videoSessionId, $oldGrant] = cfsgWithFloor($this, $session, $counsellorUser, $member);
    $provider->capabilities = [];
    $this->travel(100)->seconds();
    Event::fake([SpeakingPermissionChangedEvent::class]);

    cfsgJoin($this, $session, $member, $videoSessionId)->assertOk()
        ->assertJsonPath('participant.receiveOnly', true)
        ->assertJsonPath('participant.canSendAudio', true)
        ->assertJsonPath('participant.canSendVideo', true)
        ->assertJsonPath('participant.canRaiseHand', false)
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
        // Minted with the floor; no provider call after the join.
        ->and($provider->credentials[$member->id]['canSend'])->toBe(['audio' => true, 'video' => true])
        ->and($provider->capabilities)->toBe([])
        ->and(VideoSessionSpeakingGrant::query()->whereNull('revoked_at')->count())->toBe(1);
    // Nothing for the call to hear: the floor didn't change.
    Event::assertNotDispatched(SpeakingPermissionChangedEvent::class);

    // A counsellor joining now sees them as a speaker.
    $counsellorJoin = cfsgJoin($this, $session, $counsellorUser)->assertOk();
    expect($counsellorJoin->json('participant.speakerKeys'))->toBe([VideoParticipantKey::for($session->id, $member->id)]);
});

test('an anonymous member\'s carried floor is minted audio only', function () {
    $provider = cfsgProvider();
    $member = User::factory()->adult()->create();
    [, $session, $counsellorUser] = cfsgGroup([], [$member]);
    [$videoSessionId] = cfsgWithFloor($this, $session, $counsellorUser, $member);

    cfsgJoin($this, $session, $member, $videoSessionId)->assertOk()
        ->assertJsonPath('participant.canSendAudio', true)
        ->assertJsonPath('participant.canSendVideo', false)
        ->assertJsonPath('participant.isAnonymous', true);

    expect($provider->credentials[$member->id]['canSend'])->toBe(['audio' => true, 'video' => false]);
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

    cfsgJoin($this, $session, $minor, $videoSessionId)->assertOk()->assertJsonPath('participant.canSendAudio', true);
    $carried = VideoSessionSpeakingGrant::query()->whereNull('revoked_at')->sole();
    expect($carried->carried_from_grant_id)->not->toBeNull();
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
// asks again under the lock, closes the floor, and tells the call -- as a plain revoke, never naming a guardian.
test('a minor no longer allowed to speak has the floor closed by the rejoin itself', function (string $change) {
    $provider = cfsgProvider();
    [$minor, $guardian, $group, $session, $counsellorUser] = cfsgMinor($this);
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
        ->and($provider->capabilities)->toBe([[$minor->id, true, true]]);
    cfsgAssertRevokeTold(SpeakingPermissionRevocationReasonEnum::manual->value);
    Event::assertDispatchedTimes(SpeakingPermissionChangedEvent::class, 1);
})->with(['watch only', 'speak withdrawn', 'anonymous']);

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

// The join checks membership before its lock; the carry asks again under it, for a leave landing in between.
test('the carry closes the floor of someone no longer in the group, for the join to tell the call', function () {
    cfsgProvider();
    $member = User::factory()->adult()->create();
    [$group, $session, $counsellorUser] = cfsgGroup([$member]);
    [$videoSessionId, $grant] = cfsgWithFloor($this, $session, $counsellorUser, $member);
    $group->allMemberships()->detach($member->id);
    $videoSession = VideoSession::find($videoSessionId);
    $newRow = VideoSessionParticipant::query()->create(['video_session_id' => $videoSessionId, 'participant_type' => User::class, 'participant_id' => $member->id, 'joined_at' => now()]);

    $result = CarryForwardSpeakingGrantAction::new()->execute($session->fresh(), $videoSession, $member, $newRow, fn () => null);

    expect($result)->toBe([null, SpeakingPermissionRevocationReasonEnum::participant_removed])
        ->and($grant->fresh()->revocation_reason)->toBe(SpeakingPermissionRevocationReasonEnum::participant_removed->value);
});

test('a creator never carries a grant: one left open is closed as rejoined, with nothing to tell the call', function () {
    cfsgProvider();
    [$group, $session, $counsellorUser] = cfsgGroup([]);
    $creator = $group->creatorUser();
    $videoSessionId = cfsgJoin($this, $session, $creator)->assertOk()->json('videoSessionId');
    $videoSession = VideoSession::find($videoSessionId);
    $grant = VideoSessionSpeakingGrant::factory()->create(['video_session_participant_id' => $videoSession->activeParticipantFor($creator->id)->id, 'granted_by_user_id' => $counsellorUser->id, 'last_activity_at' => now()]);
    $newRow = VideoSessionParticipant::query()->create(['video_session_id' => $videoSessionId, 'participant_type' => User::class, 'participant_id' => $creator->id, 'joined_at' => now()]);

    $result = CarryForwardSpeakingGrantAction::new()->execute($session->fresh(), $videoSession, $creator, $newRow, fn () => null);

    expect($result)->toBe([null, null])
        ->and($grant->fresh()->revocation_reason)->toBe(SpeakingPermissionRevocationReasonEnum::rejoined->value);
});

test('a rejoin whose token can\'t be minted still carries the floor on the next rejoin', function () {
    $this->freezeSecond();
    $provider = cfsgProvider();
    $member = User::factory()->adult()->create();
    [, $session, $counsellorUser] = cfsgGroup([$member]);
    [$videoSessionId, $grant] = cfsgWithFloor($this, $session, $counsellorUser, $member);
    $provider->mintFailures = 1;

    cfsgJoin($this, $session, $member, $videoSessionId)->assertStatus(502);
    $this->travel(10)->seconds();
    cfsgJoin($this, $session, $member, $videoSessionId)->assertOk()->assertJsonPath('participant.canSendAudio', true);

    $carried = VideoSession::find($videoSessionId)->activeParticipantFor($member->id)->currentSpeakingGrant();
    expect($carried->carriedFrom->carried_from_grant_id)->toBe($grant->id)
        ->and($carried->carriedFrom->revocation_reason)->toBe(SpeakingPermissionRevocationReasonEnum::rejoined->value)
        ->and($carried->granted_by_user_id)->toBe($counsellorUser->id)
        ->and($carried->last_activity_at->equalTo($grant->last_activity_at))->toBeTrue()
        ->and($provider->credentials[$member->id]['canSend'])->toBe(['audio' => true, 'video' => true])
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

test('a rejoin with the floor on the latest row closes the other tab\'s grant too', function () {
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

    cfsgJoin($this, $session, $member, $videoSessionId)->assertOk()->assertJsonPath('participant.canSendAudio', true);

    expect($otherTabGrant->fresh()->revocation_reason)->toBe(SpeakingPermissionRevocationReasonEnum::rejoined->value)
        ->and($latestTabGrant->fresh()->revocation_reason)->toBe(SpeakingPermissionRevocationReasonEnum::rejoined->value)
        ->and(VideoSessionSpeakingGrant::query()->whereNull('revoked_at')->sole()->carried_from_grant_id)->toBe($latestTabGrant->id);
});
