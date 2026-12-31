<?php

use App\Actions\GroupTherapy\AddGroupTherapyMemberAction;
use App\Enums\CounsellorGroupTherapyStateEnum;
use App\Enums\SessionStatusEnum;
use App\Enums\TherapyStatusEnum;
use App\Models\Administrator;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\Guardianship;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\User;
use App\Notifications\GroupTherapyMemberJoinedGuardianNotification;
use App\Support\AdminAuthority;
use App\Support\AdminInvolvement;
use Illuminate\Support\Facades\DB;

// SCRUM-587 (M1): AdminAuthority -- when an administrator acts as one. over(): not involved in a therapy, group or
// session's oversight. overCounsellor(): not their (or a ward's) own counsellor profile, nor one caring for them or a
// ward right now.

function aautAdmin(): User
{
    return User::factory()->adult()->has(Administrator::factory())->create();
}

function aautCounsellor(): Counsellor
{
    return Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
}

function aautTherapy(User $client, ?Counsellor $counsellor = null, array $attributes = []): Therapy
{
    return Therapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $client->id, 'counsellor_id' => ($counsellor ?? aautCounsellor())->id, 'public' => false, ...$attributes]);
}

function aautGroup(?Counsellor $counsellor = null, array $attributes = []): GroupTherapy
{
    $counsellor ??= aautCounsellor();
    $group = GroupTherapy::factory()->create(['addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id, 'public' => false, ...$attributes]);
    $group->counsellors()->attach($counsellor->id, ['state' => CounsellorGroupTherapyStateEnum::active->value, 'role' => 'NORMAL']);

    return $group;
}

function aautSession(Therapy|GroupTherapy $for): Session
{
    return Session::factory()->create([
        'for_type' => $for::class, 'for_id' => $for->id, 'addedby_type' => Counsellor::class, 'addedby_id' => aautCounsellor()->id,
        'status' => SessionStatusEnum::pending->value, 'payment_type' => 'FREE', 'type' => 'ONLINE',
        'start_time' => now()->addHour(), 'end_time' => now()->addHours(2),
    ]);
}

function aautWardOf(User $guardian): User
{
    $ward = User::factory()->adult()->create();
    Guardianship::query()->create(['guardian_id' => $guardian->id, 'ward_id' => $ward->id, 'ward_was_minor_at_creation' => false]);

    return $ward;
}

it('is never true for someone who is not an administrator, involved or not', function () {
    $user = User::factory()->adult()->create();
    $therapy = aautTherapy(User::factory()->adult()->create());

    expect(AdminAuthority::over($user, $therapy))->toBeFalse()
        ->and(AdminAuthority::over($user, aautSession($therapy)))->toBeFalse()
        ->and(AdminAuthority::overCounsellor($user, aautCounsellor()))->toBeFalse();
});

it('is true for an administrator the therapy, group or session does not involve', function () {
    $admin = aautAdmin();
    $therapy = aautTherapy(User::factory()->adult()->create());
    $group = aautGroup();

    expect(AdminAuthority::over($admin, $therapy))->toBeTrue()
        ->and(AdminAuthority::over($admin, $group))->toBeTrue()
        ->and(AdminAuthority::over($admin, aautSession($therapy)))->toBeTrue()
        ->and(AdminAuthority::over($admin, aautSession($group)))->toBeTrue();
});

it('is false for an administrator who takes part, took part, or is a guardian of who does', function (Closure $involve) {
    $admin = aautAdmin();
    $subject = $involve($admin);

    expect(AdminAuthority::over($admin, $subject))->toBeFalse()
        ->and(AdminAuthority::over($admin, aautSession($subject)))->toBeFalse();
})->with([
    'the client' => [fn (User $admin) => aautTherapy($admin)],
    'the therapy\'s counsellor' => [fn (User $admin) => aautTherapy(User::factory()->adult()->create(), Counsellor::factory()->create(['user_id' => $admin->id]))],
    'a guardian of the client' => [fn (User $admin) => aautTherapy(aautWardOf($admin))],
    'a group member' => [fn (User $admin) => tap(aautGroup(), fn (GroupTherapy $group) => $group->users()->attach($admin->id, ['anonymous' => false, 'background_story' => 'x']))],
    'a former group member' => [fn (User $admin) => tap(aautGroup(), fn (GroupTherapy $group) => $group->users()->attach($admin->id, ['anonymous' => false, 'background_story' => 'x', 'left_at' => now()->subDay()]))],
    'a guardian of a group member' => [fn (User $admin) => tap(aautGroup(), fn (GroupTherapy $group) => $group->users()->attach(aautWardOf($admin)->id, ['anonymous' => false, 'background_story' => 'x']))],
    'a group\'s creator, as a client' => [fn (User $admin) => GroupTherapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $admin->id])],
    'a group\'s other counsellor, active' => [fn (User $admin) => tap(aautGroup(), fn (GroupTherapy $group) => $group->counsellors()->attach(Counsellor::factory()->create(['user_id' => $admin->id])->id, ['state' => CounsellorGroupTherapyStateEnum::active->value, 'role' => 'NORMAL']))],
    'a group\'s other counsellor, former' => [fn (User $admin) => tap(aautGroup(), fn (GroupTherapy $group) => $group->counsellors()->attach(Counsellor::factory()->create(['user_id' => $admin->id])->id, ['state' => CounsellorGroupTherapyStateEnum::inactive->value, 'role' => 'NORMAL']))],
    'a group created by their counsellor profile' => [fn (User $admin) => aautGroup(Counsellor::factory()->create(['user_id' => $admin->id]))],
]);

