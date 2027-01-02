<?php

use App\Actions\Guardianship\AskGuardiansToPayAction;
use App\Actions\Guardianship\GetGuardianPaymentAskStateAction;
use App\Actions\Guardianship\PruneGuardianPaymentAsksAction;
use App\Actions\User\AnonymiseClosedAccountAction;
use App\Enums\CounsellorGroupTherapyStateEnum;
use App\Enums\OrganizationCounsellorStatusEnum;
use App\Enums\OrganizationMemberBillingModeEnum;
use App\Enums\TransactionStatusEnum;
use App\Exceptions\GuardianRequiredException;
use App\Exceptions\TransactionException;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\GuardianPaymentAsk;
use App\Models\Guardianship;
use App\Models\Organization;
use App\Models\OrganizationCounsellor;
use App\Models\OrganizationCounsellorCompensation;
use App\Models\OrganizationMember;
use App\Models\OrganizationMemberBillingConfig;
use App\Models\Report;
use App\Models\Session;
use App\Models\Suspension;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use App\Notifications\WardAskedGuardianToPayNotification;
use App\Support\PayableSubject;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;

// SCRUM-624 (SCRUM-593 M6): a minor asks their guardians to pay for one of their places (AskGuardiansToPayAction), the
// "asked" state the page shows (GetGuardianPaymentAskStateAction), and the guardian's notice
// (WardAskedGuardianToPayNotification). Helpers are file-local and agp-prefixed (--parallel).

beforeEach(function () {
    Notification::fake();
    config(['services.paystack.secret_key' => 'agp_secret', 'services.paystack.public_key' => 'pk_test_agp', 'payments.simulated' => false]);
});

function agpWard(array $attributes = []): User
{
    return User::factory()->create(['dob' => now()->subYears(14)->toDateString(), 'firstName' => 'Agpward', 'lastName' => 'Minor', 'otherNames' => null, 'email_verified_at' => now(), ...$attributes]);
}

function agpGuardianOf(User $ward, array $attributes = []): User
{
    $guardian = User::factory()->adult()->create(['email_verified_at' => now(), ...$attributes]);
    Guardianship::query()->create(['guardian_id' => $guardian->id, 'ward_id' => $ward->id]);

    return $guardian;
}

function agpCounsellor(string $firstName = 'Agpcounsellor', ?User $user = null): Counsellor
{
    return Counsellor::factory()->create(['name' => "{$firstName} Doctor", 'user_id' => ($user ?? User::factory()->adult()->create(['firstName' => $firstName, 'lastName' => 'Doctor']))->id]);
}

function agpTherapy(User $client, string $per = 'PER_THERAPY', array $attributes = []): Therapy
{
    return Therapy::factory()->create([
        'addedby_type' => User::class, 'addedby_id' => $client->id, 'counsellor_id' => agpCounsellor()->id,
        'public' => false, 'anonymous' => false, 'payment_type' => 'PAID', 'session_type' => 'PERIODIC', 'status' => 'IN_SESSION', 'max_sessions' => 5,
        'name' => 'agp secret therapy name', 'background_story' => 'agp secret story',
        'payment_data' => ['per' => $per, 'amount' => 150, 'currency' => 'GHS', 'inPersonAmount' => 90, 'strictPaymentGate' => false],
        ...$attributes,
    ]);
}

function agpGroup(string $per, User ...$members): GroupTherapy
{
    $counsellor = agpCounsellor('Agpgroupcounsellor');
    $group = GroupTherapy::factory()->create([
        'addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id, 'public' => false, 'payment_type' => 'PAID', 'status' => 'IN_SESSION',
        'name' => 'agp secret group name', 'about' => 'agp secret group story',
        'payment_data' => ['per' => $per, 'amount' => 100, 'currency' => 'GHS', 'shareEqually' => true, 'strictPaymentGate' => false],
    ]);
    $group->counsellors()->attach($counsellor->id, ['state' => CounsellorGroupTherapyStateEnum::active->value, 'role' => 'NORMAL']);
    foreach ($members as $member) {
        $group->users()->attach($member->id, ['anonymous' => false]);
    }

    return $group;
}

