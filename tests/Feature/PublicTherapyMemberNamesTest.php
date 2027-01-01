<?php

use App\Enums\ConstantsEnum;
use App\Enums\CounsellorGroupTherapyStateEnum;
use App\Enums\RequestStatusEnum;
use App\Enums\RequestTypeEnum;
use App\Enums\SessionStatusEnum;
use App\Enums\TherapyStatusEnum;
use App\Http\Resources\RequestResource;
use App\Models\Administrator;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\Guardianship;
use App\Models\Message;
use App\Models\Request as AppRequest;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Testing\AssertableInertia;

// SCRUM-602 (the user's decision): in a public therapy's or group's readable sessions, a signed-in non-member (and a
// guest) sees its people as "Member" -- no name, username or id -- while its client, creator, members and counsellors,
// an administrator overseeing it and a guardian of one of its people see names as before. Anonymous masking is
// unchanged. Helpers are file-local and ptmn-prefixed (--parallel).

/** @return array{therapy: Therapy, client: User, counsellorUser: User} */
function ptmnTherapy(array $attributes = []): array
{
    $client = User::factory()->adult()->create(['firstName' => 'Ptmnclient', 'lastName' => 'Named']);
    $counsellorUser = User::factory()->adult()->create();
    $counsellor = Counsellor::factory()->create(['user_id' => $counsellorUser->id]);
    $therapy = Therapy::factory()->create([
        'addedby_type' => User::class, 'addedby_id' => $client->id, 'counsellor_id' => $counsellor->id,
        'status' => TherapyStatusEnum::in_session->value, 'public' => true, 'anonymous' => false,
        'payment_type' => 'FREE', ...$attributes,
    ]);

    return compact('therapy', 'client', 'counsellorUser');
}

/** @return array{group: GroupTherapy, creator: User, member: User, counsellorUser: User} */
function ptmnGroup(array $attributes = []): array
{
    $creator = User::factory()->adult()->create(['firstName' => 'Ptmncreator', 'lastName' => 'Named']);
    $counsellorUser = User::factory()->adult()->create();
    $counsellor = Counsellor::factory()->create(['user_id' => $counsellorUser->id]);
    $group = GroupTherapy::factory()->create([
        'addedby_type' => User::class, 'addedby_id' => $creator->id, 'status' => TherapyStatusEnum::in_session->value,
        'public' => true, 'anonymous' => false, 'payment_type' => 'FREE', ...$attributes,
    ]);
    $group->counsellors()->attach($counsellor->id, ['state' => CounsellorGroupTherapyStateEnum::active->value, 'role' => 'NORMAL']);
    $member = User::factory()->adult()->create();
    $group->users()->attach($member->id, ['anonymous' => false, 'was_minor_at_join' => false, 'created_at' => now()->subMonth()]);

    return compact('group', 'creator', 'member', 'counsellorUser');
}

function ptmnSessionWithMemberMessage(Therapy|GroupTherapy $for, User $author): array
{
    $session = Session::factory()->create([
        'for_type' => $for::class, 'for_id' => $for->id, 'payment_type' => 'FREE', 'type' => 'ONLINE',
        'status' => SessionStatusEnum::in_session->value, 'start_time' => now()->subMinutes(5), 'end_time' => now()->addHour(),
    ]);
    $message = Message::factory()->create([
        'for_id' => $session->id, 'for_type' => Session::class, 'from_type' => User::class, 'from_id' => $author->id,
        'content' => 'ptmn a member wrote this', 'confidential' => false, 'type' => 'NORMAL',
    ]);

    return compact('session', 'message');
}

function ptmnOutsider(): User
{
    return User::factory()->adult()->create();
}

function ptmnSenderIdSeenBy($test, User $viewer, Session $session, Message $message): mixed
{
    $rows = $test->actingAs($viewer)->getJson(route('api.session.messages.get', ['sessionId' => $session->id]))->assertOk()->json('data');

    $row = collect($rows)->firstWhere('id', $message->id);

    return $row && array_key_exists('fromUserId', $row) ? $row['fromUserId'] : 'missing';
}

test('a signed-in outsider sees a public therapy\'s client as "Member", with no id', function () {
    ['therapy' => $therapy] = ptmnTherapy();

    $this->actingAs(ptmnOutsider())->get(route('therapies.get', ['therapyId' => $therapy->id]))->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('therapy.user.fullName', 'Member')
            ->where('therapy.user.id', null)
            ->missing('therapy.user.username'));
});

test('a guest sees a public therapy\'s client as "Member" too', function () {
    ['therapy' => $therapy] = ptmnTherapy();

    $this->get(route('therapies.get', ['therapyId' => $therapy->id]))->assertOk()
        // (A guest's page gets the resource wrapped in `data`.)
        ->assertInertia(fn (AssertableInertia $page) => $page->where('therapy.data.user.fullName', 'Member')->where('therapy.data.user.id', null));
});

