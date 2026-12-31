<?php

use App\Actions\GroupTherapy\EnsureCanSetGroupTherapyPaymentGateAction;
use App\Actions\Therapy\EnsureCanEndTherapyAction;
use App\Actions\Therapy\EnsureCanSetStrictPaymentGateAction;
use App\Actions\Therapy\EnsureCanUpdateTherapyAction;
use App\Actions\Therapy\EnsureNoSessionAwaitsItsEndAction;
use App\Actions\User\EnsureUserMeetsTherapyRequirementsAction;
use App\DTOs\CreateTherapyDTO;
use App\Enums\CounsellorGroupTherapyStateEnum;
use App\Enums\SessionStatusEnum;
use App\Exceptions\SessionException;
use App\Exceptions\TherapyException;
use App\Exceptions\UserException;
use App\Models\Administrator;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\Guardianship;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\User;
use Illuminate\Support\Facades\Notification;

// SCRUM-587 (M2): ending, deleting and updating a therapy, and its payment gates -- an administrator who is its client,
// a group's member, or a guardian of either, gets what a client gets; one the therapy doesn't involve keeps the
// administrator's path. And an administrator asking for therapy for themselves gives a date of birth and verifies their
// email like anyone else.

beforeEach(fn () => Notification::fake());

function aatgAdmin(array $attributes = []): User
{
    return User::factory()->adult()->has(Administrator::factory())->create($attributes);
}

function aatgCounsellor(): Counsellor
{
    return Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
}

// [the administrator, the therapy, its counsellor] -- $as: 'client', 'guardian' (of the client) or 'uninvolved'.
function aatgTherapy(string $as, array $attributes = []): array
{
    $admin = aatgAdmin();
    $client = $as === 'client' ? $admin : User::factory()->adult()->create();
    if ($as === 'guardian') {
        Guardianship::query()->create(['guardian_id' => $admin->id, 'ward_id' => $client->id, 'ward_was_minor_at_creation' => false]);
    }
    $counsellor = aatgCounsellor();
    $therapy = Therapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $client->id, 'counsellor_id' => $counsellor->id, 'payment_type' => 'FREE', 'public' => false, ...$attributes]);

    return [$admin, $therapy, $counsellor];
}

