<?php

use App\Enums\CounsellorGroupTherapyStateEnum;
use App\Enums\SessionStatusEnum;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\User;
use Database\Seeders\CalendarDemoSeeder;
use Inertia\Testing\AssertableInertia as Assert;

// SCRUM-521 (UI-12): a calendar event opens its session -- the therapy (or group) page with ?session=<id>, whose
// details come from api.sessions.show (useLinkedSession.js). These pin what that link relies on: the page still loads
// with the parameter, the fetched session says which therapy it belongs to (the page checks it), and the fetch refuses
// anyone the therapy doesn't involve.

function csl521Counsellor(): Counsellor
{
    return Counsellor::factory()->create(['user_id' => User::factory()->adult()]);
}

function csl521Therapy(Counsellor $counsellor, User $client): Therapy
{
    return Therapy::factory()->create([
        'addedby_type' => User::class,
        'addedby_id' => $client->id,
        'counsellor_id' => $counsellor->id,
    ]);
}

function csl521Session($for, Counsellor $counsellor): Session
{
    return Session::factory()->create([
        'for_id' => $for->id,
        'for_type' => $for::class,
        'addedby_type' => Counsellor::class,
        'addedby_id' => $counsellor->id,
        'status' => SessionStatusEnum::pending->value,
        'payment_type' => 'FREE',
        'start_time' => now()->addDays(2),
        'end_time' => now()->addDays(2)->addHour(),
    ]);
}

test('the calendar gives each event its session id and its therapy, which the link is built from', function () {
    $counsellor = csl521Counsellor();
    $therapy = csl521Therapy($counsellor, User::factory()->adult()->create());
    $session = csl521Session($therapy, $counsellor);

    $this->actingAs($counsellor->user)
        ->getJson(route('api.sessions.calendar', [
            'startDate' => now()->startOfWeek()->toDateTimeString(),
            'endDate' => now()->addWeeks(2)->endOfWeek()->toDateTimeString(),
        ]))
        ->assertOk()
        ->assertJsonPath('sessions.0.id', $session->id)
        ->assertJsonPath('sessions.0.for.id', $therapy->id)
        ->assertJsonPath('sessions.0.forType', 'individual');
});

test('the therapy page opens with ?session= for its counsellor', function () {
    $counsellor = csl521Counsellor();
    $therapy = csl521Therapy($counsellor, User::factory()->adult()->create());
    $session = csl521Session($therapy, $counsellor);

    $this->actingAs($counsellor->user)
        ->get(route('therapies.get', ['therapyId' => $therapy->id, 'session' => $session->id]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Therapy/Index')->where('therapy.id', $therapy->id));
});

test('the linked session is fetched with the therapy it belongs to, for its counsellor', function () {
    $counsellor = csl521Counsellor();
    $therapy = csl521Therapy($counsellor, User::factory()->adult()->create());
    $session = csl521Session($therapy, $counsellor);

    $json = $this->actingAs($counsellor->user)
        ->getJson(route('api.sessions.show', ['sessionId' => $session->id]))
        ->assertOk()
        ->json();
    $data = $json['data'] ?? $json;

    expect($data['id'])->toBe($session->id)
        ->and($data['for']['id'])->toBe($therapy->id)
        ->and($data['forType'])->toBe('individual');
});

test('a group session linked from the calendar says it is a group session', function () {
    $counsellor = csl521Counsellor();
    $group = GroupTherapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => User::factory()->adult()->create()->id]);
    $group->counsellors()->attach($counsellor->id, ['state' => CounsellorGroupTherapyStateEnum::active->value, 'role' => 'NORMAL']);
    $session = csl521Session($group, $counsellor);

    $json = $this->actingAs($counsellor->user)
        ->getJson(route('api.sessions.show', ['sessionId' => $session->id]))
        ->assertOk()
        ->json();
    $data = $json['data'] ?? $json;

    expect($data['for']['id'])->toBe($group->id)
        ->and($data['forType'])->toBe('group');
});

test('a counsellor cannot open another counsellor\'s session by editing the link', function () {
    $counsellor = csl521Counsellor();
    $other = csl521Counsellor();
    $otherTherapy = csl521Therapy($other, User::factory()->adult()->create());
    // A private therapy of someone else's: the link's session id is all the outsider controls.
    $otherTherapy->update(['public' => false]);
    $session = csl521Session($otherTherapy, $other);

    $this->actingAs($counsellor->user)
        ->getJson(route('api.sessions.show', ['sessionId' => $session->id]))
        ->assertNotFound();
});

test('a guest cannot fetch a linked session', function () {
    $counsellor = csl521Counsellor();
    $therapy = csl521Therapy($counsellor, User::factory()->adult()->create());
    $session = csl521Session($therapy, $counsellor);

    $this->getJson(route('api.sessions.show', ['sessionId' => $session->id]))->assertUnauthorized();
});

test('the calendar demo seeder gives its counsellor sessions across the week, and running it again adds none', function () {
    $this->seed(CalendarDemoSeeder::class);
    $this->seed(CalendarDemoSeeder::class);

    $counsellor = User::query()->where('username', CalendarDemoSeeder::COUNSELLOR)->sole();
    $therapy = Therapy::query()->where('name', CalendarDemoSeeder::THERAPY)->sole();
    $group = GroupTherapy::query()->where('name', CalendarDemoSeeder::GROUP)->sole();

    expect(Session::query()->whereMorphedTo('for', $therapy)->count() + Session::query()->whereMorphedTo('for', $group)->count())
        ->toBe(count(CalendarDemoSeeder::SESSIONS));

    $tomorrow = Session::query()->whereIn('name', array_keys(CalendarDemoSeeder::SESSIONS))
        ->whereBetween('start_time', [now()->addDay()->startOfDay(), now()->addDay()->endOfDay()])->get();
    expect($tomorrow)->toHaveCount(3)
        ->and($tomorrow->pluck('status')->unique()->all())->toBe([SessionStatusEnum::pending->value]);

    $this->actingAs($counsellor)
        ->getJson(route('api.sessions.calendar', [
            'startDate' => now()->subDays(4)->toDateTimeString(),
            'endDate' => now()->addDays(3)->toDateTimeString(),
        ]))
        ->assertOk()
        ->assertJsonCount(6, 'sessions');
});
