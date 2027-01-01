<?php

use App\Actions\Session\GetGatedSessionIdsForViewerAction;
use App\Enums\CounsellorGroupTherapyStateEnum;
use App\Enums\SessionStatusEnum;
use App\Enums\TherapyStatusEnum;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\Message;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\TherapyTopic;
use App\Models\User;
use Database\Seeders\ChatFilterDemoSeeder;
use Inertia\Testing\AssertableInertia;

// SCRUM-613: the chat's session picker opens on the latest session with messages. The session list says, for each
// session the viewer may read, whether it has any message (hasMessages), and with messagesFirst lists sessions with
// messages first. A session the strict payment gate keeps from the viewer never says, and never sorts ahead.

// A public therapy behind the strict payment gate, paid per session.
function cspStrict(): array
{
    return [
        'public' => true, 'payment_type' => 'PAID', 'session_type' => 'PERIODIC', 'max_sessions' => 5,
        'payment_data' => ['per' => 'PER_SESSION', 'amount' => 50, 'currency' => 'GHS', 'strictPaymentGate' => true],
    ];
}

/** @return array{therapy: Therapy, counsellor: Counsellor, client: User} */
function cspTherapy(array $attributes = []): array
{
    $client = User::factory()->adult()->create();
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
    $therapy = Therapy::factory()->create([
        'addedby_type' => User::class, 'addedby_id' => $client->id, 'counsellor_id' => $counsellor->id,
        'status' => TherapyStatusEnum::in_session->value, 'public' => false, 'payment_type' => 'FREE', ...$attributes,
    ]);

    return compact('therapy', 'counsellor', 'client');
}

function cspSession(array $t, string $name, int $daysAgo, string $paymentType = 'FREE'): Session
{
    return Session::factory()->create([
        'for_type' => Therapy::class, 'for_id' => $t['therapy']->id,
        'addedby_type' => Counsellor::class, 'addedby_id' => $t['counsellor']->id,
        'status' => SessionStatusEnum::held->value, 'type' => 'ONLINE', 'payment_type' => $paymentType, 'name' => $name,
        'start_time' => now()->subDays($daysAgo), 'end_time' => now()->subDays($daysAgo)->addHour(),
        'created_at' => now()->subDays($daysAgo),
    ]);
}

function cspMessage(array $t, Session $session): Message
{
    return Message::factory()->create([
        'for_id' => $session->id, 'for_type' => Session::class,
        'from_type' => User::class, 'from_id' => $t['client']->id,
        'content' => 'csp message', 'confidential' => false, 'type' => 'NORMAL',
    ]);
}

function cspList($test, ?User $viewer, Therapy $therapy, bool $messagesFirst = false): array
{
    $test = $viewer ? $test->actingAs($viewer) : $test;
    $query = ['therapyId' => $therapy->id, ...($messagesFirst ? ['messagesFirst' => 1] : [])];

    return $test->getJson(route('api.sessions.get', $query))->assertOk()->json('data');
}

test('each session in the list says whether it has messages, a deleted one included', function () {
    $t = cspTherapy();
    $withMessages = cspSession($t, 'csp with', 3);
    $deletedOnly = cspSession($t, 'csp deleted only', 2);
    $empty = cspSession($t, 'csp empty', 1);
    cspMessage($t, $withMessages);
    cspMessage($t, $deletedOnly)->delete();

    $rows = collect(cspList($this, $t['client'], $t['therapy']))->keyBy('id');

    expect($rows[$withMessages->id]['hasMessages'])->toBeTrue()
        ->and($rows[$deletedOnly->id]['hasMessages'])->toBeTrue()
        ->and($rows[$empty->id]['hasMessages'])->toBeFalse();
});

test('messagesFirst lists sessions with messages first, newest first within each; without it the order is unchanged', function () {
    $t = cspTherapy();
    $oldWith = cspSession($t, 'csp old with', 5);
    $newEmpty = cspSession($t, 'csp new empty', 1);
    $midWith = cspSession($t, 'csp mid with', 3);
    $oldEmpty = cspSession($t, 'csp old empty', 7);
    cspMessage($t, $oldWith);
    cspMessage($t, $midWith);

    expect(collect(cspList($this, $t['counsellor']->user, $t['therapy'], messagesFirst: true))->pluck('id')->all())
        ->toBe([$midWith->id, $oldWith->id, $newEmpty->id, $oldEmpty->id])
        ->and(collect(cspList($this, $t['counsellor']->user, $t['therapy']))->pluck('id')->all())
        ->toBe([$newEmpty->id, $midWith->id, $oldWith->id, $oldEmpty->id]);
});

test('a gated session never says it has messages and never sorts ahead, while the counsellor sees both', function () {
    $t = cspTherapy(cspStrict());
    $gated = cspSession($t, 'csp gated', 3, 'PAID');
    $free = cspSession($t, 'csp free empty', 1);
    cspMessage($t, $gated);
    $outsider = User::factory()->adult()->create();

    foreach ([$outsider, null, $t['client']] as $viewer) {
        $rows = cspList($this, $viewer, $t['therapy'], messagesFirst: true);
        $gatedRow = collect($rows)->firstWhere('id', $gated->id);

        expect(collect($rows)->pluck('id')->all())->toBe([$free->id, $gated->id])
            ->and($gatedRow['contentGated'])->toBeTrue()
            ->and($gatedRow)->not->toHaveKey('hasMessages');
    }

    $rows = cspList($this, $t['counsellor']->user, $t['therapy'], messagesFirst: true);
    expect(collect($rows)->pluck('id')->all())->toBe([$gated->id, $free->id])
        ->and($rows[0]['hasMessages'])->toBeTrue();
});

