<?php

use App\Actions\VideoConsent\GrantVideoConsentAction;
use App\Actions\VideoConsent\RevokeVideoConsentAction;
use App\Actions\VideoConsent\SendGuardianVideoConsentRemindersAction;
use App\Actions\VideoConsent\SetVideoConsentModeAction;
use App\Enums\VideoConsentReminderWindowEnum;
use App\Exceptions\VideoConsentException;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\Guardianship;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\User;
use App\Models\VideoConsent;
use App\Notifications\GuardianVideoConsentReminderNotification;
use Illuminate\Support\Facades\Notification;

// SCRUM-609 (security review): video consent follows the same rule as the rest of a guardian's access -- a guardianship
// that counts, of a ward who is still a minor. An adult needs no video consent (SCRUM-288 Q6), so a former guardian of a
// ward who turned 18 is not reminded about their sessions, can't read the consent history (which names co-guardians and
// the ward's therapies), and can't grant, revoke or change the mode. The "minor at creation" snapshot is no reason to.

/** @return array{guardian: User, ward: User, therapy: Therapy, session: Session} */
function vcmSetup(): array
{
    $ward = User::factory()->create(['dob' => now()->subYears(15)->toDateString()]);
    $guardian = User::factory()->adult()->create();
    Guardianship::query()->create(['guardian_id' => $guardian->id, 'ward_id' => $ward->id]);
    $therapy = Therapy::factory()->create([
        'addedby_type' => User::class,
        'addedby_id' => $ward->id,
        'counsellor_id' => Counsellor::factory()->create(['user_id' => User::factory()->adult()])->id,
        'public' => false,
        'client_was_minor_at_creation' => true,
        'video_consent_mode' => 'PER_THERAPY',
    ]);
    $session = Session::factory()->create([
        'for_type' => Therapy::class,
        'for_id' => $therapy->id,
        'type' => 'ONLINE',
        'status' => 'PENDING',
        'start_time' => now()->addMinutes(30),
        'end_time' => now()->addMinutes(90),
    ]);

    return compact('guardian', 'ward', 'therapy', 'session');
}

function vcmTurn18(User $ward): void
{
    $ward->update(['dob' => now()->subYears(18)->subDay()->toDateString()]);
}

test('an active guardian of a minor is reminded, reads the trail, grants, revokes and sets the mode', function () {
    Notification::fake();
    ['guardian' => $guardian, 'therapy' => $therapy] = vcmSetup();

    SendGuardianVideoConsentRemindersAction::new()->execute(VideoConsentReminderWindowEnum::hour_before);
    Notification::assertSentTo($guardian, GuardianVideoConsentReminderNotification::class);

    SetVideoConsentModeAction::new()->execute($therapy, $guardian, 'PER_THERAPY');
    $consent = GrantVideoConsentAction::new()->execute($guardian, $therapy);
    $this->actingAs($guardian)->getJson(route('therapies.video_consent.audit_trail', ['therapyId' => $therapy->id]))
        ->assertOk()->assertJsonCount(1, 'data');
    expect(RevokeVideoConsentAction::new()->execute($guardian, $consent)->revoked_at)->not->toBeNull();
});

test('the guardian of a ward who turned 18 is not reminded about their sessions', function () {
    Notification::fake();
    ['guardian' => $guardian, 'ward' => $ward] = vcmSetup();
    vcmTurn18($ward);

    SendGuardianVideoConsentRemindersAction::new()->execute(VideoConsentReminderWindowEnum::hour_before);

    Notification::assertNotSentTo($guardian, GuardianVideoConsentReminderNotification::class);
});

test('the guardian of a ward who turned 18 can\'t read the consent trail, grant, revoke or set the mode', function () {
    ['guardian' => $guardian, 'ward' => $ward, 'therapy' => $therapy] = vcmSetup();
    $consent = VideoConsent::factory()->create([
        'ward_id' => $ward->id, 'guardian_id' => $guardian->id, 'consentable_type' => Therapy::class, 'consentable_id' => $therapy->id,
    ]);
    vcmTurn18($ward);
    $guardian = $guardian->fresh();

    $this->actingAs($guardian)->getJson(route('therapies.video_consent.audit_trail', ['therapyId' => $therapy->id]))
        ->assertStatus(422)->assertJsonMissingPath('data');
    expect(fn () => GrantVideoConsentAction::new()->execute($guardian, $therapy->fresh()))->toThrow(VideoConsentException::class)
        ->and(fn () => RevokeVideoConsentAction::new()->execute($guardian, $consent->fresh()))->toThrow(VideoConsentException::class)
        ->and(fn () => SetVideoConsentModeAction::new()->execute($therapy->fresh(), $guardian, 'PER_SESSION'))->toThrow(VideoConsentException::class);

    expect($consent->fresh()->revoked_at)->toBeNull()
        ->and($therapy->fresh()->video_consent_mode)->toBe('PER_THERAPY');
});

test('a group\'s video consent is shown to an active guardian of a minor member only', function () {
    ['guardian' => $guardian, 'ward' => $ward] = vcmSetup();
    $group = GroupTherapy::factory()->create([
        'addedby_type' => User::class,
        'addedby_id' => $ward->id,
        'public' => false,
        'client_was_minor_at_creation' => true,
    ]);

    $this->actingAs($guardian)->getJson(route('group.therapies.video_consent.show', ['groupTherapyId' => $group->id]))->assertOk();

    vcmTurn18($ward);

    $this->actingAs($guardian->fresh())->getJson(route('group.therapies.video_consent.show', ['groupTherapyId' => $group->id]))
        ->assertStatus(422)->assertJsonMissingPath('data');
    $this->actingAs($guardian->fresh())->postJson(route('group.therapies.video_consent.grant', ['groupTherapyId' => $group->id]), ['wardId' => $ward->id, 'scope' => 'group'])
        ->assertStatus(422);
});
