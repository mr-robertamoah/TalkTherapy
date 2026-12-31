<?php

use App\Actions\SessionEnd\AutoConfirmSessionEndsAction;
use App\Actions\SessionEnd\SendSessionEndToReviewAction;
use App\Enums\AdministratorTypeEnum;
use App\Enums\CounsellorGroupTherapyStateEnum;
use App\Enums\OrganizationAdminRoleEnum;
use App\Enums\OrganizationCounsellorCompensationBasisEnum;
use App\Enums\OrganizationCounsellorCompensationTypeEnum;
use App\Enums\OrganizationCounsellorStatusEnum;
use App\Enums\OrganizationMemberBillingModeEnum;
use App\Enums\SessionEndReviewReasonEnum;
use App\Enums\SessionStatusEnum;
use App\Enums\SettingsEnum;
use App\Enums\StarSourceEnum;
use App\Enums\TherapyPaymentTypeEnum;
use App\Enums\TherapyPerPaymentEnum;
use App\Enums\TherapySessionTypeEnum;
use App\Enums\TherapyStatusEnum;
use App\Models\Administrator;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\Guardianship;
use App\Models\Message;
use App\Models\Organization;
use App\Models\OrganizationCounsellor;
use App\Models\OrganizationCounsellorCompensation;
use App\Models\OrganizationInvoiceLine;
use App\Models\OrganizationMember;
use App\Models\OrganizationMemberBillingConfig;
use App\Models\OrganizationPaymentInstrument;
use App\Models\PlatformSetting;
use App\Models\Report;
use App\Models\Session;
use App\Models\SessionEndReview;
use App\Models\Star;
use App\Models\Suspension;
use App\Models\Therapy;
use App\Models\User;
use App\Notifications\SessionEndOutcomeNotification;
use App\Notifications\SessionEndReviewAdminNotification;
use App\Notifications\SessionStatusChangedNotification;
use App\Services\SessionService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

// SCRUM-558 (M4): a session's end that nobody confirms is confirmed by the platform 72 hours after it was asked for --
// billed and starred once, as a person's confirmation would be -- with one reminder 24 hours before. What mustn't be
// billed without a person (the therapy can't go on, whoever asked is gone, or it waited since before this shipped) goes
// to an administrator's review instead. Helpers are file-local and seac-prefixed (--parallel).

beforeEach(fn () => Notification::fake());

function seacCounsellor(): Counsellor
{
    return Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
}

// [client, counsellor, therapy]
function seacTherapy(array $attributes = []): array
{
    $client = User::factory()->adult()->create();
    $counsellor = seacCounsellor();
    $therapy = Therapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $client->id, 'counsellor_id' => $counsellor->id, 'payment_type' => 'FREE', 'status' => TherapyStatusEnum::in_session->value, ...$attributes]);

    return [$client, $counsellor, $therapy];
}

// A session waiting for its end, asked for $hoursAgo hours ago by $asker (a Counsellor or a User).
function seacWaiting(Therapy|GroupTherapy $for, User|Counsellor $asker, ?int $hoursAgo, array $attributes = []): Session
{
    $session = Session::factory()->create([
        'for_type' => $for::class, 'for_id' => $for->id, 'addedby_type' => Counsellor::class,
        'addedby_id' => $for instanceof Therapy ? $for->counsellor_id : $for->addedby_id,
        'status' => SessionStatusEnum::held_confirmation->value, 'payment_type' => 'FREE', 'type' => 'ONLINE',
        'start_time' => now()->subHours(($hoursAgo ?? 0) + 2), 'end_time' => now()->subHours(($hoursAgo ?? 0) + 1),
        'end_requested_at' => $hoursAgo === null ? null : now()->subHours($hoursAgo),
        ...$attributes,
    ]);
    $session->updatedby()->associate($asker)->save();

    return $session->fresh();
}

function seacRun(): void
{
    AutoConfirmSessionEndsAction::new()->execute();
}