function agpSession(Therapy|GroupTherapy $owner, array $attributes = []): Session
{
    return Session::factory()->create([
        'for_type' => $owner::class, 'for_id' => $owner->id, 'addedby_type' => $owner->addedby_type, 'addedby_id' => $owner->addedby_id,
        'name' => 'agp secret session name', 'about' => 'agp secret session notes',
        'payment_type' => 'PAID', 'type' => 'ONLINE', 'status' => 'PENDING',
        'start_time' => now()->addDay(), 'end_time' => now()->addDay()->addHour(),
        ...$attributes,
    ]);
}

function agpSuspend(User $user): void
{
    $report = new Report(['description' => 'agp', 'data' => []]);
    $report->addedby()->associate(User::factory()->create());
    $report->save();
    Suspension::query()->create(['user_id' => $user->id, 'report_id' => $report->id, 'scope' => 'account', 'starts_at' => now()->subMinute(), 'public_reason' => 'For the test.']);
}

function agpRetainerFor(User $ward, Therapy $therapy): void
{
    $organization = Organization::factory()->create(['is_consumer' => true, 'verified_at' => now()]);
    $affiliation = OrganizationCounsellor::factory()->create([
        'organization_id' => $organization->id, 'counsellor_id' => $therapy->counsellor_id, 'status' => OrganizationCounsellorStatusEnum::active->value,
    ]);
    OrganizationCounsellorCompensation::factory()->create(['organization_counsellor_id' => $affiliation->id]);
    $member = OrganizationMember::factory()->create(['organization_id' => $organization->id, 'user_id' => $ward->id]);
    OrganizationMemberBillingConfig::factory()->create(['organization_member_id' => $member->id, 'mode' => OrganizationMemberBillingModeEnum::retainer->value]);
}

function agpAskRoute(Therapy|GroupTherapy|Session $payable): string
{
    return match (true) {
        $payable instanceof Session => route('sessions.guardian_payment.ask', $payable->id),
        $payable instanceof GroupTherapy => route('group.therapies.guardian_payment.ask', $payable->id),
        default => route('therapies.guardian_payment.ask', $payable->id),
    };
}

function agpAsk(User $ward, Therapy|GroupTherapy|Session $payable)
{
    return test()->actingAs($ward)->postJson(agpAskRoute($payable));
}

// The one notification a guardian was sent (null if none).
function agpNoticeTo(User $guardian): ?WardAskedGuardianToPayNotification
{
    $sent = Notification::sent($guardian, WardAskedGuardianToPayNotification::class);

    return $sent->count() === 1 ? $sent->first() : null;
}

// --- the ask ----------------------------------------------------------------------------------------------------------

test('a minor asks for each kind of place and their guardian is told once', function (Closure $make) {
    $ward = agpWard();
    $guardian = agpGuardianOf($ward);
    $payable = $make($ward);

    agpAsk($ward, $payable)->assertOk()->assertJson(['sent' => true, 'message' => __('guardian.pay.ask.sent')]);

    Notification::assertSentToTimes($guardian, WardAskedGuardianToPayNotification::class, 1);
    expect(agpNoticeTo($guardian)->toArray($guardian))->toBe([
        'guardianId' => $guardian->id, 'wardId' => $ward->id, 'subject' => PayableSubject::of($payable), 'payableId' => $payable->id,
    ]);
})->with([
    'a 1:1 therapy paid per therapy' => [fn (User $ward) => agpTherapy($ward)],
    'a group place paid per therapy' => [fn (User $ward) => agpGroup('PER_THERAPY', $ward)],
    'a session of a group paid per session' => [fn (User $ward) => agpSession(agpGroup('PER_SESSION', $ward))],
    'a session of a 1:1 paid per session' => [fn (User $ward) => agpSession(agpTherapy($ward, 'PER_SESSION'))],
]);

