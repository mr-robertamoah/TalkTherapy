<?php

use App\Actions\Admin\GetAdminToDoCountsAction;
use App\Actions\Session\ChangeSessionStatusAction;
use App\Actions\Session\EnsureConfirmedByAnotherPersonAction;
use App\Actions\SessionEnd\AutoConfirmSessionEndsAction;
use App\DTOs\CreateSessionDTO;
use App\Enums\CounsellorGroupTherapyStateEnum;
use App\Enums\SessionEndReviewReasonEnum;
use App\Enums\SessionEndReviewStatusEnum;
use App\Enums\SessionStatusEnum;
use App\Enums\TherapyStatusEnum;
use App\Models\Administrator;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\Guardianship;
use App\Models\Report;
use App\Models\Session;
use App\Models\SessionEndReview;
use App\Models\Suspension;
use App\Models\Therapy;
use App\Models\User;
use App\Notifications\SessionEndOutcomeNotification;
use App\Notifications\SessionEndReviewAdminNotification;
use App\Services\SessionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

// SCRUM-558 (M5): "Something's wrong with this session" -- anyone in it (a minor client's guardian too) sends what went
// wrong to an administrator instead of confirming its end. The others are told a concern was raised -- never who, never
// what. Helpers are file-local and sedp-prefixed (--parallel).

beforeEach(fn () => Notification::fake());

// [client, counsellor, therapy, a session waiting for its end (asked for by the counsellor 10 hours ago)]
function sedpWaiting(?User $client = null, array $therapy = []): array
{
    $client ??= User::factory()->adult()->create();
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
    $therapy = Therapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $client->id, 'counsellor_id' => $counsellor->id, 'payment_type' => 'FREE', 'status' => TherapyStatusEnum::in_session->value, ...$therapy]);
    $session = Session::factory()->create([
        'for_type' => Therapy::class, 'for_id' => $therapy->id, 'addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id,
        'status' => SessionStatusEnum::held_confirmation->value, 'payment_type' => 'FREE', 'type' => 'ONLINE', 'name' => 'sedp Week 2',
        'start_time' => now()->subHours(12), 'end_time' => now()->subHours(11), 'end_requested_at' => now()->subHours(10),
    ]);
    $session->updatedby()->associate($counsellor)->save();

    return [$client, $counsellor, $therapy, $session->fresh()];
}

function sedpDispute($test, User $who, Session $session, mixed $reason = 'The counsellor never joined the call.')
{
    return $test->actingAs($who)->postJson(route('api.sessions.end_dispute', ['sessionId' => $session->id]), ['reason' => $reason]);
}

test('the client raises a concern: a review is opened, the others told without the words or who, admins alerted', function () {
    [$client, $counsellor, , $session] = sedpWaiting();
    $admin = User::factory()->adult()->has(Administrator::factory())->create();

    sedpDispute($this, $client, $session)->assertSuccessful()->assertJsonPath('session.endInReview', true)->assertJsonPath('session.viewerMayDispute', false);

    $review = SessionEndReview::query()->sole();
    expect($review->reason)->toBe(SessionEndReviewReasonEnum::disputed)
        ->and($review->note)->toBe('The counsellor never joined the call.')
        ->and($review->raisedBy->is($client))->toBeTrue()
        // Encrypted at rest.
        ->and(DB::table('session_end_reviews')->value('note'))->not->toContain('never joined');

    Notification::assertSentTo($counsellor->user, SessionEndOutcomeNotification::class, function ($n, $channels, $notifiable) {
        $text = json_encode(SessionEndOutcomeNotification::present($n->toArray($notifiable))).json_encode($n->toArray($notifiable));

        return $n->kind === SessionEndOutcomeNotification::DISPUTED && ! str_contains($text, 'never joined') && ! str_contains($text, 'raised_by');
    });
    Notification::assertNotSentTo($client, SessionEndOutcomeNotification::class);
    Notification::assertSentTo($admin, SessionEndReviewAdminNotification::class);
});

test('the counsellor who asked, and a minor client\'s guardian, may raise one too', function (string $who) {
    $minor = User::factory()->create(['dob' => now()->subYears(15)->toDateString()]);
    $guardian = User::factory()->adult()->create();
    Guardianship::query()->create(['guardian_id' => $guardian->id, 'ward_id' => $minor->id, 'ward_was_minor_at_creation' => true]);
    [, $counsellor, , $session] = sedpWaiting($minor, ['client_was_minor_at_creation' => true]);

    sedpDispute($this, $who === 'guardian' ? $guardian : $counsellor->user, $session)->assertSuccessful();
    expect(SessionEndReview::query()->count())->toBe(1);
})->with(['the counsellor who asked' => 'counsellor', 'the minor client\'s guardian' => 'guardian']);

