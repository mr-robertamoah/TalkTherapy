<?php

use App\Actions\Link\CreateLinkAction;
use App\Actions\Link\PerformTherapyCounsellorLinkAction;
use App\DTOs\CreateLinkDTO;
use App\Enums\LinkStateEnum;
use App\Enums\LinkTypeEnum;
use App\Exceptions\CounsellorNotFoundException;
use App\Exceptions\LinkException;
use App\Models\Counsellor;
use App\Models\Guardianship;
use App\Models\Therapy;
use App\Models\User;
use App\Notifications\TherapyAssistanceLinkNotification;
use App\Notifications\TherapyAssistanceRequestAcceptedGuardianNotification;
use App\Services\LinkService;
use Illuminate\Support\Facades\Notification;

// SCRUM-98: extends the same therapy-row-lock fix SCRUM-91 applied to
// RespondToTherapyAssistanceRequestAction to this second, independent code path for assigning a
// counsellor to a therapy (the invite-link flow) -- closing the same TOCTOU race here too.

test('using a therapy-counsellor link assigns the counsellor and notifies the link creator', function () {
    Notification::fake();

    $therapyOwner = User::factory()->adult()->create();
    $therapy = Therapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $therapyOwner->id]);
    $counsellorUser = User::factory()->adult()->create();
    $counsellor = Counsellor::factory()->create(['user_id' => $counsellorUser->id]);

    $link = CreateLinkAction::new()->execute(
        CreateLinkDTO::new()->fromArray([
            'addedby' => $therapyOwner,
            'for' => $therapy,
            'type' => LinkTypeEnum::therapyCounsellor->value,
        ])
    );

    PerformTherapyCounsellorLinkAction::new()->execute(
        CreateLinkDTO::new()->fromArray([
            'user' => $counsellorUser,
            'link' => $link,
        ])
    );

    expect($therapy->fresh()->counsellor_id)->toBe($counsellor->id);
    Notification::assertSentTo($therapyOwner, TherapyAssistanceLinkNotification::class);
});

test('using a therapy-counsellor link deactivates it so it cannot be replayed (SCRUM-101)', function () {
    Notification::fake();

    $therapyOwner = User::factory()->adult()->create();
    $therapy = Therapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $therapyOwner->id]);
    $counsellorUser = User::factory()->adult()->create();
    Counsellor::factory()->create(['user_id' => $counsellorUser->id]);

    $link = CreateLinkAction::new()->execute(
        CreateLinkDTO::new()->fromArray([
            'addedby' => $therapyOwner,
            'for' => $therapy,
            'type' => LinkTypeEnum::therapyCounsellor->value,
        ])
    );

    PerformTherapyCounsellorLinkAction::new()->execute(
        CreateLinkDTO::new()->fromArray([
            'user' => $counsellorUser,
            'link' => $link,
        ])
    );

    expect($link->fresh()->state)->toBe(LinkStateEnum::inactive->value)
        ->and($link->fresh()->used_at)->not->toBeNull(); // SCRUM-415: marked used, never to be switched back on
});

test('a non-counsellor user reaching this action gets a clean exception instead of an uncaught Error (SCRUM-101)', function () {
    $therapyOwner = User::factory()->adult()->create();
    $therapy = Therapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $therapyOwner->id]);
    $nonCounsellorUser = User::factory()->adult()->create();

    $link = CreateLinkAction::new()->execute(
        CreateLinkDTO::new()->fromArray([
            'addedby' => $therapyOwner,
            'for' => $therapy,
            'type' => LinkTypeEnum::therapyCounsellor->value,
        ])
    );

    expect(fn () => PerformTherapyCounsellorLinkAction::new()->execute(
        CreateLinkDTO::new()->fromArray([
            'user' => $nonCounsellorUser,
            'link' => $link,
        ])
    ))->toThrow(CounsellorNotFoundException::class);
});