function seacMessage(Session $session, User|Counsellor $from): void
{
    $message = Message::factory()->make();
    $message->from()->associate($from);
    $message->for()->associate($session);
    $message->save();
    $message->forceFill(['created_at' => $session->start_time->copy()->addMinutes(5)])->save();
}

function seacAdmin(): User
{
    return User::factory()->adult()->has(Administrator::factory()->state(['type' => AdministratorTypeEnum::normal->value]))->create();
}

// A retainer member of an organisation that pays $counsellor, in a paid therapy with them.
function seacRetainerTherapy(Counsellor $counsellor): array
{
    $organization = Organization::factory()->create(['is_consumer' => true, 'verified_at' => now()]);
    $organization->admins()->attach(User::factory()->create()->id, ['role' => OrganizationAdminRoleEnum::owner->value]);
    OrganizationPaymentInstrument::factory()->create(['organization_id' => $organization->id, 'currency' => 'GHS']);
    $affiliation = OrganizationCounsellor::factory()->create(['organization_id' => $organization->id, 'counsellor_id' => $counsellor->id, 'status' => OrganizationCounsellorStatusEnum::active->value]);
    OrganizationCounsellorCompensation::factory()->create([
        'organization_counsellor_id' => $affiliation->id, 'type' => OrganizationCounsellorCompensationTypeEnum::percentage->value,
        'basis' => OrganizationCounsellorCompensationBasisEnum::counsellorRate->value, 'percentage' => 80,
    ]);
    $member = User::factory()->adult()->create();
    $membership = OrganizationMember::factory()->create(['organization_id' => $organization->id, 'user_id' => $member->id]);
    OrganizationMemberBillingConfig::factory()->create(['organization_member_id' => $membership->id, 'mode' => OrganizationMemberBillingModeEnum::retainer->value]);
    $therapy = Therapy::factory()->create([
        'addedby_type' => User::class, 'addedby_id' => $member->id, 'counsellor_id' => $counsellor->id,
        'session_type' => TherapySessionTypeEnum::once->value, 'status' => TherapyStatusEnum::in_session->value,
        'payment_type' => TherapyPaymentTypeEnum::paid->value,
        'payment_data' => ['per' => TherapyPerPaymentEnum::therapy->value, 'amount' => 100, 'currency' => 'GHS'],
    ]);

    return [$member, $therapy];
}

test('after 72 hours the end is confirmed: held once, billed once and starred, everyone told it was automatic', function (bool $simulated) {
    $counsellor = seacCounsellor();
    [$member, $therapy] = seacRetainerTherapy($counsellor);
    // A therapy that started while payments were simulated keeps them simulated (SimulatedPayments::appliesTo).
    if ($simulated) {
        $therapy->forceFill(['payments_simulated_at' => now()->subDays(5)])->save();
    }
    $session = seacWaiting($therapy, $counsellor, 73);
    seacMessage($session, $member);
    seacMessage($session, $counsellor);

    seacRun();
    seacRun();

    $session->refresh();
    expect($session->status)->toBe(SessionStatusEnum::held->value)
        ->and($session->end_auto_confirmed_at)->not->toBeNull()
        ->and($session->ended_at)->not->toBeNull()
        ->and(OrganizationInvoiceLine::query()->where('session_id', $session->id)->count())->toBe(1)
        ->and((bool) OrganizationInvoiceLine::query()->where('session_id', $session->id)->sole()->organizationInvoice->is_simulated)->toBe($simulated)
        ->and(Star::query()->where('source', StarSourceEnum::sessionHeld->value)->where('starreable_id', $session->id)->count())->toBe(1);

    foreach ([$member, $counsellor->user] as $person) {
        Notification::assertSentToTimes($person, SessionEndOutcomeNotification::class, 1);
        Notification::assertSentTo($person, SessionEndOutcomeNotification::class, fn ($n) => $n->kind === SessionEndOutcomeNotification::AUTO_CONFIRMED);
    }
})->with(['real payments' => false, 'simulated payments' => true]);

