<?php

use App\Actions\Therapy\EnsureUserHasAccessToTherapyAction;
use App\Actions\User\EnsureDobChangeIsAllowedAction;
use App\DTOs\EnsureDobChangeIsAllowedDTO;
use App\DTOs\GetTherapyDTO;
use App\Enums\RequestStatusEnum;
use App\Enums\RequestTypeEnum;
use App\Exceptions\DobChangeRequiresApprovalException;
use App\Exceptions\TherapyAccessDeniedException;
use App\Http\Resources\DobChangeRequestResource;
use App\Models\Administrator;
use App\Models\GroupTherapy;
use App\Models\Guardianship;
use App\Models\Report;
use App\Models\Request;
use App\Models\Suspension;
use App\Models\User;
use App\Services\RequestService;

// SCRUM-610: what SCRUM-609 left -- a date-of-birth change request is answered only by an active guardian of a ward who is
// a minor (otherwise by an administrator, never stranded), and the guardian's list of their wards' groups shows a group
// the ward only joined by its name, with no way in.

/** @return array{0: User, 1: User} [guardian, ward] */
function glGuardianAndWard(): array
{
    $guardian = User::factory()->adult()->create();
    $ward = User::factory()->create(['dob' => now()->subYears(15)->toDateString()]);
    Guardianship::query()->create(['guardian_id' => $guardian->id, 'ward_id' => $ward->id]);

    return [$guardian, $ward];
}

function glDobChange(User $ward, ?User $to): Request
{
    return Request::factory()->for($ward, 'from')->for($ward, 'for')->create([
        'to_type' => $to ? User::class : null,
        'to_id' => $to?->id,
        'type' => RequestTypeEnum::dobChange->value,
        'status' => RequestStatusEnum::pending->value,
        'data' => ['newDob' => now()->subYears(30)->toDateString(), 'priorDob' => $ward->dob?->toDateString()],
    ]);
}

function glSuspend(User $user): void
{
    $report = new Report(['description' => 'x', 'data' => []]);
    $report->addedby()->associate(User::factory()->adult()->create());
    $report->save();
    Suspension::query()->create(['user_id' => $user->id, 'report_id' => $report->id, 'scope' => 'account', 'starts_at' => now()->subMinute(), 'public_reason' => 'For the test.']);
}

function glListedIds(User $user): array
{
    return RequestService::new()->getRequests(RequestStatusEnum::pending->value, $user->fresh())->collection->pluck('id')->all();
}

function glAdmin(): User
{
    return User::factory()->adult()->has(Administrator::factory())->create();
}

dataset('gl_guardian_stops_counting', [
    'the guardianship was removed' => [fn (User $guardian, User $ward) => Guardianship::query()->where('guardian_id', $guardian->id)->delete()],
    'the guardian\'s account is suspended' => [fn (User $guardian) => glSuspend($guardian)],
    'the ward turned 18' => [fn (User $guardian, User $ward) => $ward->update(['dob' => now()->subYears(18)->subDay()->toDateString()])],
]);

test('an active guardian of a minor lists and answers their ward\'s date-of-birth change', function () {
    [$guardian, $ward] = glGuardianAndWard();
    $request = glDobChange($ward, $guardian);

    expect(glListedIds($guardian))->toContain($request->id)
        ->and(glListedIds(glAdmin()))->not->toContain($request->id);

    $this->actingAs($guardian)->postJson(route('requests.respond', ['requestId' => $request->id]), ['response' => 'accepted'])
        ->assertSuccessful();

    expect($request->fresh()->status)->toBe(RequestStatusEnum::accepted->value);
});