test('refused: someone not in it, a session not waiting for its end, one already in review, a reason too short or long', function () {
    [$client, , , $session] = sedpWaiting();

    sedpDispute($this, User::factory()->adult()->create(), $session)->assertStatus(422)->assertJsonPath('message', __('sessions.dispute.errors.not_allowed'));
    sedpDispute($this, $client, $session, 'too short')->assertStatus(422)->assertJsonPath('message', __('sessions.dispute.errors.reason'));
    sedpDispute($this, $client, $session, str_repeat('x', 1001))->assertStatus(422);
    expect(SessionEndReview::query()->count())->toBe(0);

    sedpDispute($this, $client, $session)->assertSuccessful();
    sedpDispute($this, $client, $session)->assertStatus(422)->assertJsonPath('message', __('sessions.dispute.errors.already_in_review'));

    [$other, , , $held] = sedpWaiting();
    $held->update(['status' => SessionStatusEnum::held->value]);
    sedpDispute($this, $other, $held)->assertStatus(422)->assertJsonPath('message', __('sessions.dispute.errors.not_waiting'));
    expect(SessionEndReview::query()->count())->toBe(1);
});

test('the route is rate limited on its own counter', function () {
    $throttles = collect(app('router')->getRoutes()->getByName('api.sessions.end_dispute')->gatherMiddleware())->filter(fn ($m) => str_starts_with($m, 'throttle:'))->values()->all();

    expect($throttles)->toBe(['throttle:5,10,api.sessions.end_dispute']);
});

// SCRUM-558 (M5 review): an open review freezes the session's end.

