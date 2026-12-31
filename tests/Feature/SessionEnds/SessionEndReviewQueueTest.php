<?php

use App\Actions\Admin\GetAdminToDoCountsAction;
use App\Actions\SessionEnd\DecideSessionEndAction;
use App\Actions\SessionEnd\PruneSessionEndReviewNotesAction;
use App\Actions\SessionEnd\SendSessionEndToReviewAction;
use App\Actions\User\AnonymiseClosedAccountAction;
use App\Actions\User\ExportYourDataAction;
use App\Enums\AdministratorTypeEnum;
use App\Enums\OrganizationAdminRoleEnum;
use App\Enums\OrganizationCounsellorCompensationBasisEnum;
use App\Enums\OrganizationCounsellorCompensationTypeEnum;
use App\Enums\OrganizationCounsellorStatusEnum;
use App\Enums\OrganizationMemberBillingModeEnum;
use App\Enums\SessionEndReviewDecisionEnum;
use App\Enums\SessionEndReviewReasonEnum;
use App\Enums\SessionEndReviewStatusEnum;
use App\Enums\SessionStatusEnum;
use App\Enums\TherapyPaymentTypeEnum;
use App\Enums\TherapyPerPaymentEnum;
use App\Enums\TherapySessionTypeEnum;
use App\Enums\TherapyStatusEnum;
use App\Exceptions\SessionException;
use App\Models\AdminContentAccess;
use App\Models\Administrator;
use App\Models\Counsellor;
use App\Models\Guardianship;
use App\Models\Organization;
use App\Models\OrganizationCounsellor;
use App\Models\OrganizationCounsellorCompensation;
use App\Models\OrganizationInvoiceLine;
use App\Models\OrganizationMember;
use App\Models\OrganizationMemberBillingConfig;
use App\Models\OrganizationPaymentInstrument;
use App\Models\Report;
use App\Models\Session;
use App\Models\SessionEndReview;
use App\Models\Suspension;
use App\Models\Therapy;
use App\Models\User;
use App\Notifications\SessionEndOutcomeNotification;
use App\Notifications\SessionEndReviewAdminNotification;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

// SCRUM-558 (M5): "Sessions awaiting a decision" -- the admin queue of session end reviews, deciding one (held: billed as
// a confirmation; abandoned: not billed, the client pointed to a refund), and what is kept of the person's words.
// Helpers are file-local and serq-prefixed (--parallel).

beforeEach(function () {
    Notification::fake();
    Cache::flush();
    config(['support.email' => 'help@talktherapy.test']);
});

function serqAdmin(): User
{
    return User::factory()->adult()->has(Administrator::factory()->state(['type' => AdministratorTypeEnum::normal->value]))->create();
}

// [client, counsellor, therapy, a session waiting for its end] -- a retainer member's paid therapy, so a held session bills.
function serqWaiting(): array
{
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
    $organization = Organization::factory()->create(['is_consumer' => true, 'verified_at' => now()]);
    $organization->admins()->attach(User::factory()->create()->id, ['role' => OrganizationAdminRoleEnum::owner->value]);
    OrganizationPaymentInstrument::factory()->create(['organization_id' => $organization->id, 'currency' => 'GHS']);
    $affiliation = OrganizationCounsellor::factory()->create(['organization_id' => $organization->id, 'counsellor_id' => $counsellor->id, 'status' => OrganizationCounsellorStatusEnum::active->value]);
    OrganizationCounsellorCompensation::factory()->create([
        'organization_counsellor_id' => $affiliation->id, 'type' => OrganizationCounsellorCompensationTypeEnum::percentage->value,
        'basis' => OrganizationCounsellorCompensationBasisEnum::counsellorRate->value, 'percentage' => 80,
    ]);
    $client = User::factory()->adult()->create();
    $membership = OrganizationMember::factory()->create(['organization_id' => $organization->id, 'user_id' => $client->id]);
    OrganizationMemberBillingConfig::factory()->create(['organization_member_id' => $membership->id, 'mode' => OrganizationMemberBillingModeEnum::retainer->value]);
    $therapy = Therapy::factory()->create([
        'addedby_type' => User::class, 'addedby_id' => $client->id, 'counsellor_id' => $counsellor->id,
        'session_type' => TherapySessionTypeEnum::once->value, 'status' => TherapyStatusEnum::in_session->value,
        'payment_type' => TherapyPaymentTypeEnum::paid->value, 'public' => false,
        'payment_data' => ['per' => TherapyPerPaymentEnum::therapy->value, 'amount' => 100, 'currency' => 'GHS'],
    ]);
    $session = Session::factory()->create([
        'for_type' => Therapy::class, 'for_id' => $therapy->id, 'addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id,
        'status' => SessionStatusEnum::held_confirmation->value, 'payment_type' => 'FREE', 'type' => 'ONLINE', 'name' => 'serq Week 4',
        'start_time' => now()->subHours(12), 'end_time' => now()->subHours(11), 'end_requested_at' => now()->subHours(10),
    ]);
    $session->updatedby()->associate($counsellor)->save();

    return [$client, $counsellor, $therapy, $session->fresh()];
}