test('its client, its counsellor and an administrator overseeing it see the name, as before', function () {
    ['therapy' => $therapy, 'client' => $client, 'counsellorUser' => $counsellorUser] = ptmnTherapy();
    $admin = User::factory()->adult()->has(Administrator::factory())->create();

    foreach ([$client, $counsellorUser, $admin] as $viewer) {
        $this->actingAs($viewer)->get(route('therapies.get', ['therapyId' => $therapy->id]))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('therapy.user.fullName', $client->name)
                ->where('therapy.user.id', $client->id));
    }
});

test('an active guardian of a minor client sees the name in their ward\'s own therapy', function () {
    ['therapy' => $therapy, 'client' => $client] = ptmnTherapy();
    $client->forceFill(['dob' => now()->subYears(15)->toDateString()])->save();
    $guardian = User::factory()->adult()->create();
    Guardianship::query()->create(['guardian_id' => $guardian->id, 'ward_id' => $client->id]);

    $this->actingAs($guardian)->get(route('therapies.get', ['therapyId' => $therapy->id]))->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('therapy.user.fullName', $client->name));
});

// Review (the user's decision): only an ACTIVE guardianship counts -- here its guardian isn't an adult.
test('a guardianship that doesn\'t count shows the client as "Member"', function () {
    ['therapy' => $therapy, 'client' => $client] = ptmnTherapy();
    $guardian = User::factory()->create(['dob' => now()->subYears(16)->toDateString()]);
    Guardianship::query()->create(['guardian_id' => $guardian->id, 'ward_id' => $client->id]);

    $this->actingAs($guardian)->get(route('therapies.get', ['therapyId' => $therapy->id]))->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('therapy.user.fullName', 'Member'));
});

// Review (the user's decision): in a group, a guardian of a member is an outsider -- they must not learn who the
// other people are.
test('a guardian of a group member sees its client creator as "Member" and no member\'s id', function () {
    ['group' => $group, 'member' => $member, 'creator' => $creator] = ptmnGroup();
    $guardian = User::factory()->adult()->create();
    Guardianship::query()->create(['guardian_id' => $guardian->id, 'ward_id' => $member->id]);
    ['session' => $session, 'message' => $message] = ptmnSessionWithMemberMessage($group, $creator);

    $this->actingAs($guardian)->get(route('group.therapies.get', ['groupTherapyId' => $group->id]))->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('therapy.addedby.fullName', 'Member'));
    expect(ptmnSenderIdSeenBy($this, $guardian, $session, $message))->toBeNull();
});

test('an anonymous client keeps the anonymous label for everyone, outsiders included', function () {
    ['therapy' => $therapy] = ptmnTherapy(['anonymous' => true]);

    $this->actingAs(ptmnOutsider())->get(route('therapies.get', ['therapyId' => $therapy->id]))->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('therapy.user.fullName', ConstantsEnum::anonymousUserLabel->value));
});

test('a public group\'s client creator is "Member" to an outsider and named to its member and counsellor; a counsellor creator stays named', function () {
    ['group' => $group, 'creator' => $creator, 'member' => $member, 'counsellorUser' => $counsellorUser] = ptmnGroup();

    $this->actingAs(ptmnOutsider())->get(route('group.therapies.get', ['groupTherapyId' => $group->id]))->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('therapy.addedby.fullName', 'Member')
            ->where('therapy.addedby.id', null));

    foreach ([$member, $counsellorUser] as $viewer) {
        $this->actingAs($viewer)->get(route('group.therapies.get', ['groupTherapyId' => $group->id]))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('therapy.addedby.fullName', $creator->name));
    }

    $counsellorCreator = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
    $group->forceFill(['addedby_type' => Counsellor::class, 'addedby_id' => $counsellorCreator->id])->save();
    $this->actingAs(ptmnOutsider())->get(route('group.therapies.get', ['groupTherapyId' => $group->id]))->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('therapy.addedby.id', $counsellorCreator->id));
});

test('on the public list, an outsider sees a group\'s client creator as "Member"', function () {
    ['group' => $group] = ptmnGroup();

    $row = collect($this->actingAs(ptmnOutsider())->getJson(route('api.therapies.public'))->assertOk()->json('data'))
        ->first(fn ($row) => $row['type'] === 'group' && $row['id'] === $group->id);

    expect($row)->not->toBeNull()
        ->and($row['addedby']['fullName'])->toBe('Member')
        ->and($row['userId'])->toBeNull();
});

