<?php

use App\Enums\ConstantsEnum;
use App\Enums\CounsellorGroupTherapyStateEnum;
use App\Enums\SessionStatusEnum;
use App\Enums\TherapyStatusEnum;
use App\Models\Administrator;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\Guardianship;
use App\Models\Message;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\User;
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

test('a guardian of the client sees the name', function () {
    ['therapy' => $therapy, 'client' => $client] = ptmnTherapy();
    $guardian = User::factory()->adult()->create();
    Guardianship::query()->create(['guardian_id' => $guardian->id, 'ward_id' => $client->id]);

    $this->actingAs($guardian)->get(route('therapies.get', ['therapyId' => $therapy->id]))->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('therapy.user.fullName', $client->name));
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