function serqDisputed(): array
{
    [$client, $counsellor, $therapy, $session] = serqWaiting();
    $review = SendSessionEndToReviewAction::new()->execute($session, SessionEndReviewReasonEnum::disputed, $client, 'serq: it never happened.');

    return [$client, $counsellor, $therapy, $session, $review];
}

function serqRows($test, User $admin, string $query = ''): array
{
    return $test->actingAs($admin)->get(route('administrator.session_end_reviews').$query)->assertOk()->viewData('page')['props']['reviews']['data'];
}

test('the queue lists open reviews 20 a page, filters by reason and finds one by reference', function () {
    $admin = serqAdmin();
    foreach (range(1, 21) as $i) {
        [, , , $session] = serqWaiting();
        SendSessionEndToReviewAction::new()->execute($session, $i === 1 ? SessionEndReviewReasonEnum::backlog : SessionEndReviewReasonEnum::cannotProceed);
    }

    $page = $this->actingAs($admin)->get(route('administrator.session_end_reviews'))->viewData('page')['props']['reviews'];
    expect($page['data'])->toHaveCount(20)->and($page['meta']['total'])->toBe(21)
        ->and(serqRows($this, $admin, '?reason=backlog'))->toHaveCount(1)
        ->and(collect(serqRows($this, $admin))->first())->not->toHaveKey('note');

    $reference = substr(SessionEndReview::query()->first()->public_id, -8);
    expect(serqRows($this, $admin, '?search='.$reference))->toHaveCount(1)
        // As the pages show it, pasted with its prefix, in any case.
        ->and(serqRows($this, $admin, '?search='.urlencode(' ser-'.strtolower($reference).' ')))->toHaveCount(1);
});

test('the queue leaves out sessions the viewer is involved in, and its badge counts them as waiting for another administrator', function () {
    [$client, , , , $review] = serqDisputed();
    $outsider = serqAdmin();
    Administrator::factory()->create(['user_id' => $client->id, 'type' => AdministratorTypeEnum::normal->value]);
    $client = $client->fresh();

    expect(serqRows($this, $client))->toBe([])
        ->and(collect(serqRows($this, serqAdmin()))->pluck('id')->all())->toBe([$review->public_id]);

    $mine = GetAdminToDoCountsAction::new()->counts($client, overview: true);
    expect($mine['sessionEndReviews'])->toBe(0)->and($mine['waitingForAnotherAdmin'])->toBeGreaterThanOrEqual(1)
        ->and(GetAdminToDoCountsAction::new()->counts($outsider)['sessionEndReviews'])->toBe(1)
        ->and($this->actingAs($outsider)->getJson(route('admin.badges'))->json('badges.sessionEndReviews'))->toBe(1);
});

test('an involved administrator gets not found on a review\'s page and can\'t decide it', function () {
    [$client, , , $session, $review] = serqDisputed();
    Administrator::factory()->create(['user_id' => $client->id, 'type' => AdministratorTypeEnum::normal->value]);

    $this->actingAs($client->fresh())->get(route('administrator.session_end_reviews.show', ['review' => $review->public_id]))
        ->assertRedirect(route('administrator.session_end_reviews'));
    $this->actingAs($client->fresh())->post(route('administrator.session_end_reviews.decide', ['review' => $review->public_id]), ['decision' => 'abandoned', 'reason' => 'serq: deciding my own.'])
        ->assertRedirect(route('administrator.session_end_reviews'));

    expect($review->fresh()->status)->toBe(SessionEndReviewStatusEnum::open)
        ->and($session->fresh()->status)->toBe(SessionStatusEnum::held_confirmation->value);
});