test('in a public session\'s messages, an outsider gets no member\'s id; members and counsellors still do', function () {
    ['group' => $group, 'member' => $member, 'creator' => $creator, 'counsellorUser' => $counsellorUser] = ptmnGroup();
    ['session' => $session, 'message' => $message] = ptmnSessionWithMemberMessage($group, $member);

    expect(ptmnSenderIdSeenBy($this, ptmnOutsider(), $session, $message))->toBeNull()
        ->and(ptmnSenderIdSeenBy($this, $member, $session, $message))->toBe($member->id)
        ->and(ptmnSenderIdSeenBy($this, $creator, $session, $message))->toBe($member->id)
        ->and(ptmnSenderIdSeenBy($this, $counsellorUser, $session, $message))->toBe($member->id);
});

test('a session a client confirmed shows their id to its people, never to an outsider', function () {
    ['therapy' => $therapy, 'client' => $client, 'counsellorUser' => $counsellorUser] = ptmnTherapy();
    ['session' => $session] = ptmnSessionWithMemberMessage($therapy, $client);
    $session->forceFill(['updatedby_type' => User::class, 'updatedby_id' => $client->id])->save();

    $this->actingAs(ptmnOutsider())->getJson(route('api.sessions.show', ['sessionId' => $session->id]))->assertOk()
        ->assertJsonPath('data.updatedById', null);
    $this->actingAs($counsellorUser)->getJson(route('api.sessions.show', ['sessionId' => $session->id]))->assertOk()
        ->assertJsonPath('data.updatedById', $client->id);
});

// Review: only public ones -- a counsellor a private therapy's client invited keeps the name, as their Requests list shows it.
test('a counsellor invited to a private therapy sees its client\'s name', function () {
    ['therapy' => $therapy, 'client' => $client] = ptmnTherapy(['public' => false, 'counsellor_id' => null]);
    $invited = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
    $invitation = new AppRequest(['type' => RequestTypeEnum::therapy->value, 'status' => RequestStatusEnum::pending->value, 'data' => []]);
    $invitation->from()->associate($client);
    $invitation->to()->associate($invited);
    $invitation->for()->associate($therapy);
    $invitation->save();

    expect($therapy->fresh()->showsPeopleAsMembersTo($invited->user))->toBeFalse();
    $this->actingAs($invited->user)->get(route('therapies.get', ['therapyId' => $therapy->id]))->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('therapy.user.fullName', $client->name));
});

// Security review: a guest gets no one's id from the sessions list or the page's recent sessions.
test('a guest gets no client id from a public therapy\'s or group\'s sessions', function () {
    ['therapy' => $therapy, 'client' => $client] = ptmnTherapy();
    ['session' => $session] = ptmnSessionWithMemberMessage($therapy, $client);
    $session->forceFill(['updatedby_type' => User::class, 'updatedby_id' => $client->id, 'addedby_type' => User::class, 'addedby_id' => $client->id])->save();

    $rows = $this->getJson(route('api.sessions.get', ['therapyId' => $therapy->id]))->assertOk()->json('data');
    expect(collect($rows)->firstWhere('id', $session->id))->userId->toBeNull()->updatedById->toBeNull();

    $this->get(route('therapies.get', ['therapyId' => $therapy->id]))->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('recentSessions.data.0.userId', null)
            ->where('recentSessions.data.0.updatedById', null));

    ['group' => $group, 'member' => $member] = ptmnGroup();
    ['session' => $groupSession] = ptmnSessionWithMemberMessage($group, $member);
    $groupSession->forceFill(['updatedby_type' => User::class, 'updatedby_id' => $member->id])->save();
    $this->get(route('group.therapies.get', ['groupTherapyId' => $group->id]))->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('recentSessions.data.0.updatedById', null));
});

// Security review: a pending time proposal names the client and carries a time and place -- its people only.
test('a pending session time proposal goes only to its people', function () {
    ['therapy' => $therapy, 'client' => $client, 'counsellorUser' => $counsellorUser] = ptmnTherapy();
    $proposal = new AppRequest(['type' => RequestTypeEnum::sessionScheduleProposal->value, 'status' => RequestStatusEnum::pending->value, 'data' => []]);
    $proposal->from()->associate($therapy->counsellor);
    $proposal->to()->associate($client);
    $proposal->for()->associate($therapy);
    $proposal->save();

    $this->get(route('therapies.get', ['therapyId' => $therapy->id]))->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('pendingSessionScheduleProposal', null));
    $this->actingAs(ptmnOutsider())->get(route('therapies.get', ['therapyId' => $therapy->id]))->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('pendingSessionScheduleProposal', null));
    $this->actingAs($counsellorUser)->get(route('therapies.get', ['therapyId' => $therapy->id]))->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->whereNot('pendingSessionScheduleProposal', null));
});

