<?php

use App\Contracts\VideoProviderInterface;
use App\Enums\CounsellorGroupTherapyStateEnum;
use App\Enums\SessionStatusEnum;
use App\Enums\TherapyStatusEnum;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\Message;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use App\Models\VideoSession;
use Inertia\Testing\AssertableInertia;

// SCRUM-597: a FREE session of a PER_SESSION therapy is never behind the strict payment gate; under PER_THERAPY one
// payment covers every session and the FREE flag has no effect on the gate.
// SCRUM-598: someone outside a PUBLIC therapy or group reads exactly what a member who hasn't paid reads.
// Helpers are file-local and pfsg-prefixed (--parallel).

function pfsgVideoProvider(): VideoProviderInterface
{
    return new class implements VideoProviderInterface
    {
        public function createRoom(VideoSession $videoSession): array
        {
            return ['room_id' => "pfsg-room-{$videoSession->id}", 'meta' => ['fake' => true]];
        }

        public function createParticipantCredentials(VideoSession $videoSession, User $user, string $displayName, bool $receiveOnly = false, bool $canSendVideo = true): array
        {
            return ['token' => "pfsg-token-{$user->id}"];
        }

        public function endRoom(VideoSession $videoSession): void {}

        public function removeParticipant(VideoSession $videoSession, User $user): void {}

        public function updateParticipantCapabilities(VideoSession $videoSession, User $user, bool $canSendAudio, bool $canSendVideo): void {}
    };
}

function pfsgPaid(string $per, bool $strict = true): array
{
    return ['payment_type' => 'PAID', 'payment_data' => ['per' => $per, 'amount' => 50, 'currency' => 'GHS', 'strictPaymentGate' => $strict]];
}

/** @return array{group: GroupTherapy, counsellorUser: User, member: User} */
function pfsgGroup(array $attributes = []): array
{
    $counsellorUser = User::factory()->adult()->create();
    $counsellor = Counsellor::factory()->create(['user_id' => $counsellorUser->id]);
    $group = GroupTherapy::factory()->create([
        'addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id, 'status' => TherapyStatusEnum::in_session->value,
        'public' => true, ...$attributes,
    ]);
    $group->counsellors()->attach($counsellor->id, ['state' => CounsellorGroupTherapyStateEnum::active->value, 'role' => 'NORMAL']);
    $member = User::factory()->adult()->create();
    // Joined well before any session here, so the late-joiner exemption (allowFreeHistoricalAccess) never opens one.
    $group->users()->attach($member->id, ['anonymous' => false, 'was_minor_at_join' => false, 'created_at' => now()->subMonth()]);

    return compact('group', 'counsellorUser', 'member');
}

/** @return array{therapy: Therapy, counsellorUser: User, client: User} */
function pfsgTherapy(array $attributes = []): array
{
    $client = User::factory()->adult()->create();
    $counsellorUser = User::factory()->adult()->create();
    $counsellor = Counsellor::factory()->create(['user_id' => $counsellorUser->id]);
    $therapy = Therapy::factory()->create([
        'addedby_type' => User::class, 'addedby_id' => $client->id, 'counsellor_id' => $counsellor->id,
        'status' => TherapyStatusEnum::in_session->value, 'public' => true, ...$attributes,
    ]);

    return compact('therapy', 'counsellorUser', 'client');
}

function pfsgSession(Therapy|GroupTherapy $for, string $paymentType, array $attributes = []): Session
{
    return Session::factory()->create([
        'for_type' => $for::class, 'for_id' => $for->id, 'payment_type' => $paymentType, 'type' => 'ONLINE',
        'status' => SessionStatusEnum::in_session->value, 'start_time' => now()->subMinutes(5), 'end_time' => now()->addHour(),
        ...$attributes,
    ]);
}

function pfsgMessage(Session $session, string $content): Message
{
    $counsellor = $session->for instanceof Therapy ? $session->for->counsellor : $session->for->counsellors()->first();

    return Message::factory()->create([
        'for_id' => $session->id, 'for_type' => Session::class, 'from_type' => Counsellor::class, 'from_id' => $counsellor->id,
        'content' => $content, 'confidential' => false, 'type' => 'NORMAL',
    ]);
}