test('the page shows the words and masks an anonymous client, and opening it is recorded', function () {
    [$client, , $therapy, , $review] = serqDisputed();
    $therapy->update(['anonymous' => true]);
    $admin = serqAdmin();

    $props = $this->actingAs($admin)->get(route('administrator.session_end_reviews.show', ['review' => $review->public_id]))->assertOk()->viewData('page')['props']['review'];

    expect($props['note'])->toBe('serq: it never happened.')
        ->and($props['therapy']['client'])->not->toBe($client->name)
        ->and($props['raisedBy'])->not->toBe($client->name)
        ->and(AdminContentAccess::query()->where('admin_user_id', $admin->id)->where('resource', AdminContentAccess::SESSION_END_REVIEW)->count())->toBe(1);
});

test('decided held: billed once, the review closed (a later one can open), everyone told without who or why', function () {
    [$client, $counsellor, , $session, $review] = serqDisputed();
    $admin = serqAdmin();

    $this->actingAs($admin)->post(route('administrator.session_end_reviews.decide', ['review' => $review->public_id]), ['decision' => 'held', 'reason' => 'serq: the call log shows both joined.'])
        ->assertRedirect(route('administrator.session_end_reviews.show', ['review' => $review->public_id]))->assertSessionHasNoErrors();

    $review->refresh();
    expect($session->fresh()->status)->toBe(SessionStatusEnum::held->value)
        ->and(OrganizationInvoiceLine::query()->where('session_id', $session->id)->count())->toBe(1)
        ->and($review->status)->toBe(SessionEndReviewStatusEnum::decided)
        ->and($review->decided_by_id)->toBe($admin->id)
        ->and($review->decision_reason)->toBe('serq: the call log shows both joined.')
        ->and($review->open_session_id)->toBeNull();

    Notification::assertSentTo([$client, $counsellor->user], SessionEndOutcomeNotification::class, fn ($n, $c, $notifiable) => $n->kind === SessionEndOutcomeNotification::DECIDED_HELD
        && ! str_contains(json_encode(SessionEndOutcomeNotification::present($n->toArray($notifiable))), $admin->name));

    // Decided once only.
    $this->actingAs(serqAdmin())->post(route('administrator.session_end_reviews.decide', ['review' => $review->public_id]), ['decision' => 'abandoned', 'reason' => 'serq: a second decision.'])
        ->assertSessionHasErrors('alert');
    expect(OrganizationInvoiceLine::query()->where('session_id', $session->id)->count())->toBe(1);
});

test('decided abandoned: not billed, the client pointed to a refund, and another review can open for the session later', function () {
    [$client, $counsellor, , $session, $review] = serqDisputed();

    $this->actingAs(serqAdmin())->post(route('administrator.session_end_reviews.decide', ['review' => $review->public_id]), ['decision' => 'abandoned', 'reason' => 'serq: the counsellor confirmed nobody came.'])
        ->assertSessionHasNoErrors();

    expect($session->fresh()->status)->toBe(SessionStatusEnum::abandoned->value)
        ->and(OrganizationInvoiceLine::query()->count())->toBe(0);
    Notification::assertSentTo($client, SessionEndOutcomeNotification::class, fn ($n, $c, $notifiable) => $n->kind === SessionEndOutcomeNotification::DECIDED_ABANDONED
        && str_contains(SessionEndOutcomeNotification::present($n->toArray($notifiable))->message, 'ask for a refund')
        && SessionEndOutcomeNotification::present($n->toArray($notifiable))->url === route('payments'));
    Notification::assertSentTo($counsellor->user, SessionEndOutcomeNotification::class, fn ($n, $c, $notifiable) => ! str_contains(SessionEndOutcomeNotification::present($n->toArray($notifiable))->message, 'refund'));

    // The unique open_session_id was cleared: a new review of the same session can be opened.
    DB::table('sessions')->where('id', $session->id)->update(['status' => SessionStatusEnum::held_confirmation->value]);
    expect(SendSessionEndToReviewAction::new()->execute($session->fresh(), SessionEndReviewReasonEnum::backlog))->not->toBeNull();
});

