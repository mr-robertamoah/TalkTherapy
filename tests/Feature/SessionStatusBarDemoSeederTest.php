<?php

use App\Enums\ConstantsEnum;
use App\Enums\SessionStatusEnum;
use App\Models\GroupTherapy;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\User;
use Database\Seeders\SessionStatusBarDemoSeeder;
use Illuminate\Support\Facades\Broadcast;
use Inertia\Testing\AssertableInertia;

// SCRUM-514: the session status bar's demo -- a live online session in an anonymous 1:1 and in a group with an
// anonymous member, each the page's activeSession for its people; a re-run tops a finished one up.

function ssbdPresenceName(string $pattern, User $user, int $id): ?string
{
    $channels = (fn () => $this->channels)->call(Broadcast::connection());

    return $channels[$pattern]($user, $id)['name'] ?? null;
}

function ssbdUser(string $username): User
{
    return User::query()->where('username', $username)->sole();
}

test('seeds a live session in the anonymous 1:1 and in the group, shown as each page\'s active session', function () {
    $this->seed(SessionStatusBarDemoSeeder::class);

    $therapy = Therapy::query()->where('name', SessionStatusBarDemoSeeder::THERAPY)->sole();
    $group = GroupTherapy::query()->where('name', SessionStatusBarDemoSeeder::GROUP)->sole();

    foreach ([[$therapy, SessionStatusBarDemoSeeder::SESSION], [$group, SessionStatusBarDemoSeeder::GROUP_SESSION]] as [$for, $name]) {
        $session = Session::query()->whereMorphedTo('for', $for)->where('name', $name)->sole();
        expect($session->status)->toBe(SessionStatusEnum::in_session->value)
            ->and($session->type)->toBe('ONLINE')
            ->and($session->start_time->isPast())->toBeTrue()
            ->and($session->end_time->isFuture())->toBeTrue();
    }

    $this->actingAs(ssbdUser(SessionStatusBarDemoSeeder::COUNSELLOR))
        ->get(route('therapies.get', ['therapyId' => $therapy->id]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('therapy.activeSession.name', SessionStatusBarDemoSeeder::SESSION));

    foreach (array_keys(SessionStatusBarDemoSeeder::MEMBERS) as $username) {
        // A fresh session for each person (AuthenticateSession signs out a session that changes hands).
        $this->flushSession();
        $this->actingAs(ssbdUser($username))
            ->get(route('group.therapies.get', ['groupTherapyId' => $group->id]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('therapy.activeSession.name', SessionStatusBarDemoSeeder::GROUP_SESSION));
    }
});

test('the anonymous client and the anonymous member are never named on the presence channel; the rest are', function () {
    $this->seed(SessionStatusBarDemoSeeder::class);

    $therapy = Therapy::query()->where('name', SessionStatusBarDemoSeeder::THERAPY)->sole();
    $group = GroupTherapy::query()->where('name', SessionStatusBarDemoSeeder::GROUP)->sole();
    $counsellor = ssbdUser(SessionStatusBarDemoSeeder::COUNSELLOR);

    expect(ssbdPresenceName('therapies.{therapyId}', ssbdUser(SessionStatusBarDemoSeeder::CLIENT), $therapy->id))->toBe(ConstantsEnum::anonymousUserLabel->value)
        ->and(ssbdPresenceName('therapies.{therapyId}', $counsellor, $therapy->id))->toBe($counsellor->name)
        ->and(ssbdPresenceName('groupTherapies.{groupTherapyId}', ssbdUser('status_bar_anon'), $group->id))->toBe(ConstantsEnum::anonymousUserLabel->value)
        ->and(ssbdPresenceName('groupTherapies.{groupTherapyId}', ssbdUser('status_bar_ama'), $group->id))->toBe(ssbdUser('status_bar_ama')->name)
        ->and(ssbdPresenceName('groupTherapies.{groupTherapyId}', $counsellor, $group->id))->toBe($counsellor->name);
});

test('running it again changes nothing while the sessions are live, and replaces one that is over', function () {
    $this->seed(SessionStatusBarDemoSeeder::class);
    $this->seed(SessionStatusBarDemoSeeder::class);

    expect(User::query()->whereIn('username', [SessionStatusBarDemoSeeder::COUNSELLOR, SessionStatusBarDemoSeeder::CLIENT, ...array_keys(SessionStatusBarDemoSeeder::MEMBERS)])->count())->toBe(5)
        ->and(Therapy::query()->where('name', SessionStatusBarDemoSeeder::THERAPY)->count())->toBe(1)
        ->and(Session::query()->where('name', SessionStatusBarDemoSeeder::SESSION)->count())->toBe(1)
        ->and(Session::query()->where('name', SessionStatusBarDemoSeeder::GROUP_SESSION)->count())->toBe(1);

    // The 1:1 session was abandoned in QA; an hour later the group's has run past its end.
    Session::query()->where('name', SessionStatusBarDemoSeeder::SESSION)->sole()->forceFill(['status' => SessionStatusEnum::abandoned->value])->save();
    $this->travel(2)->hours();

    $this->seed(SessionStatusBarDemoSeeder::class);

    foreach ([SessionStatusBarDemoSeeder::SESSION, SessionStatusBarDemoSeeder::GROUP_SESSION] as $name) {
        $sessions = Session::query()->where('name', $name)->orderBy('id')->get();
        expect($sessions)->toHaveCount(2)
            ->and($sessions->first()->status)->toBeIn([SessionStatusEnum::abandoned->value, SessionStatusEnum::held->value])
            ->and($sessions->last()->status)->toBe(SessionStatusEnum::in_session->value)
            ->and($sessions->last()->end_time->isFuture())->toBeTrue();
    }
});

// Security INFO-2: accounts are found by username first, so a partly seeded set doesn't fail on a duplicate.
test('a partly existing set of accounts is completed, not duplicated', function () {
    $ama = User::factory()->adult()->create(['username' => 'status_bar_ama']);
    User::factory()->adult()->create(['username' => SessionStatusBarDemoSeeder::COUNSELLOR]);

    $this->seed(SessionStatusBarDemoSeeder::class);

    $group = GroupTherapy::query()->where('name', SessionStatusBarDemoSeeder::GROUP)->sole();
    expect(User::query()->where('username', 'status_bar_ama')->count())->toBe(1)
        ->and($group->users()->whereKey($ama->id)->exists())->toBeTrue()
        ->and(ssbdUser(SessionStatusBarDemoSeeder::COUNSELLOR)->counsellor)->not->toBeNull()
        ->and(Session::query()->where('name', SessionStatusBarDemoSeeder::GROUP_SESSION)->where('status', SessionStatusEnum::in_session->value)->count())->toBe(1);
});

// SCRUM-518: the counsellor's dashboard has something to Join and something to Open today.
test('seeds a later session today for the dashboard\'s Today block, moved forward on a re-run once it has started', function () {
    $this->travelTo(now()->setTime(12, 0));
    $this->seed(SessionStatusBarDemoSeeder::class);

    $later = Session::query()->where('name', SessionStatusBarDemoSeeder::LATER_SESSION)->sole();
    expect($later->status)->toBe(SessionStatusEnum::pending->value)
        ->and($later->start_time->isFuture())->toBeTrue();

    $this->actingAs(ssbdUser(SessionStatusBarDemoSeeder::COUNSELLOR))->get(route('counsellor.dashboard'))->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('dashboard.today.items', fn ($items) => collect($items)->pluck('name')->sort()->values()->all()
            === collect([SessionStatusBarDemoSeeder::SESSION, SessionStatusBarDemoSeeder::GROUP_SESSION, SessionStatusBarDemoSeeder::LATER_SESSION])->sort()->values()->all()));

    $this->travel(3)->hours();
    $this->seed(SessionStatusBarDemoSeeder::class);

    expect(Session::query()->where('name', SessionStatusBarDemoSeeder::LATER_SESSION)->sole()->start_time->isFuture())->toBeTrue();
});
