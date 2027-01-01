<?php

use App\Actions\Therapy\EnsureUserHasAccessToTherapyAction;
use App\Actions\User\AlertGuardianAction;
use App\DTOs\GetTherapyDTO;
use App\DTOs\GuardianAlertDTO;
use App\Exceptions\TherapyAccessDeniedException;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\Guardianship;
use App\Models\Report;
use App\Models\Session;
use App\Models\Suspension;
use App\Models\Therapy;
use App\Models\User;
use App\Notifications\GroupTherapyMemberLeftGuardianNotification;
use Illuminate\Support\Facades\Notification;

// SCRUM-609: a guardian sees a ward's private therapies and groups -- and hears about them -- only through a
// guardianship that counts (Guardianship::active: an adult, unsuspended guardian) of a ward who is still a minor. A
// guardianship row stays after the ward turns 18.

/** @return array{0: User, 1: User} [guardian, ward] */
function gamGuardianAndWard(): array
{
    $guardian = User::factory()->adult()->create();
    $ward = User::factory()->create(['dob' => now()->subYears(15)->toDateString()]);
    Guardianship::query()->create(['guardian_id' => $guardian->id, 'ward_id' => $ward->id]);

    return [$guardian, $ward];
}

function gamPrivateTherapy(User $client): Therapy
{
    return Therapy::factory()->create([
        'addedby_type' => User::class,
        'addedby_id' => $client->id,
        'counsellor_id' => Counsellor::factory()->create(['user_id' => User::factory()->adult()])->id,
        'public' => false,
        'client_was_minor_at_creation' => true,
    ]);
}

function gamPrivateGroup(User $creator): GroupTherapy
{
    return GroupTherapy::factory()->create([
        'addedby_type' => User::class,
        'addedby_id' => $creator->id,
        'public' => false,
        'client_was_minor_at_creation' => true,
    ]);
}

function gamAccess(User $user, Therapy|GroupTherapy $for): ?string
{
    $type = $for instanceof GroupTherapy ? 'groupTherapy' : 'therapy';

    return EnsureUserHasAccessToTherapyAction::new()->execute(GetTherapyDTO::new()->fromArray(['user' => $user, $type => $for->fresh()]), $type);
}

function gamSuspend(User $user): void
{
    $report = new Report(['description' => 'x', 'data' => []]);
    $report->addedby()->associate(User::factory()->adult()->create());
    $report->save();
    Suspension::query()->create(['user_id' => $user->id, 'report_id' => $report->id, 'scope' => 'account', 'starts_at' => now()->subMinute(), 'public_reason' => 'For the test.']);
}

// What takes the guardian's access away.
dataset('gam_lost_guardian_access', [
    'the ward turned 18' => [fn (User $guardian, User $ward) => $ward->update(['dob' => now()->subYears(18)->subDay()->toDateString()])],
    'the guardian\'s account is suspended' => [fn (User $guardian) => gamSuspend($guardian)],
    'the guardianship was removed' => [fn (User $guardian, User $ward) => Guardianship::query()->where('guardian_id', $guardian->id)->where('ward_id', $ward->id)->delete()],
]);

test('an active guardian of a minor sees their ward\'s private therapy and group', function () {
    [$guardian, $ward] = gamGuardianAndWard();

    expect(gamAccess($guardian, gamPrivateTherapy($ward)))->toBeNull()
        ->and(gamAccess($guardian, gamPrivateGroup($ward)))->toBeNull();
});

test('a guardian without an active guardianship of a minor is refused the private therapy', function (Closure $lose) {
    [$guardian, $ward] = gamGuardianAndWard();
    $therapy = gamPrivateTherapy($ward);
    $lose($guardian, $ward);

    expect(fn () => gamAccess($guardian->fresh(), $therapy))->toThrow(TherapyAccessDeniedException::class, EnsureUserHasAccessToTherapyAction::DENIED);
})->with('gam_lost_guardian_access');

test('a guardian without an active guardianship of a minor is refused the private group', function (Closure $lose) {
    [$guardian, $ward] = gamGuardianAndWard();
    $group = gamPrivateGroup($ward);
    $lose($guardian, $ward);

    expect(fn () => gamAccess($guardian->fresh(), $group))->toThrow(TherapyAccessDeniedException::class, EnsureUserHasAccessToTherapyAction::GROUP_DENIED);
})->with('gam_lost_guardian_access');

test('the ward lists show a minor ward\'s therapies and groups to an active guardian only', function () {
    [$guardian, $ward] = gamGuardianAndWard();
    $therapy = gamPrivateTherapy($ward);
    $group = gamPrivateGroup($ward);

    $this->actingAs($guardian)->getJson(route('api.therapies.ward'))->assertOk()->assertJsonPath('data.0.id', $therapy->id);
    $this->actingAs($guardian)->getJson(route('api.group.therapies.ward'))->assertOk()->assertJsonPath('data.0.id', $group->id);

    $ward->update(['dob' => now()->subYears(19)->toDateString()]);

    $this->actingAs($guardian->fresh())->getJson(route('api.therapies.ward'))->assertOk()->assertJsonCount(0, 'data');
    $this->actingAs($guardian->fresh())->getJson(route('api.group.therapies.ward'))->assertOk()->assertJsonCount(0, 'data');
});

test('a minor ward\'s therapy tells an active guardian, and not one who lost access', function (Closure $lose) {
    [$guardian, $ward] = gamGuardianAndWard();
    $therapy = gamPrivateTherapy($ward);
    $group = gamPrivateGroup($ward);
    $counsellorUser = $therapy->counsellor->user;

    expect($therapy->getOtherUsers($counsellorUser)->pluck('id'))->toContain($guardian->id)
        ->and($group->getOtherUsers($counsellorUser)->pluck('id'))->toContain($guardian->id);

    $lose($guardian, $ward);
    $therapy = $therapy->fresh();
    $group = $group->fresh();

    expect($therapy->getOtherUsers($counsellorUser)->pluck('id'))->not->toContain($guardian->id)
        ->and($group->getOtherUsers($counsellorUser)->pluck('id'))->not->toContain($guardian->id)
        ->and($therapy->minorClientGuardians())->toBeEmpty();

    $session = Session::factory()->create(['for_type' => GroupTherapy::class, 'for_id' => $group->id]);
    expect($session->otherParticipants($counsellorUser)->pluck('id'))->not->toContain($guardian->id);
})->with('gam_lost_guardian_access');

test('a guardian alert goes to an active guardian of a minor only', function () {
    Notification::fake();
    [$guardian, $ward] = gamGuardianAndWard();
    $group = gamPrivateGroup($ward);
    $alert = fn () => AlertGuardianAction::new()->execute(GuardianAlertDTO::new()->fromArray([
        'user' => $ward->fresh(),
        'for' => $group,
        'notification' => new GroupTherapyMemberLeftGuardianNotification($group),
    ]));

    $alert();
    Notification::assertSentTo($guardian, GroupTherapyMemberLeftGuardianNotification::class);

    Notification::fake();
    $ward->update(['dob' => now()->subYears(19)->toDateString()]);
    $alert();
    Notification::assertNothingSent();
});