test('only the guardians who could pay for it now are told', function () {
    $ward = agpWard();
    $payer = agpGuardianOf($ward);
    $therapy = agpTherapy($ward);
    // A guardian who is the therapy's counsellor may not pay for it (the payment's gate).
    $counsellorGuardian = agpGuardianOf($ward);
    $therapy->update(['counsellor_id' => agpCounsellor(user: $counsellorGuardian)->id]);
    // A suspended guardian doesn't count; nor does someone whose guardianship ended.
    $suspended = agpGuardianOf($ward);
    agpSuspend($suspended);
    $former = agpGuardianOf($ward);
    Guardianship::query()->where('guardian_id', $former->id)->delete();
    $stranger = User::factory()->adult()->create();

    agpAsk($ward, $therapy)->assertOk()->assertJson(['sent' => true]);

    Notification::assertSentTo($payer, WardAskedGuardianToPayNotification::class);
    foreach ([$counsellorGuardian, $suspended, $former, $stranger] as $other) {
        Notification::assertNotSentTo($other, WardAskedGuardianToPayNotification::class);
    }
});

test('when no guardian could pay for it, nothing is sent and the ward is told plainly', function (Closure $setup) {
    $ward = agpWard();
    agpGuardianOf($ward);
    $payable = $setup($ward);

    agpAsk($ward, $payable)->assertUnprocessable()->assertJson(['message' => __('guardian.pay.ask.none_can_pay')]);

    Notification::assertNothingSent();
    expect(GuardianPaymentAsk::query()->count())->toBe(0);
})->with([
    'a 1:1 the ward\'s organisation\'s retainer covers' => [function (User $ward) {
        $therapy = agpTherapy($ward);
        agpRetainerFor($ward, $therapy);

        return $therapy;
    }],
    'a free therapy' => [fn (User $ward) => agpTherapy($ward, attributes: ['payment_type' => 'FREE'])],
    'a per-session therapy asked for as a whole' => [fn (User $ward) => agpTherapy($ward, 'PER_SESSION')],
    'an ended therapy' => [fn (User $ward) => agpTherapy($ward, attributes: ['status' => 'ENDED'])],
    'a session that is over' => [fn (User $ward) => agpSession(agpTherapy($ward, 'PER_SESSION'), ['start_time' => now()->subHours(3), 'end_time' => now()->subHours(2)])],
]);

test('already paid says so', function (?Closure $payer) {
    $ward = agpWard();
    $guardian = agpGuardianOf($ward);
    $therapy = agpTherapy($ward);
    Transaction::factory()->create([
        'user_id' => $ward->id, 'payer_id' => ($payer ? $payer($guardian) : $ward)->id, 'for_type' => Therapy::class, 'for_id' => $therapy->id,
        'status' => TransactionStatusEnum::success->value, 'amount' => 150, 'currency' => 'GHS',
    ]);

    agpAsk($ward, $therapy)->assertUnprocessable()->assertJson(['message' => __('guardian.pay.ask.already_paid')]);
    Notification::assertNothingSent();
})->with([
    'by the ward' => [null],
    'by their guardian' => [fn (User $guardian) => $guardian],
]);

test('another member\'s payment for the group doesn\'t count as the ward\'s', function () {
    $ward = agpWard();
    $guardian = agpGuardianOf($ward);
    $other = User::factory()->adult()->create();
    $group = agpGroup('PER_THERAPY', $ward, $other);
    Transaction::factory()->create([
        'user_id' => $other->id, 'payer_id' => $other->id, 'for_type' => GroupTherapy::class, 'for_id' => $group->id,
        'status' => TransactionStatusEnum::success->value, 'amount' => 100, 'currency' => 'GHS',
    ]);

    agpAsk($ward, $group)->assertOk()->assertJson(['sent' => true]);
    Notification::assertSentTo($guardian, WardAskedGuardianToPayNotification::class);
});

