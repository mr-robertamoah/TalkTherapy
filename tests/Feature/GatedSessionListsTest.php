<?php

use App\Enums\CounsellorGroupTherapyStateEnum;
use App\Enums\SessionStatusEnum;
use App\Enums\TherapyStatusEnum;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\TherapyTopic;
use App\Models\Transaction;
use App\Models\User;
use Inertia\Testing\AssertableInertia;

// SCRUM-601: a paid session the strict payment gate keeps from the viewer (a guest, an outsider of a public therapy,
// an unpaid member) is listed by its time, status and a "Paid session" label only -- never its name, about, topics,
// cases or current topic -- and a topic tied only to such sessions is left out of topic lists. An unpaid member of a
// public strict therapy is asked to pay on page load like in a private one; outsiders still see the public page.

function gslPaid(string $per): array
{
    return ['payment_type' => 'PAID', 'payment_data' => ['per' => $per, 'amount' => 50, 'currency' => 'GHS', 'strictPaymentGate' => true]];
}

/** @return array{therapy: Therapy, counsellor: Counsellor, client: User} */
function gslTherapy(string $per, array $attributes = []): array
{
    $client = User::factory()->adult()->create();
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
    $therapy = Therapy::factory()->create([
        'addedby_type' => User::class, 'addedby_id' => $client->id, 'counsellor_id' => $counsellor->id,
        'status' => TherapyStatusEnum::in_session->value, 'public' => true, 'session_type' => 'PERIODIC', 'max_sessions' => 5,
        ...gslPaid($per), ...$attributes,
    ]);

    return compact('therapy', 'counsellor', 'client');
}

/** @return array{group: GroupTherapy, counsellor: Counsellor, member: User} */
function gslGroup(string $per): array
{
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
    $group = GroupTherapy::factory()->create([
        'addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id, 'status' => TherapyStatusEnum::in_session->value,
        'public' => true, 'session_type' => 'PERIODIC', 'max_sessions' => 5, ...gslPaid($per),
    ]);
    $group->counsellors()->attach($counsellor->id, ['state' => CounsellorGroupTherapyStateEnum::active->value, 'role' => 'NORMAL']);
    $member = User::factory()->adult()->create();
    $group->users()->attach($member->id, ['anonymous' => false, 'was_minor_at_join' => false, 'created_at' => now()->subMonth()]);

    return compact('group', 'counsellor', 'member');
}

function gslSession(Therapy|GroupTherapy $for, Counsellor $counsellor, string $paymentType, string $name): Session
{
    return Session::factory()->create([
        'for_type' => $for::class, 'for_id' => $for->id, 'addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id,
        'status' => SessionStatusEnum::held->value, 'payment_type' => $paymentType, 'type' => 'ONLINE',
        'name' => $name, 'about' => "{$name} about",
        'start_time' => now()->subDays(2), 'end_time' => now()->subDays(2)->addHour(),
    ]);
}

function gslTopic(Therapy|GroupTherapy $for, Counsellor $counsellor, string $name, array $sessions = []): TherapyTopic
{
    $topic = $for->topics()->create(['name' => $name, 'description' => 'x', 'counsellor_id' => $counsellor->id]);
    $topic->sessions()->attach(collect($sessions)->pluck('id')->all());

    return $topic;
}

function gslPay(mixed $for, User $payer): void
{
    Transaction::factory()->create(['for_type' => $for::class, 'for_id' => $for->id, 'user_id' => $payer->id, 'status' => 'SUCCESS', 'amount' => 5000, 'currency' => 'GHS']);
}

function gslSessions($test, ?User $viewer, Therapy $therapy): array
{
    $test = $viewer ? $test->actingAs($viewer) : $test;

    return collect($test->getJson(route('api.sessions.get', ['therapyId' => $therapy->id]))->assertOk()->json('data'))->keyBy('id')->all();
}

function gslTopicNames($test, ?User $viewer, Therapy $therapy): array
{
    $test = $viewer ? $test->actingAs($viewer) : $test;

    return collect($test->getJson(route('api.topics.get', ['therapyId' => $therapy->id]))->assertOk()->json('data'))->pluck('name')->sort()->values()->all();
}

test('outsiders and guests see a gated paid session only by its time, status and a paid-session label', function () {
    $t = gslTherapy('PER_THERAPY');
    $session = gslSession($t['therapy'], $t['counsellor'], 'PAID', 'gsl secret grief');
    $session->topics()->attach(gslTopic($t['therapy'], $t['counsellor'], 'gsl topic')->id);

    foreach ([User::factory()->adult()->create(), null] as $viewer) {
        $row = gslSessions($this, $viewer, $t['therapy'])[$session->id];

        expect($row['name'])->toBe(__('sessions.paid_session'))
            ->and($row['about'])->toBeNull()
            ->and($row['topics'])->toBe([])
            ->and($row['cases'])->toBe([])
            ->and($row['currentTopic'])->toBeNull()
            ->and($row['contentGated'])->toBeTrue()
            ->and($row['status'])->toBe(SessionStatusEnum::held->value)
            ->and($row['startTime'])->not->toBeNull()
            ->and(json_encode($row))->not->toContain('gsl secret grief');
    }
});