// Every read path that goes through EnsureUserCanAccessTherapyContentAction, as $user: true when all of them open.
function pfsgReads($test, User $user, Session $session, Message $message): array
{
    $sessionMessages = $test->actingAs($user)->getJson(route('api.session.messages.get', ['sessionId' => $session->id]))->assertOk()->json('data') ?? [];

    return [
        'sessionMessages' => collect($sessionMessages)->pluck('id')->contains($message->id),
        'session' => $test->actingAs($user)->getJson(route('api.sessions.show', ['sessionId' => $session->id]))->status() === 200,
        'message' => $test->actingAs($user)->getJson(route('api.messages.show', ['messageId' => $message->id]))->status() === 200,
        // Refused: a bare [] (200); allowed: the paginated collection.
        'replies' => is_array($test->actingAs($user)->getJson(route('api.message.replies.get', ['messageId' => $message->id]))->assertOk()->json('data')),
    ];
}

function pfsgAllOpen(): array
{
    return ['sessionMessages' => true, 'session' => true, 'message' => true, 'replies' => true];
}

function pfsgAllClosed(): array
{
    return ['sessionMessages' => false, 'session' => false, 'message' => false, 'replies' => false];
}

// --- SCRUM-597: a FREE session in a strict per-session group --------------------------------------------------------------

test('a free session in a strict per-session group is open to an unpaid member, while a paid one stays closed', function () {
    ['group' => $group, 'member' => $member] = pfsgGroup(['public' => false, ...pfsgPaid('PER_SESSION')]);
    $free = pfsgSession($group, 'FREE');
    $paid = pfsgSession($group, 'PAID');

    expect(pfsgReads($this, $member, $free, pfsgMessage($free, 'pfsg free words')))->toBe(pfsgAllOpen())
        ->and(pfsgReads($this, $member, $paid, pfsgMessage($paid, 'pfsg paid words')))->toBe(pfsgAllClosed());

    $send = fn (Session $session) => $this->actingAs($member)->postJson(route('api.messages.create'), [
        'content' => 'pfsg from the member', 'type' => 'NORMAL', 'fromId' => $member->id, 'fromType' => 'User',
        'forId' => $session->id, 'forType' => 'Session',
    ]);
    $send($free)->assertSuccessful();
    $send($paid)->assertStatus(422);

    // Nothing to pay for: the charge is still refused, and no longer needed.
    $this->actingAs($member)->postJson(route('transactions.initiate.session', ['sessionId' => $free->id]))
        ->assertStatus(422)
        ->assertJsonFragment(['message' => 'There is nothing to pay for here.']);
});

test('an unpaid member can join the video of a free session in a strict per-session group, not of a paid one', function () {
    app()->instance(VideoProviderInterface::class, pfsgVideoProvider());
    ['group' => $group, 'member' => $member] = pfsgGroup(['public' => false, ...pfsgPaid('PER_SESSION')]);

    $this->actingAs($member)->postJson(route('sessions.video.join', ['sessionId' => pfsgSession($group, 'FREE')->id]))->assertOk();
    $this->actingAs($member)->postJson(route('sessions.video.join', ['sessionId' => pfsgSession($group, 'PAID')->id]))->assertStatus(402);
});

test('under a strict per-therapy group a session\'s free flag opens nothing to an unpaid member', function () {
    ['group' => $group, 'member' => $member] = pfsgGroup(['public' => false, ...pfsgPaid('PER_THERAPY')]);
    $free = pfsgSession($group, 'FREE');
    $paid = pfsgSession($group, 'PAID');

    expect(pfsgReads($this, $member, $free, pfsgMessage($free, 'pfsg free words')))->toBe(pfsgAllClosed())
        ->and(pfsgReads($this, $member, $paid, pfsgMessage($paid, 'pfsg paid words')))->toBe(pfsgAllClosed());

    $this->actingAs($member)->get(route('group.therapies.get', ['groupTherapyId' => $group->id]))
        ->assertRedirect(route('home'))
        ->assertSessionHas('paymentRequired', true);
});

