<?php

use App\Actions\Session\GetClientUpcomingSessionsAction;
use App\Enums\CounsellorGroupTherapyStateEnum;
use App\Enums\RequestStatusEnum;
use App\Enums\RequestTypeEnum;
use App\Enums\SessionStatusEnum;
use App\Enums\TherapyStatusEnum;
use App\Http\Controllers\GuardianHubController;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\Guardianship;
use App\Models\Request;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use Database\Seeders\MySessionsAndGuardianHubDemoSeeder;
use Inertia\Testing\AssertableInertia;

// SCRUM-524: "My sessions" (/my-sessions) -- a client's own upcoming sessions across their therapies and groups -- and
// the guardian hub (/guardian/wards) -- the requests waiting on a guardian's answer. Helpers are file-local and
// msgh-prefixed (--parallel).

function msghCounsellor(): Counsellor
{
    return Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
}

function msghTherapy(User $client, ?Counsellor $counsellor = null, array $attributes = []): Therapy
{
    return Therapy::factory()->create([
        'addedby_type' => User::class, 'addedby_id' => $client->id, 'counsellor_id' => ($counsellor ?? msghCounsellor())->id,
        'status' => TherapyStatusEnum::in_session->value, 'payment_type' => 'FREE', 'public' => false, ...$attributes,
    ]);
}

function msghGroup(array $attributes = []): GroupTherapy
{
    $counsellor = msghCounsellor();
    $group = GroupTherapy::factory()->create([
        'addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id, 'status' => TherapyStatusEnum::in_session->value, ...$attributes,
    ]);
    $group->counsellors()->attach($counsellor->id, ['state' => CounsellorGroupTherapyStateEnum::active->value, 'role' => 'NORMAL']);

    return $group;
}

function msghJoin(GroupTherapy $group, User $member, array $pivot = []): void
{
    $group->users()->attach($member->id, ['anonymous' => false, 'background_story' => 'msgh', 'was_minor_at_join' => false, ...$pivot]);
}

function msghSession(Therapy|GroupTherapy $for, array $attributes = []): Session
{
    $counsellor = $for instanceof Therapy ? $for->counsellor : $for->counsellors()->first();

    return Session::factory()->create([
        'for_type' => $for::class, 'for_id' => $for->id, 'addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id,
        'status' => SessionStatusEnum::pending->value, 'payment_type' => 'FREE', 'type' => 'ONLINE',
        'start_time' => now()->addDay(), 'end_time' => now()->addDay()->addHour(), ...$attributes,
    ]);
}

function msghSessionIds(AssertableInertia $page): array
{
    return collect($page->toArray()['props']['sessions']['items'])->pluck('id')->all();
}

function msghMinor(): User
{
    return User::factory()->create(['dob' => now()->subYears(15)->toDateString()]);
}

function msghGuardianOf(User $ward, ?User $guardian = null): User
{
    $guardian ??= User::factory()->adult()->create();
    Guardianship::query()->create(['guardian_id' => $guardian->id, 'ward_id' => $ward->id]);

    return $guardian;
}

function msghRequest(string $type, $from, $to, $for, array $attributes = []): Request
{
    $request = new Request(['type' => $type, 'data' => [], 'status' => RequestStatusEnum::pending->value, ...$attributes]);
    $request->from()->associate($from);
    if ($to) {
        $request->to()->associate($to);
    }
    $request->for()->associate($for);
    $request->save();

    return $request;
}

function msghDobChange(User $ward, ?User $to = null, array $attributes = []): Request
{
    return msghRequest(RequestTypeEnum::dobChange->value, $ward, $to, $ward, [
        'data' => ['newDob' => now()->subYears(30)->toDateString(), 'priorDob' => $ward->dob->toDateString()], ...$attributes,
    ]);
}

function msghApprovalIds(AssertableInertia $page): array
{
    return collect($page->toArray()['props']['approvals']['items'])->pluck('id')->all();
}

// --- signing in --------------------------------------------------------------------------------------------------------

test('a guest is sent to sign in', function (string $name) {
    $this->get(route($name))->assertRedirect(route('login'));
})->with(['sessions.mine', 'guardian.wards']);

test('neither page answers anything but GET', function (string $name) {
    $this->actingAs(User::factory()->adult()->create())->post(route($name))->assertStatus(405);
})->with(['sessions.mine', 'guardian.wards']);