// --- who may ask ------------------------------------------------------------------------------------------------------

test('an adult, or a minor with no guardian to ask, can\'t ask', function (Closure $makeWard, int $status, string $message) {
    $ward = $makeWard();
    $therapy = agpTherapy($ward);

    // A lang key or the sentence itself (__() gives a sentence back as it is).
    agpAsk($ward, $therapy)->assertStatus($status)->assertJson(['message' => __($message)]);
    Notification::assertNothingSent();
    expect(GuardianPaymentAsk::query()->count())->toBe(0);
})->with([
    'an adult' => [fn () => User::factory()->adult()->create(), 422, 'guardian.pay.ask.no_guardian'],
    // A minor with no guardian that counts is paused in their therapy (SCRUM-288) -- the payment's own check says so.
    'a minor with no guardian' => [fn () => agpWard(), 403, GuardianRequiredException::PAUSED],
    'a minor whose only guardian is suspended' => [function () {
        $ward = agpWard();
        agpSuspend(agpGuardianOf($ward));

        return $ward;
    }, 403, GuardianRequiredException::PAUSED],
]);

test('a suspended ward can\'t ask', function () {
    $ward = agpWard();
    agpGuardianOf($ward);
    $therapy = agpTherapy($ward);
    agpSuspend($ward);

    agpAsk($ward, $therapy)->assertForbidden();
    Notification::assertNothingSent();
    // And the action itself leaves them with no guardian who could pay (the Guardian Hub lists nothing for them).
    expect(fn () => AskGuardiansToPayAction::new()->execute($ward->fresh(), $therapy))->toThrow(TransactionException::class, __('guardian.pay.ask.none_can_pay'));
});

test('a ward can\'t ask for someone else\'s place', function (Closure $make) {
    $ward = agpWard();
    agpGuardianOf($ward);
    $someone = agpWard();

    agpAsk($ward, $make($someone))->assertForbidden()->assertJson(['message' => __('guardian.pay.ask.not_yours')]);
    Notification::assertNothingSent();
})->with([
    'another person\'s therapy' => [fn (User $someone) => agpTherapy($someone)],
    'a group they aren\'t in' => [fn (User $someone) => agpGroup('PER_THERAPY', $someone)],
    'a session of a group they aren\'t in' => [fn (User $someone) => agpSession(agpGroup('PER_SESSION', $someone))],
]);

test('a place that doesn\'t exist is a 404, and a guest is refused', function () {
    $ward = agpWard();
    agpGuardianOf($ward);

    test()->actingAs($ward)->postJson(route('therapies.guardian_payment.ask', 999999))->assertNotFound();
    test()->actingAs($ward)->postJson(route('sessions.guardian_payment.ask', 999999))->assertNotFound();
    auth()->logout();
    test()->postJson(agpAskRoute(agpTherapy($ward)))->assertUnauthorized();
    Notification::assertNothingSent();
});

// --- once a day per ward and place --------------------------------------------------------------------------------------

test('asking again within a day says it was asked, without telling anyone again; after a day it asks again', function () {
    $ward = agpWard();
    $guardian = agpGuardianOf($ward);
    $therapy = agpTherapy($ward);

    agpAsk($ward, $therapy)->assertOk()->assertJson(['sent' => true]);
    $this->travel(23)->hours();
    agpAsk($ward, $therapy)->assertOk()->assertJson(['sent' => false, 'message' => __('guardian.pay.ask.already_asked')]);
    Notification::assertSentToTimes($guardian, WardAskedGuardianToPayNotification::class, 1);

    $this->travel(2)->hours();
    agpAsk($ward, $therapy)->assertOk()->assertJson(['sent' => true]);
    Notification::assertSentToTimes($guardian, WardAskedGuardianToPayNotification::class, 2);
    expect(GuardianPaymentAsk::query()->count())->toBe(1);
});