test('the wording never says the session took place', function () {
    $entry = SessionEndOutcomeNotification::present(['kind' => SessionEndOutcomeNotification::AUTO_CONFIRMED, 'sessionName' => 'Week 3']);

    expect($entry->message)->toContain('confirmed automatically because nobody confirmed it within 72 hours')
        ->not->toContain('took place')->not->toContain('was held');
});

test('a person confirming at the same moment wins: confirmed once, never by the platform as well', function () {
    [$client, $counsellor, $therapy] = seacTherapy();
    $session = seacWaiting($therapy, $counsellor, 73);

    // The person's confirmation lands first (as if it held the lock first).
    $this->actingAs($client)->postJson(route('api.sessions.end', ['sessionId' => $session->id]))->assertSuccessful();
    $confirmed = SessionService::new()->confirmEndOnBehalfOfPlatform($session);

    expect($confirmed)->toBeNull()
        ->and($session->fresh())->status->toBe(SessionStatusEnum::held->value)->end_auto_confirmed_at->toBeNull();
});

test('one reminder about 24 hours before the deadline, to the side that has to confirm', function () {
    [$client, $counsellor, $therapy] = seacTherapy();
    $session = seacWaiting($therapy, $counsellor, 49);
    $early = seacWaiting($therapy, $counsellor, 30);

    seacRun();
    seacRun();

    Notification::assertSentToTimes($client, SessionEndOutcomeNotification::class, 1);
    Notification::assertSentTo($client, SessionEndOutcomeNotification::class, fn ($n) => $n->kind === SessionEndOutcomeNotification::REMINDER && $n->session->is($session) && $n->deadline !== null);
    Notification::assertNotSentTo($counsellor->user, SessionEndOutcomeNotification::class);
    expect($session->fresh())->status->toBe(SessionStatusEnum::held_confirmation->value)->end_reminded_at->not->toBeNull()
        ->and($early->fresh()->end_reminded_at)->toBeNull();
});

test('what mustn\'t be billed without a person goes to an administrator, never auto-confirmed', function (Closure $arrange, SessionEndReviewReasonEnum $reason) {
    [$client, $counsellor, $therapy] = seacTherapy();
    $session = $arrange($client, $counsellor, $therapy);
    // Its counsellor is an administrator too: involved, never alerted about their own session.
    Administrator::factory()->create(['user_id' => $counsellor->user_id, 'type' => AdministratorTypeEnum::normal->value]);
    $involved = $counsellor->user->fresh();
    $outsider = seacAdmin();

    seacRun();

    $review = SessionEndReview::query()->where('session_id', $session->id)->sole();
    expect($review->reason)->toBe($reason)
        ->and($session->fresh())->status->toBe(SessionStatusEnum::held_confirmation->value)->end_auto_confirmed_at->toBeNull()
        ->and(OrganizationInvoiceLine::query()->count())->toBe(0);
    Notification::assertSentTo($outsider, SessionEndReviewAdminNotification::class);
    Notification::assertNotSentTo($involved, SessionEndReviewAdminNotification::class);
    Notification::assertSentTo($counsellor->user, SessionEndOutcomeNotification::class, fn ($n) => $n->kind === SessionEndOutcomeNotification::SENT_FOR_REVIEW);

    // Never twice: it has an open review now.
    seacRun();
    expect(SessionEndReview::query()->where('session_id', $session->id)->count())->toBe(1);
})->with([
    'its counsellor is suspended' => [function (User $client, Counsellor $counsellor, Therapy $therapy) {
        $report = new Report(['description' => 'seac', 'data' => []]);
        $report->addedby()->associate(User::factory()->create());
        $report->save();
        Suspension::create(['user_id' => $counsellor->user_id, 'report_id' => $report->id, 'scope' => 'counsellor', 'starts_at' => now()->subMinute(), 'public_reason' => 'seac']);

        return seacWaiting($therapy, $client, 73);
    }, SessionEndReviewReasonEnum::cannotProceed],
    'its client is a minor paused for a missing guardian' => [function (User $client, Counsellor $counsellor, Therapy $therapy) {
        $minor = User::factory()->create(['dob' => now()->subYears(15)->toDateString()]);
        $therapy->forceFill(['addedby_id' => $minor->id])->save();

        return seacWaiting($therapy->fresh(), $counsellor, 73);
    }, SessionEndReviewReasonEnum::cannotProceed],
    'whoever asked is gone' => [function (User $client, Counsellor $counsellor, Therapy $therapy) {
        $session = seacWaiting($therapy, $counsellor, 73);
        DB::table('sessions')->where('id', $session->id)->update(['updatedby_type' => User::class, 'updatedby_id' => 999999]);

        return $session->fresh();
    }, SessionEndReviewReasonEnum::partyGone],
    'everyone who could confirm it is gone (the client closed their account)' => [function (User $client, Counsellor $counsellor, Therapy $therapy) {
        $session = seacWaiting($therapy, $counsellor, 73);
        $client->delete();

        return $session;
    }, SessionEndReviewReasonEnum::partyGone],
    'it waited since long before this shipped' => [fn (User $client, Counsellor $counsellor, Therapy $therapy) => seacWaiting($therapy, $counsellor, null, [
        'start_time' => now()->subDays(10), 'end_time' => now()->subDays(10)->addHour(),
    ]), SessionEndReviewReasonEnum::backlog],
]);