test('a former guardian can neither list nor answer the date-of-birth change, and it waits on an administrator', function (Closure $stop) {
    [$guardian, $ward] = glGuardianAndWard();
    $request = glDobChange($ward, $guardian);
    $stop($guardian, $ward);
    $admin = glAdmin();

    expect(glListedIds($guardian))->not->toContain($request->id);

    $this->actingAs($guardian->fresh())->postJson(route('requests.respond', ['requestId' => $request->id]), ['response' => 'accepted'])
        ->assertClientError();
    expect($request->fresh()->status)->toBe(RequestStatusEnum::pending->value);

    // Not stranded: the admin queue has it (and its count), and an administrator may answer it.
    expect(glListedIds($admin))->toContain($request->id)
        ->and(Request::query()->whereKey($request->id)->ofAdminQueueTypes([RequestTypeEnum::dobChange->value])->exists())->toBeTrue();
    $this->actingAs($admin)->getJson(route('administrator.requests', ['type' => RequestTypeEnum::dobChange->value]))->assertOk();

    $this->actingAs($admin)->postJson(route('requests.respond', ['requestId' => $request->id]), ['response' => 'rejected', 'reason' => 'Checked.'])
        ->assertSuccessful();
    expect($request->fresh()->status)->toBe(RequestStatusEnum::rejected->value);
})->with('gl_guardian_stops_counting');

test('once it waits on an administrator, the former guardian it named is not shown to them', function () {
    [$guardian, $ward] = glGuardianAndWard();
    $request = glDobChange($ward, $guardian);
    Guardianship::query()->where('guardian_id', $guardian->id)->delete();

    $row = collect(RequestService::new()->getRequests(RequestStatusEnum::pending->value, glAdmin())->resolve())
        ->firstWhere('id', $request->id);

    expect($row['to'])->toBeNull();
});

test('a `to` who no longer counts as a guardian is never shown, pending or answered; the ward keeps their own answered request\'s display', function () {
    [$guardian, $ward] = glGuardianAndWard();
    $ward->forceFill(['gender' => 'FEMALE'])->save();
    $request = glDobChange($ward, $guardian);
    $resolve = fn (User $viewer, Request $request) => collect($this->actingAs($viewer->fresh())->getJson(route('requests.get'))->assertOk()->json('data'))->firstWhere('id', $request->id);

    expect($resolve($ward, $request)['to']['id'])->toBe($guardian->id)
        ->and((new DobChangeRequestResource($request->fresh()))->resolve()['to']['id'])->toBe($guardian->id);

    $request->update(['status' => RequestStatusEnum::rejected->value]);
    Guardianship::query()->where('guardian_id', $guardian->id)->delete();

    $own = $resolve($ward, $request->fresh());
    expect($own['to'])->toBeNull()
        ->and($own['for'])->toHaveKey('gender')
        ->and((new DobChangeRequestResource($request->fresh()))->resolve()['to'])->toBeNull();

    // An administrator, who lists it through the queue (no guardian counts now), sees it narrowed.
    $asAdmin = $resolve(glAdmin(), $request->fresh());
    expect($asAdmin['to'])->toBeNull()
        ->and($asAdmin['for'])->not->toHaveKey('gender');
});

test('a request made with no guardian goes to the guardian who counts once there is one, not also to administrators', function () {
    $ward = User::factory()->create(['dob' => now()->subYears(15)->toDateString()]);
    $request = glDobChange($ward, null);
    $admin = glAdmin();

    expect(glListedIds($admin))->toContain($request->id);

    $guardian = User::factory()->adult()->create();
    Guardianship::query()->create(['guardian_id' => $guardian->id, 'ward_id' => $ward->id]);

    expect(glListedIds($guardian))->toContain($request->id)
        ->and(glListedIds($admin))->not->toContain($request->id);
    $this->actingAs($admin)->postJson(route('requests.respond', ['requestId' => $request->id]), ['response' => 'accepted'])
        ->assertClientError();
    expect($request->fresh()->status)->toBe(RequestStatusEnum::pending->value);
});

test('an adult asking to become a minor again goes to an administrator, not a guardian from their childhood', function () {
    $guardian = User::factory()->adult()->create();
    $adult = User::factory()->create(['dob' => now()->subYears(19)->toDateString()]);
    Guardianship::query()->create(['guardian_id' => $guardian->id, 'ward_id' => $adult->id]);

    expect(fn () => EnsureDobChangeIsAllowedAction::new()->execute(EnsureDobChangeIsAllowedDTO::new()->fromArray([
        'user' => $adult, 'actor' => $adult, 'newDob' => now()->subYears(16)->toDateString(),
    ])))->toThrow(DobChangeRequiresApprovalException::class);

    $request = Request::query()->where('type', RequestTypeEnum::dobChange->value)->sole();

    expect($request->to_id)->toBeNull()
        ->and(glListedIds($guardian))->not->toContain($request->id)
        ->and(glListedIds(glAdmin()))->toContain($request->id);
});