test('when every administrator is involved, the support address is told instead', function () {
    [$client, , , $session] = serqWaiting();
    Administrator::factory()->create(['user_id' => $client->id, 'type' => AdministratorTypeEnum::normal->value]);

    SendSessionEndToReviewAction::new()->execute($session, SessionEndReviewReasonEnum::backlog);

    Notification::assertSentTo(new AnonymousNotifiable, SessionEndReviewAdminNotification::class, fn ($n, $channels, $notifiable) => ($notifiable->routes['mail'] ?? null) === 'help@talktherapy.test');
    Notification::assertNotSentTo($client->fresh(), SessionEndReviewAdminNotification::class);
});

test('the person\'s words: erased with their closed account, in their data copy, and cleared a year after the decision', function () {
    [$client, , , , $review] = serqDisputed();

    $copy = implode('', iterator_to_array(ExportYourDataAction::new()->execute($client), false));
    expect(json_decode($copy, true)['sessionEndConcerns'][0]['whatYouWrote'])->toBe('serq: it never happened.');

    // A year after it was decided, the words and who raised them go; the decision stays.
    $review->forceFill(['status' => SessionEndReviewStatusEnum::decided, 'decision' => 'held', 'decided_at' => now()->subDays(366), 'open_session_id' => null])->save();
    [$other, , , , $recent] = serqDisputed();
    $recent->forceFill(['status' => SessionEndReviewStatusEnum::decided, 'decision' => 'held', 'decided_at' => now()->subDays(10), 'open_session_id' => null])->save();

    expect(PruneSessionEndReviewNotesAction::new()->execute())->toBe(1)
        ->and($review->fresh())->note->toBeNull()->raised_by_id->toBeNull()->decision->value->toBe('held')
        ->and($recent->fresh()->note)->not->toBeNull();

    // Closing the account erases theirs at once.
    $other->delete();
    AnonymiseClosedAccountAction::new()->execute($other);
    expect($recent->fresh())->note->toBeNull()->raised_by_id->toBeNull();
});

test('an administrator whose own counsellor counsels the session\'s therapy can\'t see, open or decide its review', function () {
    [, $counsellor, , $session, $review] = serqDisputed();
    $admin = serqAdmin();
    // The administrator is in therapy with the same counsellor (care still active).
    Therapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $admin->id, 'counsellor_id' => $counsellor->id, 'payment_type' => 'FREE', 'status' => TherapyStatusEnum::in_session->value]);

    expect(serqRows($this, $admin))->toBe([])
        ->and(GetAdminToDoCountsAction::new()->counts($admin)['sessionEndReviews'] ?? 0)->toBe(0)
        ->and($review->fresh()->isForAdmin($admin))->toBeFalse();
    $this->actingAs($admin)->get(route('administrator.session_end_reviews.show', ['review' => $review->public_id]))
        ->assertRedirect(route('administrator.session_end_reviews'));
    $this->actingAs($admin)->post(route('administrator.session_end_reviews.decide', ['review' => $review->public_id]), ['decision' => 'abandoned', 'reason' => 'serq: my counsellor\'s session.'])
        ->assertRedirect(route('administrator.session_end_reviews'));

    expect($review->fresh()->isOpen())->toBeTrue()
        ->and($session->fresh()->status)->toBe(SessionStatusEnum::held_confirmation->value);
});

test('decided held although its therapy can\'t go on (a suspended counsellor): allowed, the page warned first', function () {
    [, $counsellor, , $session, $review] = serqDisputed();
    $report = Report::factory()->create();
    Suspension::create(['user_id' => $counsellor->user_id, 'report_id' => $report->id, 'scope' => 'counsellor', 'starts_at' => now()->subMinute(), 'public_reason' => 'serq']);
    $admin = serqAdmin();

    $props = $this->actingAs($admin)->get(route('administrator.session_end_reviews.show', ['review' => $review->public_id]))->viewData('page')['props']['review'];
    expect($props['therapy']['cannotProceed'])->toBeTrue();

    $this->actingAs($admin)->post(route('administrator.session_end_reviews.decide', ['review' => $review->public_id]), ['decision' => 'held', 'reason' => 'serq: it took place before the suspension.'])
        ->assertSessionHasNoErrors();

    expect($session->fresh()->status)->toBe(SessionStatusEnum::held->value)
        ->and(OrganizationInvoiceLine::query()->where('session_id', $session->id)->count())->toBe(1);
});