// The same cases through over()'s quick path (AdminInvolvement::careSubjectIds, nothing loaded) and its full rule: the
// superset must hold whatever is involved.
it('keeps the quick path a superset of the full rule', function (Closure $involve) {
    $admin = aautAdmin();
    $subject = $involve($admin);
    AdminAuthority::forgetAll();

    expect(AdminInvolvement::careSubjectIds($admin, $subject::class))->toContain($subject->id)
        ->and(AdminAuthority::over($admin, $subject::query()->find($subject->id)))->toBeFalse();
})->with([
    'the client' => [fn (User $admin) => aautTherapy($admin)],
    'the therapy\'s counsellor' => [fn (User $admin) => aautTherapy(User::factory()->adult()->create(), Counsellor::factory()->create(['user_id' => $admin->id]))],
    'a guardian of the client' => [fn (User $admin) => aautTherapy(aautWardOf($admin))],
    'a former group member' => [fn (User $admin) => tap(aautGroup(), fn (GroupTherapy $group) => $group->users()->attach($admin->id, ['anonymous' => false, 'background_story' => 'x', 'left_at' => now()->subDay()]))],
    'a guardian of a group member' => [fn (User $admin) => tap(aautGroup(), fn (GroupTherapy $group) => $group->users()->attach(aautWardOf($admin)->id, ['anonymous' => false, 'background_story' => 'x']))],
    'a group\'s other counsellor, former' => [fn (User $admin) => tap(aautGroup(), fn (GroupTherapy $group) => $group->counsellors()->attach(Counsellor::factory()->create(['user_id' => $admin->id])->id, ['state' => CounsellorGroupTherapyStateEnum::inactive->value, 'role' => 'NORMAL']))],
    'a group created by their counsellor profile' => [fn (User $admin) => aautGroup(Counsellor::factory()->create(['user_id' => $admin->id]))],
]);

it('answers for a ward\'s therapy through a session whose therapy is loaded', function () {
    $admin = aautAdmin();
    $therapy = aautTherapy(aautWardOf($admin));
    $session = aautSession($therapy)->setRelation('for', $therapy);

    expect(AdminAuthority::over($admin, $session))->toBeFalse();
});

it('sees care that starts later in the same request, with nothing forgotten by hand', function () {
    $admin = aautAdmin();
    $group = aautGroup();
    $counsellor = Counsellor::query()->findOrFail($group->addedby_id);
    expect(AdminAuthority::over($admin, $group))->toBeTrue()
        ->and(AdminAuthority::overCounsellor($admin, $counsellor))->toBeTrue();

    AddGroupTherapyMemberAction::new()->execute($group->fresh(), $admin, false, GroupTherapyMemberJoinedGuardianNotification::VIA_BUTTON);
    expect(AdminAuthority::over($admin, $group))->toBeFalse()
        ->and(AdminAuthority::overCounsellor($admin, $counsellor))->toBeFalse();

    $therapy = aautTherapy($admin);
    expect(AdminAuthority::over($admin, $therapy))->toBeFalse();
});

it('answers for a session by its therapy even once that therapy is deleted, and fails closed when it is gone', function () {
    $admin = aautAdmin();
    $own = aautTherapy($admin);
    $other = aautTherapy(User::factory()->adult()->create());
    [$ownSession, $otherSession] = [aautSession($own), aautSession($other)];
    $own->delete();
    $other->delete();

    expect(AdminAuthority::over($admin, $ownSession->fresh()))->toBeFalse()
        ->and(AdminAuthority::over($admin, $otherSession->fresh()))->toBeTrue();

    $orphan = aautSession(aautTherapy(User::factory()->adult()->create()));
    DB::table('therapies')->where('id', $orphan->for_id)->delete();

    expect(AdminAuthority::over($admin, $orphan->fresh()))->toBeFalse()
        ->and(AdminAuthority::over($admin, null))->toBeFalse();
});

it('keeps an administrator off their own or a ward\'s counsellor profile', function () {
    $admin = aautAdmin();
    $own = Counsellor::factory()->create(['user_id' => $admin->id]);
    $wards = Counsellor::factory()->create(['user_id' => aautWardOf($admin)->id]);

    expect(AdminAuthority::overCounsellor($admin, $own))->toBeFalse()
        ->and(AdminAuthority::overCounsellor($admin, $wards->id))->toBeFalse()
        ->and(AdminAuthority::overCounsellor($admin, aautCounsellor()))->toBeTrue();
});