test('a minor\'s date-of-birth change is addressed to a guardian who counts', function () {
    [$guardian, $ward] = glGuardianAndWard();

    expect(fn () => EnsureDobChangeIsAllowedAction::new()->execute(EnsureDobChangeIsAllowedDTO::new()->fromArray([
        'user' => $ward, 'actor' => $ward, 'newDob' => now()->subYears(20)->toDateString(),
    ])))->toThrow(DobChangeRequiresApprovalException::class);

    expect(Request::query()->where('type', RequestTypeEnum::dobChange->value)->sole()->to_id)->toBe($guardian->id);
});

// The ward list: every group it offers to open opens, and a group the ward only joined comes as its name only.

function glGroup(User $creator, bool $public = false): GroupTherapy
{
    return GroupTherapy::factory()->create([
        'addedby_type' => User::class,
        'addedby_id' => $creator->id,
        'public' => $public,
        'client_was_minor_at_creation' => ! $creator->isAdult(),
        'about' => 'What the members talk about.',
    ]);
}

function glOpens(User $user, GroupTherapy $group): bool
{
    try {
        return EnsureUserHasAccessToTherapyAction::new()->execute(GetTherapyDTO::new()->fromArray(['user' => $user, 'groupTherapy' => $group->fresh()]), 'groupTherapy') === null;
    } catch (TherapyAccessDeniedException) {
        return false;
    }
}

test('the ward group list marks what the guardian can open, and that is exactly what opens', function () {
    [$guardian, $ward] = glGuardianAndWard();
    $created = glGroup($ward);
    $otherCreator = User::factory()->adult()->create(['firstName' => 'Othercreator', 'lastName' => 'Person', 'username' => 'othercreator']);
    $joinedPrivate = glGroup($otherCreator);
    $joinedPrivate->users()->attach($ward->id, ['anonymous' => false, 'was_minor_at_join' => true]);
    $joinedPublic = glGroup(User::factory()->adult()->create(), public: true);
    $joinedPublic->users()->attach($ward->id, ['anonymous' => false, 'was_minor_at_join' => true]);

    $rows = collect($this->actingAs($guardian)->getJson(route('api.group.therapies.ward'))->assertOk()->json('data'))->keyBy('id');

    expect($rows->keys()->sort()->values()->all())->toBe(collect([$created->id, $joinedPrivate->id, $joinedPublic->id])->sort()->values()->all());

    foreach ([$created, $joinedPrivate, $joinedPublic] as $group) {
        expect($rows[$group->id]['guardianCanOpen'])->toBe(glOpens($guardian, $group));
    }

    expect($rows[$created->id]['guardianCanOpen'])->toBeTrue()
        ->and($rows[$joinedPublic->id]['guardianCanOpen'])->toBeTrue()
        ->and($rows[$joinedPrivate->id]['guardianCanOpen'])->toBeFalse();
});

test('a group the ward only joined is shown by its name only: no creator, members or description', function () {
    [$guardian, $ward] = glGuardianAndWard();
    $creator = User::factory()->adult()->create(['firstName' => 'Othercreator', 'lastName' => 'Person', 'username' => 'othercreator']);
    $group = glGroup($creator);
    $group->users()->attach($ward->id, ['anonymous' => false, 'was_minor_at_join' => true]);

    $response = $this->actingAs($guardian)->getJson(route('api.group.therapies.ward'))->assertOk();

    expect($response->json('data.0'))->toBe(['id' => $group->id, 'name' => $group->name, 'guardianCanOpen' => false])
        ->and($response->getContent())->not->toContain('Othercreator')
        ->and($response->getContent())->not->toContain('What the members talk about.');
});