test('the limit is per place and per ward', function () {
    $ward = agpWard();
    $guardian = agpGuardianOf($ward);
    $sibling = agpWard(['firstName' => 'Agpsibling']);
    Guardianship::query()->create(['guardian_id' => $guardian->id, 'ward_id' => $sibling->id]);
    $group = agpGroup('PER_SESSION', $ward, $sibling);
    $first = agpSession($group);
    $second = agpSession($group, ['start_time' => now()->addDays(2), 'end_time' => now()->addDays(2)->addHour()]);

    agpAsk($ward, $first)->assertJson(['sent' => true]);
    agpAsk($ward, $second)->assertJson(['sent' => true]);
    agpAsk($sibling, $first)->assertJson(['sent' => true]);
    agpAsk($ward, $first)->assertJson(['sent' => false]);

    Notification::assertSentToTimes($guardian, WardAskedGuardianToPayNotification::class, 3);
});

test('a refused ask doesn\'t use up the day', function () {
    $ward = agpWard();
    $guardian = agpGuardianOf($ward);
    $therapy = agpTherapy($ward, attributes: ['payment_type' => 'FREE']);

    agpAsk($ward, $therapy)->assertUnprocessable();
    $therapy->update(['payment_type' => 'PAID']);

    agpAsk($ward, $therapy)->assertOk()->assertJson(['sent' => true]);
    Notification::assertSentTo($guardian, WardAskedGuardianToPayNotification::class);
});

// --- the "asked" state on the page --------------------------------------------------------------------------------------

test('the therapy page tells a minor with a guardian they can ask, and what they asked for today', function () {
    $ward = agpWard();
    agpGuardianOf($ward);
    $therapy = agpTherapy($ward);

    test()->actingAs($ward)->get(route('therapies.get', $therapy->id))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('guardianPayAsk', ['asked' => []]));

    agpAsk($ward, $therapy)->assertOk();

    test()->actingAs($ward)->get(route('therapies.get', $therapy->id))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('guardianPayAsk', ['asked' => ["therapy-{$therapy->id}"]]));

    $this->travel(25)->hours();
    test()->actingAs($ward)->get(route('therapies.get', $therapy->id))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('guardianPayAsk', ['asked' => []]));
});

test('the group page carries it for a minor member, with asked sessions', function () {
    $ward = agpWard();
    agpGuardianOf($ward);
    $group = agpGroup('PER_SESSION', $ward);
    $session = agpSession($group);

    agpAsk($ward, $session)->assertOk();

    test()->actingAs($ward)->get(route('group.therapies.get', $group->id))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('guardianPayAsk', ['asked' => ["session-{$session->id}"]]));
});

test('an adult client, and the therapy\'s counsellor, get no button', function () {
    $adult = User::factory()->adult()->create();
    $therapy = agpTherapy($adult);

    test()->actingAs($adult)->get(route('therapies.get', $therapy->id))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('guardianPayAsk', null));
    test()->actingAs($therapy->counsellor->user)->get(route('therapies.get', $therapy->id))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('guardianPayAsk', null));
});

test('who has a guardian to ask', function (Closure $makeViewer, bool $can) {
    $state = GetGuardianPaymentAskStateAction::new()->execute($makeViewer());

    expect($state !== null)->toBe($can);
})->with([
    'a minor with a guardian' => [function () {
        $ward = agpWard();
        agpGuardianOf($ward);

        return $ward;
    }, true],
    'an adult' => [fn () => User::factory()->adult()->create(), false],
    'a minor with no guardian' => [fn () => agpWard(), false],
    'a minor whose guardian is suspended' => [function () {
        $ward = agpWard();
        agpSuspend(agpGuardianOf($ward));

        return $ward;
    }, false],
    'a suspended minor with a guardian' => [function () {
        $ward = agpWard();
        agpGuardianOf($ward);
        agpSuspend($ward);

        return $ward;
    }, false],
    'nobody signed in' => [fn () => null, false],
]);