test('a guest listing a public therapy\'s sessions is never told which have messages, and gets them newest first', function () {
    $t = cspTherapy(['public' => true]);
    $older = cspSession($t, 'csp guest older with', 3);
    $newer = cspSession($t, 'csp guest newer empty', 1);
    cspMessage($t, $older);

    $rows = cspList($this, null, $t['therapy'], messagesFirst: true);

    expect(array_column($rows, 'id'))->toBe([$newer->id, $older->id])
        ->and(collect($rows)->every(fn ($row) => ! array_key_exists('hasMessages', $row)))->toBeTrue();
});

test('a private therapy\'s sessions stay hidden from someone outside it', function () {
    $t = cspTherapy();
    cspMessage($t, cspSession($t, 'csp private', 1));

    $this->actingAs(User::factory()->adult()->create())
        ->getJson(route('api.sessions.get', ['therapyId' => $t['therapy']->id, 'messagesFirst' => 1]))
        ->assertOk()->assertExactJson([]);
});

// Found while building the picker: Collection::each() stops at a callback that returns false, so an arrow function
// marking an open session (false) left every gated session after it unmarked -- listed in full.
test('every gated session in a list is marked, whatever comes before it', function () {
    $t = cspTherapy(cspStrict());
    $open = cspSession($t, 'csp open', 1);
    $gatedA = cspSession($t, 'csp gated a', 2, 'PAID');
    $gatedB = cspSession($t, 'csp gated b', 3, 'PAID');

    $marked = GetGatedSessionIdsForViewerAction::new()->mark($t['therapy'], null, collect([$open, $gatedA, $gatedB]));

    expect($marked->pluck('contentGated', 'id')->all())->toBe([$open->id => false, $gatedA->id => true, $gatedB->id => true]);
});

test('My sessions hides an unpaid session\'s name even when an open one comes first', function () {
    $t = cspTherapy([...cspStrict(), 'public' => false]);
    $free = cspSession($t, 'csp mine free', 1);
    $paid = cspSession($t, 'csp mine unpaid', 2, 'PAID');
    $free->update(['status' => SessionStatusEnum::pending->value, 'start_time' => now()->addDay(), 'end_time' => now()->addDay()->addHour()]);
    $paid->update(['status' => SessionStatusEnum::pending->value, 'start_time' => now()->addDays(2), 'end_time' => now()->addDays(2)->addHour()]);

    $this->actingAs($t['client'])->get(route('sessions.mine'))->assertOk()
        ->assertDontSee('csp mine unpaid')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('sessions.items.0.id', $free->id)
            ->where('sessions.items.0.paymentLocked', false)
            ->where('sessions.items.1.id', $paid->id)
            ->where('sessions.items.1.paymentLocked', true));
});

test('a group\'s sessions are listed by groupTherapyId, to its members only', function () {
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
    $group = GroupTherapy::factory()->create([
        'addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id, 'status' => TherapyStatusEnum::in_session->value,
        'public' => false, 'payment_type' => 'FREE',
    ]);
    $group->counsellors()->attach($counsellor->id, ['state' => CounsellorGroupTherapyStateEnum::active->value, 'role' => 'NORMAL']);
    $member = User::factory()->adult()->create();
    $group->users()->attach($member->id, ['anonymous' => false, 'was_minor_at_join' => false]);
    $session = Session::factory()->create([
        'for_type' => GroupTherapy::class, 'for_id' => $group->id, 'addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id,
        'status' => SessionStatusEnum::held->value, 'type' => 'ONLINE', 'payment_type' => 'FREE', 'name' => 'csp group session',
    ]);
    // A 1:1 therapy with the group's id is not what is listed.
    $url = route('api.sessions.get', ['therapyId' => $group->id, 'groupTherapyId' => $group->id, 'messagesFirst' => 1]);

    expect($this->actingAs($member)->getJson($url)->assertOk()->json('data.*.id'))->toBe([$session->id]);
    $this->actingAs(User::factory()->adult()->create())->getJson($url)->assertOk()->assertExactJson([]);
    $this->actingAs($member)->getJson(route('api.sessions.get', ['therapyId' => $group->id, 'groupTherapyId' => ['x']]))->assertUnprocessable();
});

test('the demo seeder gives a therapy that opens on a session with messages about a topic', function () {
    $client = User::factory()->adult()->create(['username' => 'maria_garcia']);
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create(['username' => 'sarah_johnson'])->id]);

    $this->seed(ChatFilterDemoSeeder::class);
    $this->seed(ChatFilterDemoSeeder::class);

    $therapy = Therapy::query()->where('name', ChatFilterDemoSeeder::THERAPY)->sole();
    expect($therapy->activeSession)->toBeNull();

    $rows = cspList($this, $client, $therapy, messagesFirst: true);
    expect(array_column($rows, 'name'))->toBe([
        'Chat Filter Demo: Second session', 'Chat Filter Demo: First session',
        'Chat Filter Demo: Missed session', 'Chat Filter Demo: In-person session',
    ])->and(array_column($rows, 'hasMessages'))->toBe([true, true, false, false])
        ->and(collect($rows[0]['topics'])->pluck('name')->all())->toBe(['Chat Filter Demo Topic: Sleep']);

    $sleep = TherapyTopic::query()->where('name', 'Chat Filter Demo Topic: Sleep')->sole();
    $this->actingAs($client)->getJson(route('api.topic.messages.get', ['topicId' => $sleep->id]))
        ->assertOk()->assertJsonCount(5, 'data');
    expect($counsellor->fresh()->addedSessions()->count())->toBe(4);
});