test('deciding a review whose session was deleted is "not found", never a crash', function () {
    [, , , $session, $review] = serqDisputed();
    DB::table('sessions')->where('id', $session->id)->update(['deleted_at' => now()]);

    expect(fn () => DecideSessionEndAction::new()->execute(serqAdmin(), $review->fresh(), SessionEndReviewDecisionEnum::held, 'serq: deciding a deleted one.'))
        ->toThrow(SessionException::class, DecideSessionEndAction::NOT_FOUND);
    expect($review->fresh()->isOpen())->toBeTrue();
});

test('who raised it: someone no longer in the session is shown as just that', function () {
    [, , , , $review] = serqDisputed();
    $review->raisedBy()->associate(User::factory()->adult()->create())->save();

    $props = $this->actingAs(serqAdmin())->get(route('administrator.session_end_reviews.show', ['review' => $review->public_id]))->viewData('page')['props']['review'];

    expect($props['raisedBy'])->toBe('someone no longer in the session');
});

test('the page shown straight after deciding doesn\'t record a second read', function () {
    [, , , , $review] = serqDisputed();
    $admin = serqAdmin();
    $reads = fn () => AdminContentAccess::query()->where('admin_user_id', $admin->id)->where('resource', AdminContentAccess::SESSION_END_REVIEW)->count();

    $this->actingAs($admin)->get(route('administrator.session_end_reviews.show', ['review' => $review->public_id]))->assertOk();
    $this->actingAs($admin)->post(route('administrator.session_end_reviews.decide', ['review' => $review->public_id]), ['decision' => 'held', 'reason' => 'serq: both joined the call.'])
        ->assertSessionHas('sessionEndReviewJustDecided', $review->public_id);
    $this->actingAs($admin)->withSession(['sessionEndReviewJustDecided' => $review->public_id])
        ->get(route('administrator.session_end_reviews.show', ['review' => $review->public_id]))->assertOk();
    expect($reads())->toBe(1);

    // Opened again later: recorded.
    $this->actingAs($admin)->get(route('administrator.session_end_reviews.show', ['review' => $review->public_id]))->assertOk();
    expect($reads())->toBe(2);
});

test('a reason is trimmed before its length is checked', function () {
    [, , , , $review] = serqDisputed();

    $this->actingAs(serqAdmin())->post(route('administrator.session_end_reviews.decide', ['review' => $review->public_id]), ['decision' => 'held', 'reason' => '   short    '])
        ->assertSessionHasErrors('reason');
    expect($review->fresh()->isOpen())->toBeTrue();
});

test('a review closed undecided is listed under its own status, not as waiting', function () {
    [, , , $session, $review] = serqDisputed();
    $admin = serqAdmin();
    $session->delete();

    expect(serqRows($this, $admin))->toBe([])
        ->and(collect(serqRows($this, $admin, '?status=superseded'))->pluck('status')->all())->toBe(['superseded']);
});

test('a review closed undecided has its words cleared after the retention too', function () {
    [, , , $session, $review] = serqDisputed();
    $session->delete();
    $review->refresh()->forceFill(['decided_at' => now()->subDays(366)])->save();

    expect($review->status)->toBe(SessionEndReviewStatusEnum::superseded)
        ->and(PruneSessionEndReviewNotesAction::new()->execute())->toBe(1)
        ->and($review->fresh())->note->toBeNull()->raised_by_id->toBeNull();
});

test('who raised it: a guardian whose guardianship no longer counts is shown as no longer in the session', function () {
    [$client, , , , $review] = serqDisputed();
    $guardian = User::factory()->adult()->create();
    Guardianship::query()->create(['guardian_id' => $guardian->id, 'ward_id' => $client->id, 'ward_was_minor_at_creation' => false]);
    $review->raisedBy()->associate($guardian)->save();
    $admin = serqAdmin();
    $raisedBy = fn () => $this->actingAs($admin)->get(route('administrator.session_end_reviews.show', ['review' => $review->public_id]))->viewData('page')['props']['review']['raisedBy'];

    expect($raisedBy())->toBe('a guardian of someone in the session');

    Suspension::create(['user_id' => $guardian->id, 'report_id' => Report::factory()->create()->id, 'scope' => 'account', 'starts_at' => now()->subMinute(), 'public_reason' => 'serq']);
    expect($raisedBy())->toBe('someone no longer in the session');
});