test('my sessions keeps a free session of an unpaid strict per-therapy group locked, like a paid one', function () {
    ['group' => $group, 'member' => $member] = pfsgGroup(['public' => false, ...pfsgPaid('PER_THERAPY')]);
    $free = pfsgSession($group, 'FREE', ['name' => 'pfsg open session', 'status' => SessionStatusEnum::pending->value, 'start_time' => now()->addDay(), 'end_time' => now()->addDay()->addHour()]);
    $paid = pfsgSession($group, 'PAID', ['name' => 'pfsg closed session', 'status' => SessionStatusEnum::pending->value, 'start_time' => now()->addDays(2), 'end_time' => now()->addDays(2)->addHour()]);

    $this->actingAs($member)->get(route('sessions.mine'))
        ->assertOk()
        ->assertDontSee('pfsg closed session')
        ->assertDontSee('pfsg open session')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('sessions.items.0.id', $free->id)
            ->where('sessions.items.0.paymentLocked', true)
            ->where('sessions.items.1.id', $paid->id)
            ->where('sessions.items.1.paymentLocked', true));
});

test('a free session in a strict per-session one-to-one therapy is open to its unpaid client, a paid one is not', function () {
    app()->instance(VideoProviderInterface::class, pfsgVideoProvider());
    ['therapy' => $therapy, 'client' => $client] = pfsgTherapy(['public' => false, ...pfsgPaid('PER_SESSION')]);
    $free = pfsgSession($therapy, 'FREE');
    $paid = pfsgSession($therapy, 'PAID');

    expect(pfsgReads($this, $client, $free, pfsgMessage($free, 'pfsg free words')))->toBe(pfsgAllOpen())
        ->and(pfsgReads($this, $client, $paid, pfsgMessage($paid, 'pfsg paid words')))->toBe(pfsgAllClosed());

    $this->actingAs($client)->postJson(route('sessions.video.join', ['sessionId' => $free->id]))->assertOk();
    $this->actingAs($client)->postJson(route('sessions.video.join', ['sessionId' => $paid->id]))->assertStatus(402);
    $this->actingAs($client)->postJson(route('transactions.initiate.session', ['sessionId' => $free->id]))->assertStatus(422);
});

// --- SCRUM-598: someone outside a public group or therapy ----------------------------------------------------------------

test('outside a public strict per-session group, a paid session is closed and a free one open, like an unpaid member', function () {
    ['group' => $group, 'member' => $member] = pfsgGroup(pfsgPaid('PER_SESSION'));
    $outsider = User::factory()->adult()->create();
    $free = pfsgSession($group, 'FREE');
    $paid = pfsgSession($group, 'PAID');
    $freeMessage = pfsgMessage($free, 'pfsg free words');
    $paidMessage = pfsgMessage($paid, 'pfsg paid words');

    foreach ([$outsider, $member] as $user) {
        expect(pfsgReads($this, $user, $paid, $paidMessage))->toBe(pfsgAllClosed())
            ->and(pfsgReads($this, $user, $free, $freeMessage))->toBe(pfsgAllOpen());
    }

    $this->actingAs($outsider)->getJson(route('api.session.messages.get', ['sessionId' => $paid->id]))->assertDontSee('pfsg paid words');
});

test('outside a public strict per-therapy group, every session is closed, a free-flagged one included', function () {
    ['group' => $group] = pfsgGroup(pfsgPaid('PER_THERAPY'));
    $outsider = User::factory()->adult()->create();
    $paid = pfsgSession($group, 'PAID');
    $free = pfsgSession($group, 'FREE');

    expect(pfsgReads($this, $outsider, $paid, pfsgMessage($paid, 'pfsg paid words')))->toBe(pfsgAllClosed())
        ->and(pfsgReads($this, $outsider, $free, pfsgMessage($free, 'pfsg free words')))->toBe(pfsgAllClosed());
});