test('the home page\'s payment-required banner carries it too', function () {
    $ward = agpWard();
    agpGuardianOf($ward);
    $therapy = agpTherapy($ward);

    test()->actingAs($ward)->withSession(['paymentRequired' => true, 'paymentRequiredTherapyId' => $therapy->id, 'message' => 'Pay first.'])
        ->get(route('home'))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('paymentRequiredGuardianAsk', ['asked' => []]));
    session()->flush();
    test()->actingAs($ward)->get(route('home'))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('paymentRequiredGuardianAsk', null));
});

// --- the guardian's notice --------------------------------------------------------------------------------------------

test('the email names the ward but never the counsellor, and links to the ward\'s pay section', function () {
    $ward = agpWard();
    $guardian = agpGuardianOf($ward);
    $therapy = agpTherapy($ward);

    agpAsk($ward, $therapy)->assertOk();
    $mail = agpNoticeTo($guardian)->toMail($guardian);
    $text = $mail->subject.' '.implode(' ', $mail->introLines).' '.implode(' ', $mail->outroLines);

    expect($text)->toContain('Agpward Minor asked you to pay for their place: Therapy.')
        ->not->toContain('Agpcounsellor')->not->toContain('agp secret')
        ->and($mail->actionUrl)->toBe(route('guardian.wards').'#pay-for-'.$ward->id);
});

test('the centre entry shows what the pay card shows, and links to the hub', function (Closure $make, string $label) {
    $ward = agpWard();
    $guardian = agpGuardianOf($ward);
    $payable = $make($ward);

    agpAsk($ward, $payable)->assertOk();
    $entry = WardAskedGuardianToPayNotification::present(agpNoticeTo($guardian)->toArray($guardian));
    $text = $entry->title.' '.$entry->message;

    expect($entry->title)->toBe('Agpward Minor asked you to pay for their place')
        ->and($entry->message)->toContain(str_replace(':date', $payable instanceof Session ? $payable->start_time->format('j M Y') : '', $label))
        ->and($text)->not->toContain('agp secret group story')
        ->and(str_contains($text, 'Agpcounsellor'))->toBe(str_contains($label, 'Agpcounsellor'))
        ->and($entry->url)->toBe(route('guardian.wards').'#pay-for-'.$ward->id);
})->with([
    'a 1:1 names its counsellor in-app' => [fn (User $ward) => agpTherapy($ward), 'Therapy with Agpcounsellor Doctor'],
    'an anonymous 1:1 doesn\'t' => [fn (User $ward) => agpTherapy($ward, attributes: ['anonymous' => true]), 'Therapy.'],
    'a group is its name, as on the card (SCRUM-623)' => [fn (User $ward) => agpGroup('PER_THERAPY', $ward), 'agp secret group name'],
    'a group session: the group\'s name, its date and kind' => [fn (User $ward) => agpSession(agpGroup('PER_SESSION', $ward), ['type' => 'IN_PERSON']), 'agp secret group name, Group session on :date (in person)'],
    'an in-person session: its date and kind' => [fn (User $ward) => agpSession(agpGroup('PER_SESSION', $ward), ['type' => 'IN_PERSON']), 'Group session on :date (in person)'],
]);