test('a session already waiting when this shipped, but recent, gets a fresh window and its people are told the deadline', function () {
    [$client, $counsellor, $therapy] = seacTherapy();
    $session = seacWaiting($therapy, $counsellor, null, ['start_time' => now()->subDays(2), 'end_time' => now()->subDays(2)->addHour()]);

    seacRun();

    $session->refresh();
    expect($session->status)->toBe(SessionStatusEnum::held_confirmation->value)
        ->and($session->end_requested_at->diffInMinutes(now()))->toBeLessThan(2)
        ->and(SessionEndReview::query()->count())->toBe(0);
    Notification::assertSentTo([$client, $counsellor->user], SessionEndOutcomeNotification::class, fn ($n) => $n->kind === SessionEndOutcomeNotification::REMINDER && $n->deadline !== null);
});

test('the switch turns it all off', function () {
    config(['limits.session_end_auto_confirm_enabled' => false]);
    [, $counsellor, $therapy] = seacTherapy();
    $session = seacWaiting($therapy, $counsellor, 100);

    seacRun();

    expect($session->fresh()->status)->toBe(SessionStatusEnum::held_confirmation->value);
    Notification::assertNothingSent();
});

test('the window starts when the end is asked for and is cleared if the session steps back', function () {
    [$client, $counsellor, $therapy] = seacTherapy();
    $session = Session::factory()->create([
        'for_type' => Therapy::class, 'for_id' => $therapy->id, 'addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id,
        'status' => SessionStatusEnum::in_session->value, 'payment_type' => 'FREE', 'type' => 'ONLINE',
        'start_time' => now()->subHours(2), 'end_time' => now()->subHour(),
    ]);

    $this->actingAs($counsellor->user)->postJson(route('api.sessions.end', ['sessionId' => $session->id]))->assertSuccessful();
    expect($session->fresh())->status->toBe(SessionStatusEnum::held_confirmation->value)->end_requested_at->not->toBeNull();
    Notification::assertSentTo($client, SessionStatusChangedNotification::class, fn ($n, $channels, $notifiable) => str_contains(implode(' ', $n->toMail($notifiable)->introLines), 'TalkTherapy confirms it automatically'));

    $this->actingAs(seacAdmin())->postJson(route('api.sessions.in_session', ['sessionId' => $session->id]))->assertSuccessful();
    expect($session->fresh())->status->toBe(SessionStatusEnum::in_session_confirmation->value)->end_requested_at->toBeNull()->end_reminded_at->toBeNull();
});

