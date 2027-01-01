<?php

use App\Actions\Therapy\EnsureUserHasAccessToTherapyAction;
use App\DTOs\GetTherapyDTO;
use App\Exceptions\TherapyAccessDeniedException;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\Guardianship;
use App\Models\Therapy;
use App\Models\User;

test('the addedby user of a non-public group therapy is granted access', function () {
    $addedbyUser = User::factory()->create();
    $groupTherapy = GroupTherapy::factory()->create([
        'addedby_type' => User::class,
        'addedby_id' => $addedbyUser->id,
        'public' => false,
    ]);

    $dto = GetTherapyDTO::new()->fromArray([
        'user' => $addedbyUser,
        'groupTherapy' => $groupTherapy,
    ]);

    expect(fn () => EnsureUserHasAccessToTherapyAction::new()->execute($dto, 'groupTherapy'))
        ->not->toThrow(TherapyAccessDeniedException::class);
});

test('an assigned counsellor of a non-public group therapy is granted access', function () {
    $addedbyUser = User::factory()->create();
    $groupTherapy = GroupTherapy::factory()->create([
        'addedby_type' => User::class,
        'addedby_id' => $addedbyUser->id,
        'public' => false,
    ]);

    $counsellorUser = User::factory()->create();
    $counsellor = Counsellor::factory()->create(['user_id' => $counsellorUser->id]);
    $groupTherapy->counsellors()->attach($counsellor->id, ['state' => 'ACTIVE', 'role' => 'NORMAL']);

    $dto = GetTherapyDTO::new()->fromArray([
        'user' => $counsellorUser,
        'groupTherapy' => $groupTherapy,
    ]);

    expect(fn () => EnsureUserHasAccessToTherapyAction::new()->execute($dto, 'groupTherapy'))
        ->not->toThrow(TherapyAccessDeniedException::class);
});

test('an unrelated user is denied access to a non-public group therapy', function () {
    // This is the fail-closed regression guard: before this fix, isParticipant() always
    // returned false AND isGuardianOfAUserFor() always returned true, so this exact scenario
    // was silently granting access to everyone. Both bugs had to be fixed together for this
    // to correctly deny access.
    $addedbyUser = User::factory()->create();
    $groupTherapy = GroupTherapy::factory()->create([
        'addedby_type' => User::class,
        'addedby_id' => $addedbyUser->id,
        'public' => false,
    ]);

    $unrelatedUser = User::factory()->create();

    $dto = GetTherapyDTO::new()->fromArray([
        'user' => $unrelatedUser,
        'groupTherapy' => $groupTherapy,
    ]);

    expect(fn () => EnsureUserHasAccessToTherapyAction::new()->execute($dto, 'groupTherapy'))
        ->toThrow(TherapyAccessDeniedException::class);
});

test('any authenticated user is granted access to a public group therapy regardless of participation', function () {
    $addedbyUser = User::factory()->create();
    $groupTherapy = GroupTherapy::factory()->create([
        'addedby_type' => User::class,
        'addedby_id' => $addedbyUser->id,
        'public' => true,
    ]);

    $unrelatedUser = User::factory()->create();

    $dto = GetTherapyDTO::new()->fromArray([
        'user' => $unrelatedUser,
        'groupTherapy' => $groupTherapy,
    ]);

    expect(fn () => EnsureUserHasAccessToTherapyAction::new()->execute($dto, 'groupTherapy'))
        ->not->toThrow(TherapyAccessDeniedException::class);
});

test('a guardian of the addedby user is granted access to a non-public group therapy', function () {
    // Previously untestable: isGuardianOfAUserFor() delegates to isGuardianOf(), which was
    // itself broken (SCRUM-63) and could never return true for two distinct users. Fixing
    // isGuardianOf() closes this gap.
    $wardUser = User::factory()->create();
    $guardianUser = User::factory()->adult()->create(); // SCRUM-609: a guardian who counts is an adult
    Guardianship::query()->create(['guardian_id' => $guardianUser->id, 'ward_id' => $wardUser->id]);

    $groupTherapy = GroupTherapy::factory()->create([
        'addedby_type' => User::class,
        'addedby_id' => $wardUser->id,
        'public' => false,
    ]);

    $dto = GetTherapyDTO::new()->fromArray([
        'user' => $guardianUser,
        'groupTherapy' => $groupTherapy,
    ]);

    expect(fn () => EnsureUserHasAccessToTherapyAction::new()->execute($dto, 'groupTherapy'))
        ->not->toThrow(TherapyAccessDeniedException::class);
});