// [the administrator, the group] -- $as: 'member', 'guardian' (of a member) or 'uninvolved'.
function aatgGroup(string $as): array
{
    $admin = aatgAdmin();
    $counsellor = aatgCounsellor();
    $group = GroupTherapy::factory()->create(['addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id, 'public' => false]);
    $group->counsellors()->attach($counsellor->id, ['state' => CounsellorGroupTherapyStateEnum::active->value, 'role' => 'NORMAL']);
    $member = match ($as) {
        'member' => $admin,
        'guardian' => tap(User::factory()->adult()->create(), fn (User $ward) => Guardianship::query()->create(['guardian_id' => $admin->id, 'ward_id' => $ward->id, 'ward_was_minor_at_creation' => false])),
        default => User::factory()->adult()->create(),
    };
    $group->users()->attach($member->id, ['anonymous' => false, 'background_story' => 'x']);

    return [$admin, $group];
}

function aatgWaitingSession(Therapy|GroupTherapy $for, Counsellor $counsellor): Session
{
    return Session::factory()->create([
        'for_type' => $for::class, 'for_id' => $for->id, 'addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id,
        'updatedby_type' => Counsellor::class, 'updatedby_id' => $counsellor->id,
        'status' => SessionStatusEnum::held_confirmation->value, 'payment_type' => 'FREE', 'type' => 'ONLINE',
        'start_time' => now()->subHours(2), 'end_time' => now()->subHour(),
    ]);
}

test('an administrator who is the client can\'t end or delete their therapy while a session waits for its end; one it doesn\'t involve can', function (string $route) {
    $method = $route === 'api.therapies.delete' ? 'deleteJson' : 'postJson';

    // Periodic, with a held session: its client may end it, but for the session waiting for its end.
    [$admin, $therapy, $counsellor] = aatgTherapy('client', ['session_type' => 'PERIODIC']);
    aatgWaitingSession($therapy, $counsellor)->update(['status' => SessionStatusEnum::held->value, 'start_time' => now()->subDays(8), 'end_time' => now()->subDays(8)->addHour()]);
    $therapy = $therapy->fresh();
    $session = aatgWaitingSession($therapy, $counsellor);

    $this->actingAs($admin)->{$method}(route($route, ['therapyId' => $therapy->id]))
        ->assertStatus(422)->assertJsonPath('message', __('sessions.errors.therapy_has_session_to_end'));
    expect($session->fresh()->status)->toBe(SessionStatusEnum::held_confirmation->value);

    [$outsider, $other, $otherCounsellor] = aatgTherapy('uninvolved');
    $otherSession = aatgWaitingSession($other, $otherCounsellor);

    $this->actingAs($outsider)->{$method}(route($route, ['therapyId' => $other->id]))->assertSuccessful();
    expect(Session::withTrashed()->find($otherSession->id)->status)->toBe(SessionStatusEnum::abandoned->value);
})->with(['api.therapies.end', 'api.therapies.delete']);

test('the session-awaiting-its-end check refuses a guardian-administrator of the client and of a group member', function () {
    [$guardian, $therapy, $counsellor] = aatgTherapy('guardian');
    aatgWaitingSession($therapy, $counsellor);
    [$memberGuardian, $group] = aatgGroup('guardian');
    aatgWaitingSession($group, Counsellor::query()->findOrFail($group->addedby_id));

    expect(fn () => EnsureNoSessionAwaitsItsEndAction::new()->execute($guardian, $therapy))->toThrow(SessionException::class)
        ->and(fn () => EnsureNoSessionAwaitsItsEndAction::new()->execute($memberGuardian, $group))->toThrow(SessionException::class);

    EnsureNoSessionAwaitsItsEndAction::new()->execute(aatgAdmin(), $therapy);
    EnsureNoSessionAwaitsItsEndAction::new()->execute(aatgAdmin(), $group);
});

test('ending a therapy before its sessions allow it: refused for an involved administrator, allowed for an uninvolved one', function (string $as, bool $allowed) {
    [$admin, $therapy] = aatgTherapy($as);
    $end = fn () => EnsureCanEndTherapyAction::new()->execute(CreateTherapyDTO::new()->fromArray(['user' => $admin, 'therapy' => $therapy]));

    $allowed ? $end() : expect($end)->toThrow(TherapyException::class);
    expect(true)->toBeTrue();
})->with([
    'the client' => ['client', false],
    'a guardian of the client' => ['guardian', false],
    'uninvolved' => ['uninvolved', true],
]);

test('updating a therapy: the client-admin as its client, a guardian-admin refused, an uninvolved admin allowed', function (string $as, bool $allowed) {
    [$admin, $therapy] = aatgTherapy($as);
    $update = fn () => EnsureCanUpdateTherapyAction::new()->execute(CreateTherapyDTO::new()->fromArray(['user' => $admin, 'therapy' => $therapy]));

    $allowed ? $update() : expect($update)->toThrow(TherapyException::class);
    expect(true)->toBeTrue();
})->with([
    'the client' => ['client', true],
    'a guardian of the client' => ['guardian', false],
    'uninvolved' => ['uninvolved', true],
]);

test('only the counsellor or an uninvolved administrator sets a therapy\'s strict payment gate -- never its client-admin', function (string $as, bool $allowed) {
    [$admin, $therapy] = aatgTherapy($as);
    $set = fn () => EnsureCanSetStrictPaymentGateAction::new()->execute(CreateTherapyDTO::new()->fromArray(['user' => $admin, 'therapy' => $therapy, 'strictPaymentGate' => false]));

    $allowed ? $set() : expect($set)->toThrow(TherapyException::class, 'Only the assigned counsellor can change the strict payment gate setting.');
    expect(true)->toBeTrue();
})->with([
    'the client' => ['client', false],
    'a guardian of the client' => ['guardian', false],
    'uninvolved' => ['uninvolved', true],
]);

test('only an active counsellor or an uninvolved administrator sets a group\'s payment gate -- never a member-admin', function (string $as, bool $allowed) {
    [$admin, $group] = aatgGroup($as);
    $set = fn () => EnsureCanSetGroupTherapyPaymentGateAction::new()->execute($group, $admin);

    $allowed ? $set() : expect($set)->toThrow(TherapyException::class, 'Only an active counsellor on this group can change the payment gate settings.');
    expect(true)->toBeTrue();
})->with([
    'a member' => ['member', false],
    'a guardian of a member' => ['guardian', false],
    'uninvolved' => ['uninvolved', true],
]);

test('an administrator asking for therapy for themselves needs a date of birth and a verified email', function () {
    $noDob = aatgAdmin(['dob' => null]);
    $unverified = aatgAdmin(['email_verified_at' => null]);

    expect(fn () => EnsureUserMeetsTherapyRequirementsAction::new()->execute($noDob))->toThrow(UserException::class)
        ->and(fn () => EnsureUserMeetsTherapyRequirementsAction::new()->execute($unverified))->toThrow(UserException::class)
        ->and(EnsureUserMeetsTherapyRequirementsAction::new()->execute(aatgAdmin()))->toBeTrue()
        // Starting a group as its counsellor keeps the old exemption.
        ->and(EnsureUserMeetsTherapyRequirementsAction::new()->execute($noDob, asCounsellor: true))->toBeTrue()
        ->and(EnsureUserMeetsTherapyRequirementsAction::new()->execute(User::factory()->create(['dob' => null]), false, asCounsellor: true))->toBeFalse();
});

test('creating a therapy over HTTP refuses an administrator with no date of birth, like any client', function () {
    $admin = aatgAdmin(['dob' => null]);

    $this->actingAs($admin)->postJson(route('api.therapies.create'), [
        'name' => 'aatg therapy', 'backgroundStory' => 'aatg story', 'anonymous' => false, 'allowInPerson' => false, 'public' => false,
        'sessionType' => 'ONCE', 'paymentType' => 'FREE',
    ])
        ->assertStatus(422)->assertJsonPath('message', fn (string $message) => str_contains($message, 'date of birth'));

    expect(Therapy::query()->where('name', 'aatg therapy')->exists())->toBeFalse();
});
