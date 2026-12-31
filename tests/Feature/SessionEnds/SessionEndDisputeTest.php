<?php

use App\Enums\SessionEndReviewReasonEnum;
use App\Enums\SessionStatusEnum;
use App\Enums\TherapyStatusEnum;
use App\Models\Administrator;
use App\Models\Counsellor;
use App\Models\Guardianship;
use App\Models\Session;
use App\Models\SessionEndReview;
use App\Models\Therapy;
use App\Models\User;
use App\Notifications\SessionEndOutcomeNotification;
use App\Notifications\SessionEndReviewAdminNotification;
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