test('once the guardianship stops counting, the notice no longer names the ward and isn\'t sent', function (Closure $end) {
    $ward = agpWard();
    $guardian = agpGuardianOf($ward);
    $therapy = agpTherapy($ward);
    agpAsk($ward, $therapy)->assertOk();
    $notice = agpNoticeTo($guardian);
    $data = $notice->toArray($guardian);

    $end($guardian, $ward);

    $entry = WardAskedGuardianToPayNotification::present($data);
    expect($entry->title)->toBe(__('guardian.pay.ask.center_title_former'))
        ->and($entry->title.' '.$entry->message)->not->toContain('Agpward')->not->toContain('Agpcounsellor')
        ->and($entry->url)->toBeNull()
        ->and($notice->shouldSend($guardian->fresh(), 'mail'))->toBeFalse()
        ->and($notice->shouldSend($guardian->fresh(), 'database'))->toBeFalse();
})->with([
    'the guardianship ended' => [fn (User $guardian, User $ward) => Guardianship::query()->where('guardian_id', $guardian->id)->delete()],
    'the ward turned 18' => [fn (User $guardian, User $ward) => $ward->update(['dob' => now()->subYears(18)->subDay()->toDateString()])],
    'the ward\'s account was deleted' => [fn (User $guardian, User $ward) => $ward->delete()],
]);

test('a real send stores only ids, and the guardian\'s centre lists it', function () {
    $ward = agpWard();
    $guardian = agpGuardianOf($ward, ['email_verified_at' => null]);
    $therapy = agpTherapy($ward);
    agpAsk($ward, $therapy)->assertOk();

    // The faked notice, sent for real (the facade is faked for the whole file).
    (new ChannelManager(app()))->sendNow($guardian, agpNoticeTo($guardian));

    $row = $guardian->notifications()->sole();
    expect($row->type)->toBe(WardAskedGuardianToPayNotification::class)
        ->and(json_encode($row->data))->not->toContain('Agpward')->not->toContain('Agpcounsellor');

    $item = test()->actingAs($guardian)->getJson(route('notifications.index'))->assertOk()->json('notifications.0');
    expect($item['title'])->toBe('Agpward Minor asked you to pay for their place')
        ->and($item['url'])->toBe(route('guardian.wards').'#pay-for-'.$ward->id);
});

// --- review follow-ups -------------------------------------------------------------------------------------------------

test('a place whose payments are simulated has nothing for a guardian to pay', function (Closure $setup) {
    $ward = agpWard();
    agpGuardianOf($ward);
    $therapy = $setup($ward);

    agpAsk($ward, $therapy)->assertUnprocessable()->assertJson(['message' => __('guardian.pay.ask.simulated')]);
    Notification::assertNothingSent();
    expect(GuardianPaymentAsk::query()->count())->toBe(0);
})->with([
    'the switch is on' => [function (User $ward) {
        config(['payments.simulated' => true]);

        return agpTherapy($ward);
    }],
    'the therapy started while it was on' => [fn (User $ward) => agpTherapy($ward, attributes: ['payments_simulated_at' => now()->subDay()])],
]);

test('a simulated place\'s ask is refused only once the place is known to be theirs', function () {
    config(['payments.simulated' => true]);
    $ward = agpWard();
    agpGuardianOf($ward);

    agpAsk($ward, agpTherapy(agpWard()))->assertForbidden()->assertJson(['message' => __('guardian.pay.ask.not_yours')]);
});

test('a ward may ask about at most five places a day, all together', function () {
    $ward = agpWard();
    $guardian = agpGuardianOf($ward);
    $group = agpGroup('PER_SESSION', $ward);
    $sessions = collect(range(1, 6))->map(fn (int $day) => agpSession($group, ['start_time' => now()->addDays($day), 'end_time' => now()->addDays($day)->addHour()]));

    $sessions->take(AskGuardiansToPayAction::ASKS_PER_DAY)->each(fn (Session $session) => agpAsk($ward, $session)->assertOk()->assertJson(['sent' => true]));
    agpAsk($ward, $sessions->last())->assertUnprocessable()->assertJson(['message' => __('guardian.pay.ask.too_many')]);
    // Pressing again on one already asked for still says so (not the limit).
    agpAsk($ward, $sessions->first())->assertOk()->assertJson(['sent' => false]);

    Notification::assertSentToTimes($guardian, WardAskedGuardianToPayNotification::class, AskGuardiansToPayAction::ASKS_PER_DAY);
    expect(GuardianPaymentAsk::query()->count())->toBe(AskGuardiansToPayAction::ASKS_PER_DAY);

    $this->travel(25)->hours();
    agpAsk($ward, $sessions->last())->assertOk()->assertJson(['sent' => true]);
});

