<?php

use App\Actions\Auth\CreateAccountAction;
use App\Actions\Auth\SetNewPasswordAction;
use App\Actions\Guardianship\CreateGuardianshipAction;
use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

// SCRUM-574 (SCRUM-573 M1): the pieces pulled out for the account-setup tools, which the guardianship request, the
// guardianship link and the password reset now share (their own suites cover those flows end to end).

test('CreateGuardianshipAction makes the row with the ward\'s age snapshot, once', function () {
    $guardian = User::factory()->adult()->create();
    $ward = User::factory()->create(['dob' => now()->subYears(12)->toDateString()]);

    $row = CreateGuardianshipAction::new()->execute($guardian, $ward);

    expect($row)->not->toBeNull()
        ->and($row->guardian_id)->toBe($guardian->id)
        ->and($row->ward_id)->toBe($ward->id)
        ->and((bool) $row->ward_was_minor_at_creation)->toBeTrue()
        ->and(CreateGuardianshipAction::new()->execute($guardian, $ward))->toBeNull()
        ->and($ward->guardians()->count())->toBe(1);
});

test('CreateGuardianshipAction runs the caller\'s check first, and a refusal creates nothing', function () {
    $guardian = User::factory()->adult()->create();
    $ward = User::factory()->create(['dob' => now()->subYears(12)->toDateString()]);

    expect(fn () => CreateGuardianshipAction::new()->execute($guardian, $ward, fn () => throw new RuntimeException('not eligible')))
        ->toThrow(RuntimeException::class, 'not eligible');
    expect($ward->guardians()->count())->toBe(0);
});

test('SetNewPasswordAction sets the password and verifies the email only when asked', function () {
    Event::fake([PasswordReset::class]);
    $user = User::factory()->unverified()->create(['username' => 'yaw_a', 'password' => null]);

    SetNewPasswordAction::new()->execute($user, 'quiet-harbour-2026');
    expect(Hash::check('quiet-harbour-2026', $user->fresh()->password))->toBeTrue()
        ->and($user->fresh()->hasVerifiedEmail())->toBeFalse();

    SetNewPasswordAction::new()->execute($user->fresh(), 'other-harbour-2027', verifyEmail: true);
    expect($user->fresh()->hasVerifiedEmail())->toBeTrue();
    Event::assertDispatchedTimes(PasswordReset::class, 2);

    expect(fn () => SetNewPasswordAction::new()->execute($user->fresh(), 'yaw_a-harbour-2026'))->toThrow(ValidationException::class);
});

test('CreateAccountAction still counts sign-ups per address unless told not to', function () {
    config(['user.registrations_per_hour_per_address' => 1]);
    $make = fn (string $name) => fn () => ['username' => $name, 'password' => null];

    CreateAccountAction::new()->execute('203.0.113.9', $make('first_one'));
    expect(fn () => CreateAccountAction::new()->execute('203.0.113.9', $make('second_one')))->toThrow(ValidationException::class);

    expect(CreateAccountAction::new()->execute('203.0.113.9', $make('third_one'), limited: false)->username)->toBe('third_one');
});