it('keeps an administrator off a counsellor caring for them or a ward, only while that care is active', function (Closure $care, Closure $end) {
    $admin = aautAdmin();
    $counsellor = aautCounsellor();
    $subject = $care($admin, $counsellor);

    expect(AdminAuthority::overCounsellor($admin, $counsellor))->toBeFalse()
        ->and(AdminAuthority::overCounsellor($admin, $counsellor->id))->toBeFalse()
        ->and(AdminAuthority::overCounsellor($admin, aautCounsellor()))->toBeTrue();

    $end($subject, $admin, $counsellor);
    AdminAuthority::forgetAll();

    expect(AdminAuthority::overCounsellor($admin, $counsellor))->toBeTrue();
})->with([
    'their therapy, ended' => [fn (User $admin, Counsellor $c) => aautTherapy($admin, $c), fn (Therapy $t) => $t->update(['status' => TherapyStatusEnum::ended->value])],
    'their therapy, deleted' => [fn (User $admin, Counsellor $c) => aautTherapy($admin, $c), fn (Therapy $t) => $t->delete()],
    'a ward\'s therapy, ended' => [fn (User $admin, Counsellor $c) => aautTherapy(aautWardOf($admin), $c), fn (Therapy $t) => $t->update(['status' => TherapyStatusEnum::ended->value])],
    'their group (creator counsellor), they leave' => [
        fn (User $admin, Counsellor $c) => tap(aautGroup($c), fn (GroupTherapy $g) => $g->users()->attach($admin->id, ['anonymous' => false, 'background_story' => 'x'])),
        fn (GroupTherapy $g, User $admin) => DB::table('group_therapy_user')->where('group_therapy_id', $g->id)->where('user_id', $admin->id)->update(['left_at' => now()]),
    ],
    'their group (another active counsellor), the counsellor steps down' => [
        function (User $admin, Counsellor $c) {
            $group = aautGroup();
            $group->counsellors()->attach($c->id, ['state' => CounsellorGroupTherapyStateEnum::active->value, 'role' => 'NORMAL']);
            $group->users()->attach($admin->id, ['anonymous' => true, 'background_story' => 'x']);

            return $group;
        },
        fn (GroupTherapy $g, User $admin, Counsellor $c) => DB::table('counsellor_group_therapy')->where('group_therapy_id', $g->id)->where('counsellor_id', $c->id)->update(['state' => CounsellorGroupTherapyStateEnum::inactive->value]),
    ],
    'a group they created as a client, ended' => [
        fn (User $admin, Counsellor $c) => tap(GroupTherapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $admin->id]), fn (GroupTherapy $g) => $g->counsellors()->attach($c->id, ['state' => CounsellorGroupTherapyStateEnum::active->value, 'role' => 'NORMAL'])),
        fn (GroupTherapy $g) => $g->update(['status' => TherapyStatusEnum::ended->value]),
    ],
    'a ward\'s group, deleted' => [
        fn (User $admin, Counsellor $c) => tap(aautGroup($c), fn (GroupTherapy $g) => $g->users()->attach(aautWardOf($admin)->id, ['anonymous' => false, 'background_story' => 'x'])),
        fn (GroupTherapy $g) => $g->delete(),
    ],
]);

it('works the answers out once a request, with no query per therapy or counsellor', function () {
    $admin = aautAdmin();
    $admin->isAdmin();
    $therapies = collect(range(1, 3))->map(fn () => aautTherapy(User::factory()->adult()->create()));
    $sessions = $therapies->flatMap(fn (Therapy $therapy) => [aautSession($therapy), aautSession($therapy)]);
    $counsellors = $therapies->map->counsellor;
    AdminAuthority::forgetAll();

    foreach ($sessions as $session) {
        AdminAuthority::over($admin, $session);
        $session->setRelation('for', $therapies->firstWhere('id', $session->for_id));
        AdminAuthority::over($admin, $session);
    }
    AdminAuthority::overCounsellor($admin, $counsellors->first());

    DB::enableQueryLog();
    foreach ($sessions as $session) {
        $session->setRelation('for', $therapies->firstWhere('id', $session->for_id));
        expect(AdminAuthority::over($admin, $session))->toBeTrue();
    }
    foreach ($counsellors as $counsellor) {
        expect(AdminAuthority::overCounsellor($admin, $counsellor))->toBeTrue();
    }

    expect(DB::getQueryLog())->toBe([]);
});

it('says the care counsellors are the opposite of the admin\'s own counsellor profiles', function () {
    $admin = aautAdmin();
    $own = Counsellor::factory()->create(['user_id' => $admin->id]);
    $carer = aautCounsellor();
    aautTherapy($admin, $carer);

    expect(AdminInvolvement::counsellorIds($admin))->toBe([$own->id])
        ->and(AdminInvolvement::careCounsellorIds($admin))->toBe([$carer->id]);
});