test('if telling the guardians fails on a first ask, the place isn\'t marked and they can ask again at once', function () {
    $ward = agpWard();
    $guardian = agpGuardianOf($ward);
    $therapy = agpTherapy($ward);

    Notification::shouldReceive('send')->once()->andThrow(new RuntimeException('agp boom'));
    agpAsk($ward, $therapy)->assertStatus(500);
    expect(GuardianPaymentAsk::query()->count())->toBe(0);

    Notification::fake();
    agpAsk($ward, $therapy)->assertOk()->assertJson(['sent' => true]);
    Notification::assertSentTo($guardian, WardAskedGuardianToPayNotification::class);
});

test('if telling the guardians fails on a later ask, the earlier time is put back', function () {
    $ward = agpWard();
    agpGuardianOf($ward);
    $therapy = agpTherapy($ward);
    agpAsk($ward, $therapy)->assertOk()->assertJson(['sent' => true]);
    $first = GuardianPaymentAsk::query()->sole()->asked_at->toDateTimeString();

    $this->travel(25)->hours();
    Notification::shouldReceive('send')->once()->andThrow(new RuntimeException('agp boom'));
    agpAsk($ward, $therapy)->assertStatus(500);

    expect(GuardianPaymentAsk::query()->sole()->asked_at->toDateTimeString())->toBe($first);
});

test('an email rendered after the guardianship ended names nobody and links nowhere', function () {
    $ward = agpWard();
    $guardian = agpGuardianOf($ward);
    agpAsk($ward, agpTherapy($ward))->assertOk();
    $notice = agpNoticeTo($guardian);
    Guardianship::query()->where('guardian_id', $guardian->id)->delete();

    $mail = $notice->toMail($guardian->fresh());
    $text = $mail->subject.' '.implode(' ', $mail->introLines).' '.implode(' ', $mail->outroLines);

    expect($mail->subject)->toBe(__('guardian.pay.ask.center_title_former'))
        ->and($text)->not->toContain('Agpward')->not->toContain('Agpcounsellor')
        ->and($mail->actionUrl)->toBeNull();
});

test('a closed account\'s asks go with it', function () {
    $ward = agpWard();
    agpGuardianOf($ward);
    agpAsk($ward, agpTherapy($ward))->assertOk();
    $ward->delete();
    $ward->forceFill(['deleted_at' => now()->subDays(config('user.closed_account_retention_days') + 1)])->saveQuietly();

    AnonymiseClosedAccountAction::new()->execute($ward->fresh());

    expect(GuardianPaymentAsk::query()->where('ward_id', $ward->id)->exists())->toBeFalse();
});

test('asks are pruned a week after the last one, daily on one server', function () {
    $ward = agpWard();
    $old = GuardianPaymentAsk::query()->create(['ward_id' => $ward->id, 'payable_type' => 'therapy', 'payable_id' => 1, 'asked_at' => now()->subDays(8)]);
    $recent = GuardianPaymentAsk::query()->create(['ward_id' => $ward->id, 'payable_type' => 'therapy', 'payable_id' => 2, 'asked_at' => now()->subDays(6)]);

    expect(PruneGuardianPaymentAsksAction::new()->execute())->toBe(1)
        ->and(GuardianPaymentAsk::query()->find($old->id))->toBeNull()
        ->and(GuardianPaymentAsk::query()->find($recent->id))->not->toBeNull();

    $event = collect(app(Schedule::class)->events())->first(fn ($event) => $event->description === 'prune-guardian-payment-asks');
    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('40 3 * * *')
        ->and($event->onOneServer)->toBeTrue()
        ->and($event->withoutOverlapping)->toBeTrue();
});