test('someone who paid for a public group\'s session but is not a member reads it as an outsider', function () {
    ['group' => $group] = pfsgGroup(pfsgPaid('PER_SESSION'));
    $former = User::factory()->adult()->create();
    $paid = pfsgSession($group, 'PAID');
    Transaction::factory()->create(['for_type' => Session::class, 'for_id' => $paid->id, 'user_id' => $former->id, 'status' => 'SUCCESS']);

    expect(pfsgReads($this, $former, $paid, pfsgMessage($paid, 'pfsg paid words')))->toBe(pfsgAllClosed());
});

test('a public group with the gate off, or a free group, stays open to outsiders as before', function (array $attributes) {
    ['group' => $group] = pfsgGroup($attributes);
    $session = pfsgSession($group, 'PAID');

    expect(pfsgReads($this, User::factory()->adult()->create(), $session, pfsgMessage($session, 'pfsg public words')))->toBe(pfsgAllOpen());
})->with([
    'paid, gate off' => [pfsgPaid('PER_SESSION', strict: false)],
    'free group' => [['payment_type' => 'FREE', 'payment_data' => null]],
]);

test('a paid member and the counsellor of a public strict group still read its paid session', function () {
    ['group' => $group, 'member' => $member, 'counsellorUser' => $counsellorUser] = pfsgGroup(pfsgPaid('PER_SESSION'));
    $paid = pfsgSession($group, 'PAID');
    $message = pfsgMessage($paid, 'pfsg paid words');
    Transaction::factory()->create(['for_type' => Session::class, 'for_id' => $paid->id, 'user_id' => $member->id, 'status' => 'SUCCESS']);

    expect(pfsgReads($this, $member, $paid, $message))->toBe(pfsgAllOpen())
        ->and(pfsgReads($this, $counsellorUser, $paid, $message))->toBe(pfsgAllOpen());
});

test('outside a private group nothing is readable, a free session included', function () {
    ['group' => $group] = pfsgGroup(['public' => false, ...pfsgPaid('PER_SESSION')]);
    $outsider = User::factory()->adult()->create();
    $free = pfsgSession($group, 'FREE');

    expect(pfsgReads($this, $outsider, $free, pfsgMessage($free, 'pfsg free words')))->toBe(pfsgAllClosed());
});

test('an outsider can never join a public group\'s video, free session or not', function () {
    app()->instance(VideoProviderInterface::class, pfsgVideoProvider());
    ['group' => $group] = pfsgGroup(pfsgPaid('PER_SESSION'));

    $this->actingAs(User::factory()->adult()->create())
        ->postJson(route('sessions.video.join', ['sessionId' => pfsgSession($group, 'FREE')->id]))
        ->assertStatus(422);
});

test('outside a public strict one-to-one therapy, a paid session is closed and a free one open', function () {
    ['therapy' => $therapy, 'client' => $client, 'counsellorUser' => $counsellorUser] = pfsgTherapy(pfsgPaid('PER_SESSION'));
    $outsider = User::factory()->adult()->create();
    $paid = pfsgSession($therapy, 'PAID');
    $free = pfsgSession($therapy, 'FREE');
    $paidMessage = pfsgMessage($paid, 'pfsg paid words');

    expect(pfsgReads($this, $outsider, $paid, $paidMessage))->toBe(pfsgAllClosed())
        ->and(pfsgReads($this, $outsider, $free, pfsgMessage($free, 'pfsg free words')))->toBe(pfsgAllOpen())
        ->and(pfsgReads($this, $counsellorUser, $paid, $paidMessage))->toBe(pfsgAllOpen());

    Transaction::factory()->create(['for_type' => Session::class, 'for_id' => $paid->id, 'user_id' => $client->id, 'status' => 'SUCCESS']);
    expect(pfsgReads($this, $client, $paid, $paidMessage))->toBe(pfsgAllOpen());
});