test('both directions: a client\'s end request is confirmed for the counsellor too, billed once, both told', function () {
    $counsellor = seacCounsellor();
    [$member, $therapy] = seacRetainerTherapy($counsellor);
    $session = seacWaiting($therapy, $member, 73);

    seacRun();

    expect($session->fresh()->status)->toBe(SessionStatusEnum::held->value)
        ->and(OrganizationInvoiceLine::query()->where('session_id', $session->id)->count())->toBe(1);
    Notification::assertSentTo($member, SessionEndOutcomeNotification::class, fn ($n, $c, $notifiable) => $n->kind === SessionEndOutcomeNotification::AUTO_CONFIRMED
        && str_contains(SessionEndOutcomeNotification::present($n->toArray($notifiable))->message, 'ask for a refund'));
    Notification::assertSentTo($counsellor->user, SessionEndOutcomeNotification::class, fn ($n, $c, $notifiable) => $n->toArray($notifiable)['role'] === 'counsellor'
        && ! str_contains(SessionEndOutcomeNotification::present($n->toArray($notifiable))->message, 'refund'));
});

test('71 hours: reminded only; 72 hours: confirmed', function () {
    [, $counsellor, $therapy] = seacTherapy();
    $almost = seacWaiting($therapy, $counsellor, 71);
    $due = seacWaiting($therapy, $counsellor, 72);

    seacRun();

    expect($almost->fresh())->status->toBe(SessionStatusEnum::held_confirmation->value)->end_reminded_at->not->toBeNull()
        ->and($due->fresh()->status)->toBe(SessionStatusEnum::held->value);
});

test('one broken session never stops the rest', function () {
    [, $counsellor, $therapy] = seacTherapy();
    $broken = seacWaiting($therapy, $counsellor, 80);
    DB::table('sessions')->where('id', $broken->id)->update(['for_type' => 'App\\Models\\NoSuchThing']);
    $fine = seacWaiting($therapy, $counsellor, 80);

    seacRun();

    expect($fine->fresh()->status)->toBe(SessionStatusEnum::held->value)
        ->and(DB::table('sessions')->where('id', $broken->id)->value('status'))->toBe(SessionStatusEnum::held_confirmation->value);
});

test('a group with a member who is a minor paused for a missing guardian goes to review, never auto-billed', function () {
    $counsellor = seacCounsellor();
    $group = GroupTherapy::factory()->create(['addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id, 'payment_type' => 'FREE', 'status' => TherapyStatusEnum::in_session->value]);
    $group->counsellors()->attach($counsellor->id, ['state' => CounsellorGroupTherapyStateEnum::active->value, 'role' => 'NORMAL']);
    $adult = User::factory()->adult()->create();
    $minor = User::factory()->create(['dob' => now()->subYears(15)->toDateString()]);
    $group->users()->attach($adult->id, ['anonymous' => false, 'background_story' => 'x']);
    $group->users()->attach($minor->id, ['anonymous' => false, 'background_story' => 'x', 'was_minor_at_join' => true]);
    $session = seacWaiting($group, $counsellor, 73);

    seacRun();

    expect($session->fresh()->status)->toBe(SessionStatusEnum::held_confirmation->value)
        ->and(SessionEndReview::query()->where('session_id', $session->id)->value('reason'))->toBe(SessionEndReviewReasonEnum::cannotProceed);
});

test('a minor\'s guardians hear what happened to the end too', function () {
    [, $counsellor] = seacTherapy();
    $minor = User::factory()->create(['dob' => now()->subYears(15)->toDateString()]);
    $guardian = User::factory()->adult()->create();
    Guardianship::query()->create(['guardian_id' => $guardian->id, 'ward_id' => $minor->id, 'ward_was_minor_at_creation' => true]);
    $therapy = Therapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $minor->id, 'counsellor_id' => $counsellor->id, 'payment_type' => 'FREE', 'status' => TherapyStatusEnum::in_session->value, 'client_was_minor_at_creation' => true]);
    $session = seacWaiting($therapy, $counsellor, 73);

    seacRun();

    expect($session->fresh()->status)->toBe(SessionStatusEnum::held->value);
    Notification::assertSentTo([$minor, $guardian, $counsellor->user], SessionEndOutcomeNotification::class, fn ($n) => $n->kind === SessionEndOutcomeNotification::AUTO_CONFIRMED);
});