// Security review: asking to join a public group never names its client creator to the person asking.
test('a request to join a public group shows its client creator as "Member" to the person asking', function () {
    ['group' => $group, 'creator' => $creator] = ptmnGroup(['allow_anyone' => false]);
    $joiner = ptmnOutsider();

    $this->actingAs($joiner)->postJson(route('api.group.therapies.join', ['groupTherapyId' => $group->id]), ['anonymous' => false])->assertSuccessful();

    $this->actingAs($joiner)->get(route('group.therapies.get', ['groupTherapyId' => $group->id]))->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('pendingMembershipRequest.to.fullName', 'Member')
            ->where('pendingMembershipRequest.to.id', null));
    $this->actingAs($creator)->get(route('group.therapies.get', ['groupTherapyId' => $group->id]))->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('pendingMembershipRequest.to.fullName', $creator->name));
});

function ptmnRendered(AppRequest $request, User $viewer): array
{
    $rendered = (new RequestResource($request->fresh()))->toArray(
        Request::create('/')->setUserResolver(fn () => $viewer)
    );

    return json_decode(json_encode($rendered), true);
}

function ptmnRequest(string $type, $from, $to, $for): AppRequest
{
    $request = new AppRequest(['type' => $type, 'status' => RequestStatusEnum::pending->value, 'data' => []]);
    $request->from()->associate($from);
    $request->to()->associate($to);
    $request->for()->associate($for);
    $request->save();

    return $request;
}

// Re-check: a guardianship row stays after the ward turns 18 -- an adult client is nobody's ward.
test('an ex-guardian of a client who is now an adult sees "Member"', function () {
    ['therapy' => $therapy, 'client' => $client] = ptmnTherapy();
    $guardian = User::factory()->adult()->create();
    Guardianship::query()->create(['guardian_id' => $guardian->id, 'ward_id' => $client->id]);

    expect($client->isAdult())->toBeTrue();
    $this->actingAs($guardian)->get(route('therapies.get', ['therapyId' => $therapy->id]))->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('therapy.user.fullName', 'Member')->where('therapy.user.id', null));
});

// Re-check: a counsellor offering to help a public therapy is an outsider until they take part.
test('a counsellor\'s offer on a public therapy shows its client as "Member" to them, and the name once they take part', function () {
    ['therapy' => $therapy, 'client' => $client] = ptmnTherapy(['counsellor_id' => null]);
    $offering = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
    $offer = ptmnRequest(RequestTypeEnum::therapy->value, $offering, $client, $therapy);

    expect(ptmnRendered($offer, $offering->user)['to'])->toBe(Therapy::memberView())
        ->and(ptmnRendered($offer, $client)['to']['fullName'])->toBe($client->name);
    $this->actingAs($offering->user)->get(route('therapies.get', ['therapyId' => $therapy->id]))->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('pendingRequest.to.fullName', 'Member'));

    $therapy->forceFill(['counsellor_id' => $offering->id])->save();
    $offer->forceFill(['status' => RequestStatusEnum::accepted->value])->save();

    expect(ptmnRendered($offer, $offering->user)['to']['fullName'])->toBe($client->name);
});

// Re-check: a client who asked a counsellor for help chose to write to them -- named.
test('a client\'s own request to a counsellor keeps the client\'s name', function () {
    ['therapy' => $therapy, 'client' => $client] = ptmnTherapy(['counsellor_id' => null]);
    $asked = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
    $request = ptmnRequest(RequestTypeEnum::therapy->value, $client, $asked, $therapy);

    expect(ptmnRendered($request, $asked->user)['from']['fullName'])->toBe($client->name);
});

// Re-check: an active guardian of a minor client still gets a pending time proposal, as before.
test('an active guardian of a minor client gets the pending session time proposal', function () {
    ['therapy' => $therapy, 'client' => $client] = ptmnTherapy();
    $client->forceFill(['dob' => now()->subYears(15)->toDateString()])->save();
    $guardian = User::factory()->adult()->create();
    Guardianship::query()->create(['guardian_id' => $guardian->id, 'ward_id' => $client->id]);
    ptmnRequest(RequestTypeEnum::sessionScheduleProposal->value, $therapy->counsellor, $client, $therapy);

    $this->actingAs($guardian)->get(route('therapies.get', ['therapyId' => $therapy->id]))->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->whereNot('pendingSessionScheduleProposal', null));
});

// Re-check: a group created by a counsellor's own account -- its creator is one of its counsellors, named everywhere.
test('a join request to a public group whose creator is one of its counsellors names them', function () {
    ['group' => $group, 'counsellorUser' => $counsellorUser] = ptmnGroup();
    $joiner = ptmnOutsider();
    $request = ptmnRequest(RequestTypeEnum::groupTherapyMembership->value, $joiner, $counsellorUser, $group);

    expect(ptmnRendered($request, $joiner)['to']['fullName'])->toBe($counsellorUser->name);
});