// --- My sessions -------------------------------------------------------------------------------------------------------

test('a client sees their upcoming sessions across every therapy and group, earliest first, a running one included', function () {
    $client = User::factory()->adult()->create();
    $therapy = msghTherapy($client);
    $anonymous = msghTherapy($client, attributes: ['anonymous' => true]);
    $member = msghGroup();
    msghJoin($member, $client);
    $created = GroupTherapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $client->id, 'status' => TherapyStatusEnum::in_session->value]);
    $created->counsellors()->attach(msghCounsellor()->id, ['state' => CounsellorGroupTherapyStateEnum::active->value, 'role' => 'NORMAL']);

    $running = msghSession($therapy, ['status' => SessionStatusEnum::in_session->value, 'start_time' => now()->subMinutes(10), 'end_time' => now()->addMinutes(50)]);
    $groupSoon = msghSession($member, ['start_time' => now()->addHours(2), 'end_time' => now()->addHours(3)]);
    $anonymousLater = msghSession($anonymous, ['start_time' => now()->addDays(3), 'end_time' => now()->addDays(3)->addHour()]);
    $createdLater = msghSession($created, ['start_time' => now()->addDays(5), 'end_time' => now()->addDays(5)->addHour()]);

    $this->actingAs($client)->get(route('sessions.mine'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Sessions/Mine')
            ->where('sessions.total', 4)
            ->where('sessions.items.0.forType', 'individual')
            ->where('sessions.items.0.for', ['id' => $therapy->id, 'name' => $therapy->name])
            ->where('sessions.items.1.forType', 'group')
            ->where('sessions.items.1.for.id', $member->id)
            ->tap(fn ($page) => expect(msghSessionIds($page))->toBe([$running->id, $groupSoon->id, $anonymousLater->id, $createdLater->id])));
});

test('a strictly gated group or therapy not yet paid for keeps its sessions\' names hidden, until it is paid', function () {
    $client = User::factory()->adult()->create();
    $gated = ['payment_type' => 'PAID', 'payment_data' => ['per' => 'PER_THERAPY', 'amount' => 50, 'currency' => 'GHS', 'strictPaymentGate' => true]];
    $group = msghGroup($gated);
    msghJoin($group, $client);
    $therapy = msghTherapy($client, attributes: $gated);
    // PAID: a FREE session is never behind the gate (SCRUM-597).
    $groupSession = msghSession($group, ['name' => 'msgh secret group topic', 'payment_type' => 'PAID']);
    $therapySession = msghSession($therapy, ['name' => 'msgh secret therapy topic', 'payment_type' => 'PAID', 'start_time' => now()->addDays(2), 'end_time' => now()->addDays(2)->addHour()]);

    $this->actingAs($client)->get(route('sessions.mine'))
        ->assertOk()
        ->assertDontSee('msgh secret')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('sessions.total', 2)
            ->where('sessions.items.0.id', $groupSession->id)
            ->where('sessions.items.0.paymentLocked', true)
            ->where('sessions.items.0.name', __('my_sessions.payment_needed'))
            ->where('sessions.items.1.paymentLocked', true));

    Transaction::factory()->create(['for_type' => GroupTherapy::class, 'for_id' => $group->id, 'user_id' => $client->id, 'status' => 'SUCCESS']);

    $this->actingAs($client)->get(route('sessions.mine'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('sessions.items.0.paymentLocked', false)
            ->where('sessions.items.0.name', 'msgh secret group topic')
            ->where('sessions.items.1.paymentLocked', true)
            ->where('sessions.items.1.id', $therapySession->id));
});