// [counsellor, member one, member two, group, a group session waiting for its end (asked for by the counsellor)]
function sedpGroupWaiting(): array
{
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
    $group = GroupTherapy::factory()->create(['addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id, 'payment_type' => 'FREE', 'status' => TherapyStatusEnum::in_session->value]);
    $group->counsellors()->attach($counsellor->id, ['state' => CounsellorGroupTherapyStateEnum::active->value, 'role' => 'NORMAL']);
    [$one, $two] = [User::factory()->adult()->create(), User::factory()->adult()->create()];
    $group->users()->attach($one->id, ['anonymous' => false, 'background_story' => 'sedp']);
    $group->users()->attach($two->id, ['anonymous' => false, 'background_story' => 'sedp']);
    $session = Session::factory()->create([
        'for_type' => GroupTherapy::class, 'for_id' => $group->id, 'addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id,
        'status' => SessionStatusEnum::held_confirmation->value, 'payment_type' => 'FREE', 'type' => 'ONLINE', 'name' => 'sedp group',
        'start_time' => now()->subHours(12), 'end_time' => now()->subHours(11), 'end_requested_at' => now()->subHours(10),
    ]);
    $session->updatedby()->associate($counsellor)->save();

    return [$counsellor, $one, $two, $group, $session->fresh()];
}

test('while one member\'s concern is open, another member can\'t confirm the end', function () {
    [, $one, $two, , $session] = sedpGroupWaiting();
    expect(EnsureConfirmedByAnotherPersonAction::mayConfirm($session, $two))->toBeTrue();

    sedpDispute($this, $one, $session)->assertSuccessful();

    $this->actingAs($two)->postJson(route('api.sessions.end', ['sessionId' => $session->id]))
        ->assertStatus(422)->assertJsonPath('message', __('sessions.errors.end_in_review'));
    expect($session->fresh()->status)->toBe(SessionStatusEnum::held_confirmation->value)
        ->and(EnsureConfirmedByAnotherPersonAction::mayConfirm($session->fresh(), $two))->toBeFalse()
        ->and(SessionEndReview::query()->sole()->isOpen())->toBeTrue();
});

test('an uninvolved administrator can\'t confirm, abandon or restart a disputed session through the session endpoints', function () {
    [$client, , , $session] = sedpWaiting();
    $admin = User::factory()->adult()->has(Administrator::factory())->create();
    sedpDispute($this, $client, $session)->assertSuccessful();

    foreach (['api.sessions.end', 'api.sessions.abandon', 'api.sessions.in_session'] as $route) {
        $this->actingAs($admin)->postJson(route($route, ['sessionId' => $session->id]))
            ->assertStatus(422)->assertJsonPath('message', __('sessions.errors.end_in_review_admin'));
    }

    expect($session->fresh()->status)->toBe(SessionStatusEnum::held_confirmation->value)
        ->and(SessionEndReview::query()->sole()->isOpen())->toBeTrue();
});

test('a session that stops waiting another way closes its review undecided, and a new one can open when it waits again', function () {
    [$client, $counsellor, , $session] = sedpWaiting();
    $admin = User::factory()->adult()->has(Administrator::factory())->create();
    sedpDispute($this, $client, $session)->assertSuccessful();
    $first = SessionEndReview::query()->sole();

    // The backstop: any change out of HELD_CONFIRMATION (here, a step back no endpoint allows while it is in review).
    SessionService::new()->withSessionLock($session, fn (Session $locked) => ChangeSessionStatusAction::new()->execute(
        CreateSessionDTO::new()->fromArray(['session' => $locked, 'user' => $admin]),
        SessionStatusEnum::in_session->value,
    ));

    $first->refresh();
    expect($first->status)->toBe(SessionEndReviewStatusEnum::superseded)
        ->and($first->decided_at)->not->toBeNull()
        ->and($first->open_session_id)->toBeNull()
        ->and($first->decision)->toBeNull()
        ->and((new SessionEndReviewAdminNotification($first->public_id, 'disputed'))->shouldSend($admin, 'mail'))->toBeFalse()
        ->and(GetAdminToDoCountsAction::new()->counts($admin)['sessionEndReviews'] ?? 0)->toBe(0);

    // It waits for its end again: a new concern opens a new review.
    DB::table('sessions')->where('id', $session->id)->update(['status' => SessionStatusEnum::in_session->value]);
    $this->actingAs($counsellor->user)->postJson(route('api.sessions.end', ['sessionId' => $session->id]))->assertSuccessful();
    expect($session->fresh()->status)->toBe(SessionStatusEnum::held_confirmation->value);
    sedpDispute($this, $client, $session)->assertSuccessful();

    expect(SessionEndReview::query()->count())->toBe(2)
        ->and(SessionEndReview::query()->open()->count())->toBe(1);
});

test('deleting a session, softly or for good, closes its open review', function (bool $forGood) {
    [$client, , , $session] = sedpWaiting();
    sedpDispute($this, $client, $session)->assertSuccessful();

    $forGood ? $session->forceDelete() : $session->delete();

    expect(SessionEndReview::query()->sole())->status->toBe(SessionEndReviewStatusEnum::superseded)->open_session_id->toBeNull();
})->with(['soft' => false, 'for good' => true]);

test('a disputed session is never confirmed automatically, however long it waits', function () {
    [$client, , , $session] = sedpWaiting();
    sedpDispute($this, $client, $session)->assertSuccessful();

    $this->travel(5)->days();
    AutoConfirmSessionEndsAction::new()->execute();

    expect($session->fresh())->status->toBe(SessionStatusEnum::held_confirmation->value)->end_auto_confirmed_at->toBeNull()
        ->and($session->fresh()->endDeadline())->toBeNull();
});

test('a disputed session can\'t be deleted by its counsellor or an administrator: the concern stays open', function () {
    [$client, $counsellor, , $session] = sedpWaiting();
    $session->update(['addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id]);
    sedpDispute($this, $client, $session)->assertSuccessful();
    $admin = User::factory()->adult()->has(Administrator::factory())->create();

    $this->actingAs($counsellor->user)->deleteJson(route('api.sessions.delete', ['sessionId' => $session->id]))
        ->assertStatus(422)->assertJsonPath('message', __('sessions.errors.end_in_review'));
    $this->actingAs($admin)->deleteJson(route('api.sessions.delete', ['sessionId' => $session->id]))
        ->assertStatus(422)->assertJsonPath('message', __('sessions.errors.end_in_review_admin'));

    expect($session->fresh())->not->toBeNull()
        ->and(SessionEndReview::query()->sole()->isOpen())->toBeTrue();
});

test('a guardian whose guardianship ended, or no longer counts, isn\'t told and can\'t raise a concern', function (string $how) {
    $minor = User::factory()->create(['dob' => now()->subYears(15)->toDateString()]);
    $guardian = User::factory()->adult()->create();
    $former = User::factory()->adult()->create();
    Guardianship::query()->create(['guardian_id' => $guardian->id, 'ward_id' => $minor->id, 'ward_was_minor_at_creation' => true]);
    $link = Guardianship::query()->create(['guardian_id' => $former->id, 'ward_id' => $minor->id, 'ward_was_minor_at_creation' => true]);
    if ($how === 'ended') {
        $link->delete();
    } else {
        Suspension::create(['user_id' => $former->id, 'report_id' => Report::factory()->create()->id, 'scope' => 'account', 'starts_at' => now()->subMinute(), 'public_reason' => 'sedp']);
    }
    [, , , $session] = sedpWaiting($minor, ['client_was_minor_at_creation' => true]);

    $told = $session->peopleToldAboutItsEnd();
    expect($told->contains(fn (User $person) => $person->is($guardian)))->toBeTrue()
        ->and($told->contains(fn (User $person) => $person->is($former)))->toBeFalse();
    // Refused (a suspended account is stopped before it reaches the action at all).
    expect(sedpDispute($this, $former, $session)->status())->toBeIn([403, 422])
        ->and(SessionEndReview::query()->count())->toBe(0);
})->with(['ended' => 'ended', 'their account is suspended' => 'suspended']);

test('a 1:1 client who is a minor paused for a missing guardian isn\'t told about the end', function () {
    $minor = User::factory()->create(['dob' => now()->subYears(15)->toDateString()]);
    [, $counsellor, , $session] = sedpWaiting($minor, ['client_was_minor_at_creation' => true]);

    expect($minor->isPausedForMissingGuardian())->toBeTrue()
        ->and($session->peopleToldAboutItsEnd()->pluck('id')->all())->toBe([$counsellor->user_id]);
});