test('a guest (null user) is explicitly denied access to a non-public group therapy, not via an uncaught TypeError', function () {
    // SCRUM-76: before this fix, a null user reached isParticipant(User $user) (non-nullable
    // typed) and threw a TypeError instead of the intended TherapyAccessDeniedException --
    // it happened to still fail closed because the calling controller's generic
    // catch (Throwable $th) redirected it, but that was accidental, not an explicit guard.
    $addedbyUser = User::factory()->create();
    $groupTherapy = GroupTherapy::factory()->create([
        'addedby_type' => User::class,
        'addedby_id' => $addedbyUser->id,
        'public' => false,
    ]);

    $dto = GetTherapyDTO::new()->fromArray([
        'user' => null,
        'groupTherapy' => $groupTherapy,
    ]);

    expect(fn () => EnsureUserHasAccessToTherapyAction::new()->execute($dto, 'groupTherapy'))
        ->toThrow(TherapyAccessDeniedException::class);
});

test('a guest (null user) is granted access to a public group therapy', function () {
    $addedbyUser = User::factory()->create();
    $groupTherapy = GroupTherapy::factory()->create([
        'addedby_type' => User::class,
        'addedby_id' => $addedbyUser->id,
        'public' => true,
    ]);

    $dto = GetTherapyDTO::new()->fromArray([
        'user' => null,
        'groupTherapy' => $groupTherapy,
    ]);

    expect(fn () => EnsureUserHasAccessToTherapyAction::new()->execute($dto, 'groupTherapy'))
        ->not->toThrow(TherapyAccessDeniedException::class);
});

test('a guardian of the addedby user is granted access to a non-public individual therapy', function () {
    $wardUser = User::factory()->create();
    $guardianUser = User::factory()->adult()->create(); // SCRUM-609: a guardian who counts is an adult
    Guardianship::query()->create(['guardian_id' => $guardianUser->id, 'ward_id' => $wardUser->id]);

    $therapy = Therapy::factory()->create([
        'addedby_type' => User::class,
        'addedby_id' => $wardUser->id,
        'public' => false,
    ]);

    $dto = GetTherapyDTO::new()->fromArray([
        'user' => $guardianUser,
        'therapy' => $therapy,
    ]);

    expect(fn () => EnsureUserHasAccessToTherapyAction::new()->execute($dto))
        ->not->toThrow(TherapyAccessDeniedException::class);
});

// SCRUM-385: the denial names neither the therapy nor its id -- the caller isn't allowed to see it.
test('the access-denied message says "this therapy" or "this group therapy", never an id', function () {
    $owner = User::factory()->create();
    $outsider = User::factory()->create();
    $therapy = Therapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $owner->id, 'public' => false, 'name' => 'Private name']);
    $groupTherapy = GroupTherapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $owner->id, 'public' => false, 'name' => 'Private group']);

    expect(fn () => EnsureUserHasAccessToTherapyAction::new()->execute(GetTherapyDTO::new()->fromArray(['user' => $outsider, 'therapy' => $therapy])))
        ->toThrow(TherapyAccessDeniedException::class, 'You are not allowed to access this therapy.');
    expect(fn () => EnsureUserHasAccessToTherapyAction::new()->execute(GetTherapyDTO::new()->fromArray(['user' => $outsider, 'groupTherapy' => $groupTherapy]), 'groupTherapy'))
        ->toThrow(TherapyAccessDeniedException::class, 'You are not allowed to access this group therapy.');
    // A guest is turned away by the earlier guard, with the same wording.
    expect(fn () => EnsureUserHasAccessToTherapyAction::new()->execute(GetTherapyDTO::new()->fromArray(['therapy' => $therapy])))
        ->toThrow(TherapyAccessDeniedException::class, 'You are not allowed to access this therapy.');
});