test('a therapy-counsellor link cannot be replayed through LinkService::confirmLink once used (SCRUM-101, SCRUM-418)', function () {
    Notification::fake();

    $therapyOwner = User::factory()->adult()->create();
    $therapy = Therapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $therapyOwner->id]);
    $firstCounsellorUser = User::factory()->adult()->create();
    Counsellor::factory()->create(['user_id' => $firstCounsellorUser->id]);
    $secondCounsellorUser = User::factory()->adult()->create();
    Counsellor::factory()->create(['user_id' => $secondCounsellorUser->id]);

    $link = CreateLinkAction::new()->execute(
        CreateLinkDTO::new()->fromArray([
            'addedby' => $therapyOwner,
            'for' => $therapy,
            'type' => LinkTypeEnum::therapyCounsellor->value,
        ])
    );

    LinkService::new()->confirmLink(
        CreateLinkDTO::new()->fromArray(['user' => $firstCounsellorUser, 'link' => $link])
    );

    expect(fn () => LinkService::new()->confirmLink(
        CreateLinkDTO::new()->fromArray(['user' => $secondCounsellorUser, 'link' => $link->fresh()])
    ))->toThrow(LinkException::class, 'This link is no longer active.');

    // SCRUM-418: and through the action with a stale (still active) copy, as a racer would hold it -- the
    // link is re-read under its lock now, not only guarded by the therapy's.
    $stale = $link->fresh()->replicate()->forceFill(['id' => $link->id, 'state' => 'ACTIVE']);
    $therapy->update(['counsellor_id' => null]);
    expect(fn () => PerformTherapyCounsellorLinkAction::new()->execute(
        CreateLinkDTO::new()->fromArray(['user' => $secondCounsellorUser, 'link' => $stale])
    ))->toThrow(LinkException::class, 'This link is no longer active.');
    $therapy->update(['counsellor_id' => Counsellor::query()->where('user_id', $firstCounsellorUser->id)->value('id')]);

    expect($therapy->fresh()->counsellor_id)->toBe(Counsellor::query()->where('user_id', $firstCounsellorUser->id)->value('id'));
});

test('using a therapy-counsellor link once the therapy was concurrently assigned a counsellor throws instead of overwriting the assignment', function () {
    Notification::fake();

    // A therapy-counsellor link and a therapy-assistance-request accept both assign a
    // counsellor to the same therapy, so the therapy row is the shared mutable resource: this
    // link use and a concurrently-committing accept (or a second concurrent link use) could
    // otherwise both see no counsellor assigned yet and both "win", losing one of the two
    // counsellor_id writes (SCRUM-98). Force-loading the link's `for` (Therapy) relation while
    // still counsellor-less, then applying the "other" assignment directly, reproduces exactly
    // that race window -- the fix is only proven if it re-reads the therapy fresh under a lock
    // rather than trusting that stale, cached relation.
    $therapyOwner = User::factory()->adult()->create();
    $therapy = Therapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $therapyOwner->id]);

    $firstCounsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);

    $secondCounsellorUser = User::factory()->adult()->create();
    Counsellor::factory()->create(['user_id' => $secondCounsellorUser->id]);

    $link = CreateLinkAction::new()->execute(
        CreateLinkDTO::new()->fromArray([
            'addedby' => $therapyOwner,
            'for' => $therapy,
            'type' => LinkTypeEnum::therapyCounsellor->value,
        ])
    );

    $secondDTO = CreateLinkDTO::new()->fromArray([
        'user' => $secondCounsellorUser,
        'link' => $link,
    ]);
    $secondDTO->link->for; // force-load the still counsellor-less Therapy relation.

    $therapy->update(['counsellor_id' => $firstCounsellor->id]);

    expect(fn () => PerformTherapyCounsellorLinkAction::new()->execute($secondDTO))
        ->toThrow(LinkException::class);

    expect($therapy->fresh()->counsellor_id)->toBe($firstCounsellor->id);
    Notification::assertNothingSent();
});