test('the counsellor and a client who has paid see the session in full', function () {
    $t = gslTherapy('PER_THERAPY');
    $session = gslSession($t['therapy'], $t['counsellor'], 'PAID', 'gsl open name');

    expect(gslSessions($this, $t['counsellor']->user, $t['therapy'])[$session->id]['name'])->toBe('gsl open name');

    gslPay($t['therapy'], $t['client']);
    $row = gslSessions($this, $t['client'], $t['therapy'])[$session->id];
    expect($row['name'])->toBe('gsl open name')->and($row['contentGated'])->toBeFalse();
});

test('an unpaid client of a public strict therapy sees the session list masked too', function () {
    $t = gslTherapy('PER_THERAPY');
    $session = gslSession($t['therapy'], $t['counsellor'], 'PAID', 'gsl unpaid view');

    expect(gslSessions($this, $t['client'], $t['therapy'])[$session->id]['name'])->toBe(__('sessions.paid_session'));
});

test('under PER_SESSION only the paid session is masked; a free one shows in full; a non-strict therapy masks nothing', function () {
    $t = gslTherapy('PER_SESSION');
    $paid = gslSession($t['therapy'], $t['counsellor'], 'PAID', 'gsl paid one');
    $free = gslSession($t['therapy'], $t['counsellor'], 'FREE', 'gsl free one');
    $outsider = User::factory()->adult()->create();

    $rows = gslSessions($this, $outsider, $t['therapy']);
    expect($rows[$paid->id]['name'])->toBe(__('sessions.paid_session'))
        ->and($rows[$free->id]['name'])->toBe('gsl free one');

    // The client paid for that one session: theirs to read.
    gslPay($paid, $t['client']);
    expect(gslSessions($this, $t['client'], $t['therapy'])[$paid->id]['name'])->toBe('gsl paid one');

    $open = gslTherapy('PER_SESSION', ['payment_data' => ['per' => 'PER_SESSION', 'amount' => 50, 'currency' => 'GHS', 'strictPaymentGate' => false]]);
    $openSession = gslSession($open['therapy'], $open['counsellor'], 'PAID', 'gsl trust based');
    expect(gslSessions($this, $outsider, $open['therapy'])[$openSession->id]['name'])->toBe('gsl trust based');
});

test('topic lists leave out topics tied only to gated sessions, and list only readable sessions under a topic', function () {
    $t = gslTherapy('PER_SESSION');
    $paid = gslSession($t['therapy'], $t['counsellor'], 'PAID', 'gsl paid hidden');
    $free = gslSession($t['therapy'], $t['counsellor'], 'FREE', 'gsl free shown');
    gslTopic($t['therapy'], $t['counsellor'], 'gsl only paid', [$paid]);
    gslTopic($t['therapy'], $t['counsellor'], 'gsl mixed', [$paid, $free]);
    gslTopic($t['therapy'], $t['counsellor'], 'gsl no session');
    $outsider = User::factory()->adult()->create();

    expect(gslTopicNames($this, $outsider, $t['therapy']))->toBe(['gsl mixed', 'gsl no session'])
        ->and(gslTopicNames($this, null, $t['therapy']))->toBe(['gsl mixed', 'gsl no session'])
        ->and(gslTopicNames($this, $t['counsellor']->user, $t['therapy']))->toBe(['gsl mixed', 'gsl no session', 'gsl only paid']);

    $mixed = collect($this->actingAs($outsider)->getJson(route('api.topics.get', ['therapyId' => $t['therapy']->id]))->json('data'))->firstWhere('name', 'gsl mixed');
    expect(collect($mixed['sessions'])->pluck('id')->all())->toBe([$free->id])
        ->and(json_encode($mixed))->not->toContain('gsl paid hidden');
});

test('an unpaid client of a public strict therapy is asked to pay on page load; an outsider still sees the page, masked', function () {
    $t = gslTherapy('PER_THERAPY');
    gslSession($t['therapy'], $t['counsellor'], 'PAID', 'gsl page secret');
    gslTopic($t['therapy'], $t['counsellor'], 'gsl page topic', [Session::query()->where('name', 'gsl page secret')->first()]);

    $this->actingAs($t['client'])->get("/therapies/{$t['therapy']->id}")
        ->assertRedirect(route('home'))
        ->assertSessionHas('paymentRequired', true)
        ->assertSessionHas('paymentRequiredTherapyId', (string) $t['therapy']->id);

    $this->actingAs(User::factory()->adult()->create())->get("/therapies/{$t['therapy']->id}")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('recentSessions.0.name', __('sessions.paid_session'))
            ->where('recentSessions.0.contentGated', true)
            ->where('recentTopics', []));

    gslPay($t['therapy'], $t['client']);
    $this->actingAs($t['client'])->get("/therapies/{$t['therapy']->id}")->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('recentSessions.0.name', 'gsl page secret'));
});

test('an unpaid member of a public strict group is asked to pay on page load; an outsider sees the group masked', function () {
    $g = gslGroup('PER_THERAPY');
    gslSession($g['group'], $g['counsellor'], 'PAID', 'gsl group secret');

    $this->actingAs($g['member'])->get("/group-therapies/{$g['group']->id}")
        ->assertRedirect(route('home'))
        ->assertSessionHas('paymentRequired', true)
        ->assertSessionHas('paymentRequiredGroupTherapyId', (string) $g['group']->id);

    $this->actingAs(User::factory()->adult()->create())->get("/group-therapies/{$g['group']->id}")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('recentSessions.0.name', __('sessions.paid_session')));

    $this->actingAs($g['counsellor']->user)->get("/group-therapies/{$g['group']->id}")->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('recentSessions.0.name', 'gsl group secret'));
});