test('finished, past, ended-therapy, help-chat and left-group sessions are not listed', function () {
    $client = User::factory()->adult()->create();
    $therapy = msghTherapy($client);
    $kept = msghSession($therapy);

    foreach (SessionStatusEnum::finished() as $status) {
        msghSession($therapy, ['status' => $status]);
    }
    msghSession($therapy, ['start_time' => now()->subHours(3), 'end_time' => now()->subHours(2)]); // missed, over
    msghSession(msghTherapy($client, attributes: ['status' => TherapyStatusEnum::ended->value]));
    msghSession(msghTherapy($client, attributes: ['is_help_chat' => true]));
    msghSession($therapy, ['is_help_chat' => true]);
    $left = msghGroup();
    msghJoin($left, $client, ['left_at' => now()->subDay()]);
    msghSession($left);

    $this->actingAs($client)->get(route('sessions.mine'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('sessions.total', 1)
            ->tap(fn ($page) => expect(msghSessionIds($page))->toBe([$kept->id])));
});

test('only their own sessions as a client: not another client\'s, not a ward\'s, not a therapy they counsel', function () {
    $client = User::factory()->adult()->create();
    $own = msghSession(msghTherapy($client));

    // Another client's therapy and group.
    msghSession(msghTherapy(User::factory()->adult()->create()));
    $othersGroup = msghGroup();
    msghJoin($othersGroup, User::factory()->adult()->create());
    msghSession($othersGroup);
    // Their ward's therapy -- guardians see those on the hub, not here.
    $ward = msghMinor();
    msghGuardianOf($ward, $client);
    msghSession(msghTherapy($ward));
    // A therapy they counsel (they're also a counsellor).
    $asCounsellor = Counsellor::factory()->create(['user_id' => $client->id]);
    msghSession(msghTherapy(User::factory()->adult()->create(), $asCounsellor));

    $this->actingAs($client)->get(route('sessions.mine'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('sessions.total', 1)
            ->tap(fn ($page) => expect(msghSessionIds($page))->toBe([$own->id])));
});

test('a minor client sees their own sessions too', function () {
    $minor = msghMinor();
    $session = msghSession(msghTherapy($minor));

    $this->actingAs($minor)->get(route('sessions.mine'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->tap(fn ($page) => expect(msghSessionIds($page))->toBe([$session->id])));
});

test('a row says nothing about the people in it, in an anonymous therapy or any other', function () {
    $client = User::factory()->adult()->create();
    msghSession(msghTherapy($client, attributes: ['anonymous' => true]));
    $group = msghGroup(['anonymous' => true]);
    msghJoin($group, $client, ['anonymous' => true]);
    msghSession($group);

    $this->actingAs($client)->get(route('sessions.mine'))
        ->assertInertia(fn (AssertableInertia $page) => $page->tap(function ($page) {
            foreach ($page->toArray()['props']['sessions']['items'] as $row) {
                expect(array_keys($row))->toBe(['id', 'name', 'paymentLocked', 'type', 'status', 'startTime', 'endTime', 'forType', 'for'])
                    ->and(array_keys($row['for']))->toBe(['id', 'name']);
            }
        }));
});

test('a client with no sessions gets an empty list; at most SHOWN rows, with the total', function () {
    $this->actingAs($empty = User::factory()->adult()->create())->get(route('sessions.mine'))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('sessions.total', 0)->where('sessions.items', []));

    $client = User::factory()->adult()->create();
    $therapy = msghTherapy($client);
    foreach (range(1, GetClientUpcomingSessionsAction::SHOWN + 1) as $i) {
        msghSession($therapy, ['start_time' => now()->addHours($i), 'end_time' => now()->addHours($i)->addMinutes(30)]);
    }

    $this->actingAs($client)->get(route('sessions.mine'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('sessions.total', GetClientUpcomingSessionsAction::SHOWN + 1)
            ->has('sessions.items', GetClientUpcomingSessionsAction::SHOWN));
});

// --- the guardian hub --------------------------------------------------------------------------------------------------

test('a minor is sent home: only adults can be guardians', function () {
    $this->actingAs(msghMinor())->get(route('guardian.wards'))
        ->assertRedirect(route('home'))
        ->assertSessionHasErrors(['alert' => GuardianHubController::NOT_AN_ADULT]);
});

test('an adult who is no one\'s guardian gets the hub with nothing waiting', function () {
    // Someone else's ward's request is never theirs.
    $ward = msghMinor();
    msghDobChange($ward, msghGuardianOf($ward));

    $this->actingAs(User::factory()->adult()->create())->get(route('guardian.wards'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Guardian/Wards')
            ->where('approvals.total', 0)
            ->where('approvals.items', []));
});

test('a guardian sees their wards\' date-of-birth changes and requests to be someone\'s guardian -- nothing else', function () {
    $ward = msghMinor();
    $otherGuardian = msghGuardianOf($ward);
    $guardian = msghGuardianOf($ward);
    // Addressed to the other guardian: any of a ward's guardians answers it.
    $dobChange = msghDobChange($ward, $otherGuardian);
    $asking = msghMinor();
    $guardianship = msghRequest(RequestTypeEnum::guardianship->value, $asking, $guardian, $asking);

    // Not waiting: already answered.
    msghDobChange($ward, $guardian, ['status' => RequestStatusEnum::accepted->value]);
    // Not a guardian's request (another type addressed to them).
    msghRequest(RequestTypeEnum::groupTherapyMembership->value, User::factory()->adult()->create(), $guardian, msghGroup());
    // Not their ward's.
    $strangersWard = msghMinor();
    msghDobChange($strangersWard, msghGuardianOf($strangersWard));
    // One they sent is never "waiting for their answer".
    msghRequest(RequestTypeEnum::guardianship->value, $guardian, User::factory()->adult()->create(), $guardian);

    $this->actingAs($guardian)->get(route('guardian.wards'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('approvals.total', 2)
            ->tap(fn ($page) => expect(msghApprovalIds($page))->toBe([$guardianship->id, $dobChange->id])));
});

test('a guardian whose guardianship ended no longer sees the ward\'s request, even one addressed to them', function () {
    $ward = msghMinor();
    $guardian = msghGuardianOf($ward);
    msghDobChange($ward, $guardian);
    Guardianship::query()->where('guardian_id', $guardian->id)->delete();

    $this->actingAs($guardian)->get(route('guardian.wards'))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('approvals.total', 0));
});

test('the hub shows at most APPROVALS_SHOWN requests, newest first, with the total', function () {
    $guardian = User::factory()->adult()->create();
    $ids = [];
    foreach (range(1, GuardianHubController::APPROVALS_SHOWN + 2) as $i) {
        $ward = msghMinor();
        msghGuardianOf($ward, $guardian);
        $ids[] = msghDobChange($ward, $guardian)->id;
    }

    $this->actingAs($guardian)->get(route('guardian.wards'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('approvals.total', GuardianHubController::APPROVALS_SHOWN + 2)
            ->tap(fn ($page) => expect(msghApprovalIds($page))->toBe(array_slice(array_reverse($ids), 0, GuardianHubController::APPROVALS_SHOWN))));
});

test('the ward lists the hub loads still show only the guardian\'s own wards\' therapies', function () {
    $ward = msghMinor();
    $guardian = msghGuardianOf($ward);
    $wardTherapy = msghTherapy($ward);
    $strangersWard = msghMinor();
    msghGuardianOf($strangersWard);
    msghTherapy($strangersWard);

    $this->actingAs($guardian)->getJson(route('api.therapies.ward'))
        ->assertOk()
        ->assertJsonPath('data.*.id', [$wardTherapy->id]);
    $this->actingAs(User::factory()->adult()->create())->getJson(route('api.therapies.ward'))
        ->assertOk()
        ->assertJsonCount(0, 'data');
});

// --- seed data ---------------------------------------------------------------------------------------------------------

test('the demo seeder gives a client upcoming sessions and a guardian a ward with two requests to answer', function () {
    $this->seed(MySessionsAndGuardianHubDemoSeeder::class);
    $this->seed(MySessionsAndGuardianHubDemoSeeder::class); // again: skipped, nothing doubled

    $client = User::query()->where('username', MySessionsAndGuardianHubDemoSeeder::CLIENT)->firstOrFail();
    $guardian = User::query()->where('username', MySessionsAndGuardianHubDemoSeeder::GUARDIAN)->firstOrFail();
    $ward = User::query()->where('username', MySessionsAndGuardianHubDemoSeeder::WARD)->firstOrFail();

    $this->actingAs($client)->get(route('sessions.mine'))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('sessions.total', 5));

    // Another person signs in (the session remembers the first one's password hash).
    $this->flushSession();
    $this->actingAs($guardian)->get(route('guardian.wards'))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('approvals.total', 2));
    $this->actingAs($guardian)->getJson(route('api.therapies.ward'))->assertJsonCount(1, 'data');
    $this->actingAs($guardian)->getJson(route('api.group.therapies.ward'))->assertJsonCount(1, 'data');
    expect($ward->isAdult())->toBeFalse();
});