test('an in-person paid session\'s attendance is closed outside a public strict group, a free one\'s open', function () {
    ['group' => $group] = pfsgGroup(pfsgPaid('PER_SESSION'));
    $outsider = User::factory()->adult()->create();
    $paid = pfsgSession($group, 'PAID', ['type' => 'IN_PERSON']);
    $free = pfsgSession($group, 'FREE', ['type' => 'IN_PERSON']);

    $this->actingAs($outsider)->getJson(route('api.session.attendance.index', ['sessionId' => $paid->id]))->assertStatus(422);
    $this->actingAs($outsider)->getJson(route('api.session.attendance.index', ['sessionId' => $free->id]))->assertOk();
});

// SCRUM-598 (review): GET /api/topics/{topicId}/messages -- with no session asked for, only the messages of sessions the
// viewer may read; a session asked for must be one of the topic's own therapy.
function pfsgTopic(GroupTherapy $group): array
{
    $counsellor = $group->counsellors()->first();
    $topic = $group->topics()->create(['name' => 'Sleep', 'description' => 'About sleep', 'counsellor_id' => $counsellor->id]);
    $messages = [];

    foreach (['PAID', 'FREE'] as $paymentType) {
        $session = pfsgSession($group, $paymentType);
        $topic->sessions()->attach($session->id);
        $message = pfsgMessage($session, "pfsg {$paymentType} topic words");
        $message->update(['therapy_topic_id' => $topic->id]);
        $messages[$paymentType] = [$session, $message];
    }

    return [$topic, $messages];
}

function pfsgTopicIds($test, User $user, $topic, ?int $sessionId = null): array
{
    $response = $test->actingAs($user)->getJson(route('api.topic.messages.get', ['topicId' => $topic->id, ...($sessionId ? ['sessionId' => $sessionId] : [])]))->assertOk();

    return collect($response->json('data') ?? [])->pluck('id')->all();
}

test('topic messages: an outsider of a public strict per-session group and an unpaid member read only the free session\'s', function () {
    ['group' => $group, 'member' => $member, 'counsellorUser' => $counsellorUser] = pfsgGroup(pfsgPaid('PER_SESSION'));
    [$topic, $messages] = pfsgTopic($group);
    [$paidSession, $paidMessage] = $messages['PAID'];
    [$freeSession, $freeMessage] = $messages['FREE'];
    $elsewhere = pfsgSession(pfsgGroup()['group'], 'FREE');

    foreach ([User::factory()->adult()->create(), $member] as $user) {
        expect(pfsgTopicIds($this, $user, $topic))->toBe([$freeMessage->id])
            ->and(pfsgTopicIds($this, $user, $topic, $paidSession->id))->toBe([])
            ->and(pfsgTopicIds($this, $user, $topic, $freeSession->id))->toBe([$freeMessage->id])
            ->and(pfsgTopicIds($this, $user, $topic, $elsewhere->id))->toBe([]);
    }

    expect(pfsgTopicIds($this, $counsellorUser, $topic))->toEqualCanonicalizing([$paidMessage->id, $freeMessage->id]);
});

test('topic messages: a paid member reads the paid session\'s too; under per-therapy an unpaid member reads none', function () {
    ['group' => $group, 'member' => $member] = pfsgGroup(pfsgPaid('PER_SESSION'));
    [$topic, $messages] = pfsgTopic($group);
    Transaction::factory()->create(['for_type' => Session::class, 'for_id' => $messages['PAID'][0]->id, 'user_id' => $member->id, 'status' => 'SUCCESS']);

    expect(pfsgTopicIds($this, $member, $topic))->toEqualCanonicalizing([$messages['PAID'][1]->id, $messages['FREE'][1]->id]);

    ['group' => $perTherapy, 'member' => $unpaid] = pfsgGroup(pfsgPaid('PER_THERAPY'));
    [$perTherapyTopic] = pfsgTopic($perTherapy);

    expect(pfsgTopicIds($this, $unpaid, $perTherapyTopic))->toBe([])
        ->and(pfsgTopicIds($this, User::factory()->adult()->create(), $perTherapyTopic))->toBe([]);
});