test('no deadline while an administrator is deciding it, or while the switch is off', function () {
    [, $counsellor, $therapy] = seacTherapy();
    $session = seacWaiting($therapy, $counsellor, 10);
    expect($session->endDeadline())->not->toBeNull();

    config(['limits.session_end_auto_confirm_enabled' => false]);
    expect($session->endDeadline())->toBeNull();

    config(['limits.session_end_auto_confirm_enabled' => true]);
    SendSessionEndToReviewAction::new()->execute($session, SessionEndReviewReasonEnum::disputed);
    expect($session->fresh()->endDeadline())->toBeNull();
});

test('switching it back on after a pause gives lapsed sessions a fresh window, never a burst of confirmations', function () {
    [, $counsellor, $therapy] = seacTherapy();
    $session = seacWaiting($therapy, $counsellor, 10);

    config(['limits.session_end_auto_confirm_enabled' => false]);
    seacRun();
    $this->travel(5)->days();

    config(['limits.session_end_auto_confirm_enabled' => true]);
    seacRun();

    $session->refresh();
    expect($session->status)->toBe(SessionStatusEnum::held_confirmation->value)
        ->and($session->end_requested_at->diffInMinutes(now()))->toBeLessThan(2)
        ->and(PlatformSetting::query()->where('key', SettingsEnum::sessionEndAutoConfirmPausedAt->value)->exists())->toBeFalse();
});

test('a group\'s session is confirmed too, and its members are told', function () {
    $counsellor = seacCounsellor();
    $group = GroupTherapy::factory()->create(['addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id, 'payment_type' => 'FREE', 'status' => TherapyStatusEnum::in_session->value]);
    $group->counsellors()->attach($counsellor->id, ['state' => CounsellorGroupTherapyStateEnum::active->value, 'role' => 'NORMAL']);
    $member = User::factory()->adult()->create();
    $group->users()->attach($member->id, ['anonymous' => false, 'background_story' => 'x']);
    $session = seacWaiting($group, $counsellor, 73);

    seacRun();

    expect($session->fresh()->status)->toBe(SessionStatusEnum::held->value);
    Notification::assertSentTo($member, SessionEndOutcomeNotification::class, fn ($n) => $n->kind === SessionEndOutcomeNotification::AUTO_CONFIRMED);
});

test('a quick help chat\'s session is left to its own help actions', function () {
    [, $counsellor, $therapy] = seacTherapy();
    $session = seacWaiting($therapy, $counsellor, 100);
    DB::table('sessions')->where('id', $session->id)->update(['is_help_chat' => true]);

    seacRun();

    expect($session->fresh()->status)->toBe(SessionStatusEnum::held_confirmation->value);
});

test('the page gets the deadline, and the therapy\'s end refusal gives it instead of "contact support"', function () {
    [$client, $counsellor, $therapy] = seacTherapy(['session_type' => 'PERIODIC']);
    seacWaiting($therapy, $counsellor, 80, ['status' => SessionStatusEnum::held->value]);
    $session = seacWaiting($therapy, $counsellor, 10);

    $json = $this->actingAs($client)->getJson(route('api.sessions.show', ['sessionId' => $session->id]))->assertOk()->json();
    expect(($json['data'] ?? $json)['endDeadline'])->not->toBeNull();

    $refusal = $this->actingAs($client)->postJson(route('api.therapies.end', ['therapyId' => $therapy->id]))->assertStatus(422);
    expect($refusal->json('message'))->toContain('confirmed automatically on')->not->toContain('contact support')
        ->and($refusal->json('code'))->toBeNull();
});

test('the sweep is scheduled hourly at :17, without overlapping, on one server', function () {
    $event = collect(app(Schedule::class)->events())->first(fn ($event) => $event->description === 'auto-confirm-session-ends');

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('17 * * * *')
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->onOneServer)->toBeTrue();
});