// TT-4.10b/SCRUM-291: the guardian alert here must follow the stable client_was_minor_at_creation
// snapshot, not a live re-check of the link creator's (self-editable) dob. SCRUM-609: and the client must still be a
// minor -- an adult is nobody's ward, whatever the snapshot (and a ward's dob no longer changes without a guardian's
// approval, SCRUM-292/295).

test('using a therapy-counsellor link does not alert the guardian of a client who is an adult now, though the snapshot says minor', function () {
    Notification::fake();

    $therapyOwner = User::factory()->adult()->create();
    $guardian = User::factory()->adult()->create();
    Guardianship::query()->create(['guardian_id' => $guardian->id, 'ward_id' => $therapyOwner->id]);
    $therapy = Therapy::factory()->create([
        'addedby_type' => User::class,
        'addedby_id' => $therapyOwner->id,
        'client_was_minor_at_creation' => true,
    ]);
    $counsellorUser = User::factory()->adult()->create();
    Counsellor::factory()->create(['user_id' => $counsellorUser->id]);

    $link = CreateLinkAction::new()->execute(
        CreateLinkDTO::new()->fromArray([
            'addedby' => $therapyOwner,
            'for' => $therapy,
            'type' => LinkTypeEnum::therapyCounsellor->value,
        ])
    );

    PerformTherapyCounsellorLinkAction::new()->execute(
        CreateLinkDTO::new()->fromArray(['user' => $counsellorUser, 'link' => $link])
    );

    Notification::assertNotSentTo($guardian, TherapyAssistanceRequestAcceptedGuardianNotification::class);
});

// SCRUM-358: this link type's own addedby is client-suppliable (LinkController accepts any
// addedbyType/addedbyId EnsureAddedbyIsValidAction will allow), so the alert must never follow it --
// it always goes to the guardians of the THERAPY'S OWN CLIENT (judged by the therapy's snapshot),
// and never to the guardians of whoever happened to create the link.
test('alerts the therapy client\'s guardians, not the link creator\'s, when the link\'s addedby does not match the therapy\'s own client', function () {
    Notification::fake();

    $therapyOwner = User::factory()->create(['dob' => now()->subYears(15)->toDateString()]);
    $therapyOwnerGuardian = User::factory()->adult()->create();
    Guardianship::query()->create(['guardian_id' => $therapyOwnerGuardian->id, 'ward_id' => $therapyOwner->id]);
    $therapy = Therapy::factory()->create([
        'addedby_type' => User::class,
        'addedby_id' => $therapyOwner->id,
        'client_was_minor_at_creation' => true,
    ]);

    $linkCreator = User::factory()->adult()->create();
    $linkCreatorGuardian = User::factory()->adult()->create();
    Guardianship::query()->create(['guardian_id' => $linkCreatorGuardian->id, 'ward_id' => $linkCreator->id]);
    $counsellorUser = User::factory()->adult()->create();
    Counsellor::factory()->create(['user_id' => $counsellorUser->id]);

    $link = CreateLinkAction::new()->execute(
        CreateLinkDTO::new()->fromArray([
            'addedby' => $linkCreator,
            'for' => $therapy,
            'type' => LinkTypeEnum::therapyCounsellor->value,
        ])
    );

    PerformTherapyCounsellorLinkAction::new()->execute(
        CreateLinkDTO::new()->fromArray(['user' => $counsellorUser, 'link' => $link])
    );

    // The therapy's client was a minor at creation, so THEIR guardian is told -- the link
    // creator's guardian, a stranger to this therapy, never is.
    Notification::assertSentTo($therapyOwnerGuardian, TherapyAssistanceRequestAcceptedGuardianNotification::class);
    Notification::assertNotSentTo($linkCreatorGuardian, TherapyAssistanceRequestAcceptedGuardianNotification::class);
});
