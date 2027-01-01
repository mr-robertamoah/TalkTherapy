<?php

use App\Actions\Session\EnsureCanUpdateSessionStatusAction;
use App\Actions\Session\EnsureConfirmedByAnotherPersonAction;
use App\Actions\Transaction\ChargeOrganizationForModelAction;
use App\Actions\Transaction\InitiatePaystackChargeAction;
use App\DTOs\TransactionDTO;
use App\Enums\CounsellorGroupTherapyStateEnum;
use App\Enums\OrganizationCounsellorCompensationTypeEnum;
use App\Enums\OrganizationCounsellorStatusEnum;
use App\Enums\SessionStatusEnum;
use App\Enums\TherapyStatusEnum;
use App\Exceptions\TransactionException;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\Organization;
use App\Models\OrganizationCounsellor;
use App\Models\OrganizationCounsellorCompensation;
use App\Models\OrganizationPaymentInstrument;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use App\Notifications\SessionCreatedNotification;
use App\Support\SessionNotice;
use App\Support\TherapyPrice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

// SCRUM-605: only those who can see a paid session change its status (the user's decision, 2027-01-01) -- its
// counsellors, and members who paid for it or are covered; an unpaid member gets the refusal they get for any session
// they can't see. Starting a payment reads the price under the lock a price change takes (or re-checks it there), and
// a notification asks the payment gate once per recipient.

/** @return array{group: GroupTherapy, counsellor: Counsellor, unpaid: User, paid: User} */
function pssGroup(): array
{
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
    $group = GroupTherapy::factory()->create([
        'addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id, 'status' => TherapyStatusEnum::in_session->value,
        'public' => false, 'payment_type' => 'PAID', 'session_type' => 'PERIODIC', 'max_sessions' => 5,
        'payment_data' => ['per' => 'PER_SESSION', 'amount' => 50, 'currency' => 'GHS', 'strictPaymentGate' => true, 'allowFreeHistoricalAccess' => false],
    ]);
    $group->counsellors()->attach($counsellor->id, ['state' => CounsellorGroupTherapyStateEnum::active->value, 'role' => 'NORMAL']);
    $unpaid = User::factory()->adult()->create();
    $paid = User::factory()->adult()->create();
    foreach ([$unpaid, $paid] as $member) {
        $group->users()->attach($member->id, ['anonymous' => false, 'was_minor_at_join' => false, 'created_at' => now()->subMonth()]);
    }

    return compact('group', 'counsellor', 'unpaid', 'paid');
}

// A session of the group, $paid's payment for it recorded (a PAID session only).
function pssSession(array $f, string $status, int $startMinutes, int $endMinutes, string $paymentType = 'PAID', array $attributes = []): Session
{
    $session = Session::factory()->create([
        'for_type' => GroupTherapy::class, 'for_id' => $f['group']->id, 'addedby_type' => Counsellor::class, 'addedby_id' => $f['counsellor']->id,
        'status' => $status, 'payment_type' => $paymentType, 'type' => 'ONLINE',
        'start_time' => now()->addMinutes($startMinutes), 'end_time' => now()->addMinutes($endMinutes),
        ...$attributes,
    ]);

    if ($paymentType === 'PAID') {
        Transaction::factory()->create(['for_type' => Session::class, 'for_id' => $session->id, 'user_id' => $f['paid']->id, 'status' => 'SUCCESS', 'amount' => 5000, 'currency' => 'GHS']);
    }

    return $session;
}

function pssPost($test, User $user, string $route, Session $session)
{
    return $test->actingAs($user)->postJson(route($route, $session->id));
}

test('an unpaid member can neither start, abandon nor end a paid session they cannot see -- and gets the usual refusal', function () {
    $f = pssGroup();
    $pending = pssSession($f, SessionStatusEnum::pending->value, -5, 55);
    $running = pssSession($f, SessionStatusEnum::in_session->value, -5, 55);
    $over = pssSession($f, SessionStatusEnum::in_session->value, -65, -5);

    foreach ([['api.sessions.in_session', $pending], ['api.sessions.abandon', $running], ['api.sessions.end', $over]] as [$route, $session]) {
        pssPost($this, $f['unpaid'], $route, $session)
            ->assertStatus(422)
            ->assertJsonPath('message', EnsureCanUpdateSessionStatusAction::NOT_ALLOWED);
    }

    expect($pending->fresh()->status)->toBe(SessionStatusEnum::pending->value)
        ->and($running->fresh()->status)->toBe(SessionStatusEnum::in_session->value)
        ->and($over->fresh()->status)->toBe(SessionStatusEnum::in_session->value);
});

test('a member who paid for the session, and its counsellor, can change its status', function () {
    $f = pssGroup();
    $pending = pssSession($f, SessionStatusEnum::pending->value, -5, 55);
    $running = pssSession($f, SessionStatusEnum::in_session->value, -5, 55);

    pssPost($this, $f['paid'], 'api.sessions.in_session', $pending)->assertOk();
    expect($pending->fresh()->status)->toBe(SessionStatusEnum::in_session_confirmation->value);

    pssPost($this, $f['counsellor']->user, 'api.sessions.abandon', $running)->assertOk();
    expect($running->fresh()->status)->toBe(SessionStatusEnum::abandoned->value);
});

test('an unpaid member cannot confirm the counsellor\'s end, and is not offered to -- a member who paid can', function () {
    $f = pssGroup();
    $session = pssSession($f, SessionStatusEnum::in_session->value, -65, -5);
    pssPost($this, $f['counsellor']->user, 'api.sessions.end', $session)->assertOk();
    $session = $session->fresh();
    expect($session->status)->toBe(SessionStatusEnum::held_confirmation->value);

    expect(EnsureConfirmedByAnotherPersonAction::mayConfirm($session, $f['unpaid']))->toBeFalse()
        ->and(EnsureConfirmedByAnotherPersonAction::mayConfirm($session, $f['paid']))->toBeTrue();

    pssPost($this, $f['unpaid'], 'api.sessions.end', $session)->assertStatus(422);
    expect($session->fresh()->status)->toBe(SessionStatusEnum::held_confirmation->value);

    pssPost($this, $f['paid'], 'api.sessions.end', $session)->assertOk();
    expect($session->fresh()->status)->toBe(SessionStatusEnum::held->value);
});

test('an unpaid member can change the status of a FREE session of a paid group -- they can see it', function () {
    $f = pssGroup();
    $free = pssSession($f, SessionStatusEnum::pending->value, -5, 55, paymentType: 'FREE');

    pssPost($this, $f['unpaid'], 'api.sessions.in_session', $free)->assertOk();
    expect($free->fresh()->status)->toBe(SessionStatusEnum::in_session_confirmation->value);
});

test('an unpaid client cannot mark their own gated paid session failed; its counsellor can', function () {
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
    $client = User::factory()->adult()->create();
    $therapy = Therapy::factory()->create([
        'addedby_type' => User::class, 'addedby_id' => $client->id, 'counsellor_id' => $counsellor->id,
        'status' => TherapyStatusEnum::in_session->value, 'payment_type' => 'PAID',
        'payment_data' => ['per' => 'PER_SESSION', 'amount' => 50, 'currency' => 'GHS', 'strictPaymentGate' => true],
    ]);
    $session = Session::factory()->create([
        'for_type' => Therapy::class, 'for_id' => $therapy->id, 'addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id,
        'status' => SessionStatusEnum::pending->value, 'payment_type' => 'PAID', 'type' => 'ONLINE',
        'start_time' => now()->subMinutes(65), 'end_time' => now()->subMinutes(5),
    ]);

    pssPost($this, $client, 'api.sessions.fail', $session)
        ->assertStatus(422)
        ->assertJsonPath('message', EnsureCanUpdateSessionStatusAction::NOT_ALLOWED);
    expect($session->fresh()->status)->toBe(SessionStatusEnum::pending->value);

    pssPost($this, $counsellor->user, 'api.sessions.fail', $session)->assertOk();
    expect($session->fresh()->status)->toBe(SessionStatusEnum::failed->value);
});

// Starting a payment.

function pssPaidTherapy(int $amount = 100): array
{
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
    $client = User::factory()->adult()->create();
    $therapy = Therapy::factory()->create([
        'addedby_type' => User::class, 'addedby_id' => $client->id, 'counsellor_id' => $counsellor->id,
        'status' => TherapyStatusEnum::in_session->value, 'payment_type' => 'PAID',
        'payment_data' => ['per' => 'PER_THERAPY', 'amount' => $amount, 'currency' => 'GHS'],
    ]);

    return [$therapy, $client, $counsellor];
}

function pssSetAmount(Therapy $therapy, int $amount): void
{
    DB::table('therapies')->where('id', $therapy->id)->update(['payment_data' => json_encode([...$therapy->payment_data, 'amount' => $amount])]);
}

function pssInitiate(Therapy|Session $for, User $client): array
{
    return InitiatePaystackChargeAction::new()->execute(TransactionDTO::new()->fromArray([
        'user' => $client, 'for' => $for, 'callbackUrl' => 'https://example.test/callback',
    ]));
}

function pssFakeInitialize(?Closure $during = null): void
{
    Http::fake(['*/transaction/initialize' => function () use ($during) {
        if ($during) {
            $during();
        }

        return Http::response(['status' => true, 'message' => 'ok', 'data' => [
            'authorization_url' => 'https://checkout.paystack.com/pss', 'access_code' => 'pss', 'reference' => 'pss_'.uniqid(),
        ]], 200);
    }]);
}

test('a payment started at the price as it stands is recorded, and then locks the price', function () {
    [$therapy, $client] = pssPaidTherapy(100);
    pssFakeInitialize();

    $result = pssInitiate($therapy, $client);

    expect($result['transaction']->amount)->toBe(10000)
        ->and($result['transaction']->status)->toBe('PENDING')
        ->and(TherapyPrice::hasCompletedPayment($therapy->fresh()))->toBeTrue();
});

test('a price change landing while a payment starts is caught when the payment is recorded -- nothing is recorded', function () {
    [$therapy, $client] = pssPaidTherapy(100);
    // The change commits while the provider is being asked (after the price was read, before anything was recorded).
    pssFakeInitialize(fn () => pssSetAmount($therapy, 150));

    expect(fn () => pssInitiate($therapy, $client))
        ->toThrow(TransactionException::class, __('payments.errors.price_changed'));

    expect(Transaction::query()->count())->toBe(0);
});

test('a change of how it is paid for (per), at the same amount, is caught too', function () {
    [$therapy, $client] = pssPaidTherapy(100);
    pssFakeInitialize(fn () => DB::table('therapies')->where('id', $therapy->id)
        ->update(['payment_data' => json_encode([...$therapy->payment_data, 'per' => 'PER_SESSION'])]));

    expect(fn () => pssInitiate($therapy, $client))
        ->toThrow(TransactionException::class, __('payments.errors.price_changed'));
    expect(Transaction::query()->count())->toBe(0);
});

test('a session switched from online to in person while its checkout starts is caught (its price is the in-person one)', function () {
    [$therapy, $client, $counsellor] = pssPaidTherapy(100);
    DB::table('therapies')->where('id', $therapy->id)
        ->update(['payment_data' => json_encode(['per' => 'PER_SESSION', 'amount' => 100, 'inPersonAmount' => 150, 'currency' => 'GHS'])]);
    $session = Session::factory()->create([
        'for_type' => Therapy::class, 'for_id' => $therapy->id, 'addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id,
        'payment_type' => 'PAID', 'type' => 'ONLINE', 'status' => SessionStatusEnum::pending->value,
        'start_time' => now()->addDay(), 'end_time' => now()->addDay()->addHour(),
    ]);
    pssFakeInitialize(fn () => DB::table('sessions')->where('id', $session->id)->update(['type' => 'IN_PERSON']));

    expect(fn () => pssInitiate(Session::find($session->id), $client))
        ->toThrow(TransactionException::class, __('payments.errors.price_changed'));
    expect(Transaction::query()->count())->toBe(0);
});

test('the price lock re-reads the price onto the model it is given, for a session too', function () {
    [$therapy] = pssPaidTherapy(100);
    $session = Session::factory()->create(['for_type' => Therapy::class, 'for_id' => $therapy->id, 'payment_type' => 'PAID']);
    $session->setRelation('for', $therapy);
    pssSetAmount($therapy, 120);

    DB::table('sessions')->where('id', $session->id)->update(['payment_type' => 'FREE', 'type' => 'IN_PERSON']);

    DB::transaction(fn () => TherapyPrice::lockForPayment($session));

    expect(data_get($therapy->payment_data, 'amount'))->toBe(120)
        ->and($therapy->isDirty('payment_data'))->toBeFalse()
        ->and($session->payment_type)->toBe('FREE')
        ->and($session->type)->toBe('IN_PERSON')
        ->and($session->isDirty())->toBeFalse();
});

test('an organisation is charged the price as it stands when the charge is recorded, not as first read', function () {
    [$therapy, $client, $counsellor] = pssPaidTherapy(100);
    $organization = Organization::factory()->create();
    OrganizationPaymentInstrument::factory()->create(['organization_id' => $organization->id]);
    $affiliation = OrganizationCounsellor::factory()->create([
        'organization_id' => $organization->id, 'counsellor_id' => $counsellor->id, 'status' => OrganizationCounsellorStatusEnum::active->value,
    ]);
    OrganizationCounsellorCompensation::factory()->create([
        'organization_counsellor_id' => $affiliation->id, 'type' => OrganizationCounsellorCompensationTypeEnum::fixed->value, 'amount' => 5000, 'currency' => 'GHS',
    ]);
    config(['settings.platform_fee_percentage' => 10]);
    Http::fake(['*/transaction/charge_authorization' => Http::response(['status' => true, 'data' => ['status' => 'success', 'amount' => 7000, 'currency' => 'GHS', 'gateway_response' => 'Approved']], 200)]);

    // The model in hand still says 100; the price is 200 by the time the charge is worked out.
    pssSetAmount($therapy, 200);

    $transaction = ChargeOrganizationForModelAction::new()->execute(TransactionDTO::new()->fromArray([
        'user' => $client, 'for' => $therapy, 'organization' => $organization,
    ]));

    // 5000 fixed share + 10% of the listed 20000.
    expect($transaction->amount)->toBe(7000);
});

test('an organisation charge re-checks the payment type and per under the lock', function () {
    [$therapy, $client, $counsellor] = pssPaidTherapy(100);
    $organization = Organization::factory()->create();
    OrganizationPaymentInstrument::factory()->create(['organization_id' => $organization->id]);
    $affiliation = OrganizationCounsellor::factory()->create([
        'organization_id' => $organization->id, 'counsellor_id' => $counsellor->id, 'status' => OrganizationCounsellorStatusEnum::active->value,
    ]);
    OrganizationCounsellorCompensation::factory()->create([
        'organization_counsellor_id' => $affiliation->id, 'type' => OrganizationCounsellorCompensationTypeEnum::fixed->value, 'amount' => 5000, 'currency' => 'GHS',
    ]);
    Http::fake();

    // The model in hand says per therapy; by the time the charge is recorded it is paid per session.
    DB::table('therapies')->where('id', $therapy->id)->update(['payment_data' => json_encode([...$therapy->payment_data, 'per' => 'PER_SESSION'])]);

    expect(fn () => ChargeOrganizationForModelAction::new()->execute(TransactionDTO::new()->fromArray([
        'user' => $client, 'for' => $therapy, 'organization' => $organization,
    ])))->toThrow(TransactionException::class, 'This therapy is paid for per session, not as a whole.');

    expect(Transaction::query()->count())->toBe(0);
    Http::assertNothingSent();
});

test('a paid-for session can\'t switch between in person and online when that changes its price; it can when it doesn\'t', function (array $prices, int $status) {
    [$therapy, $client, $counsellor] = pssPaidTherapy(100);
    $therapy->forceFill(['allow_in_person' => true, 'payment_data' => ['per' => 'PER_SESSION', 'currency' => 'GHS', ...$prices]])->save();
    $session = Session::factory()->create([
        'for_type' => Therapy::class, 'for_id' => $therapy->id, 'addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id,
        'payment_type' => 'PAID', 'type' => 'IN_PERSON', 'status' => SessionStatusEnum::pending->value, 'landmark' => 'Accra Mall',
        'latitude' => 5.62, 'longitude' => -0.17, 'start_time' => now()->addDay(), 'end_time' => now()->addDay()->addHour(),
    ]);
    Transaction::factory()->create(['for_type' => Session::class, 'for_id' => $session->id, 'user_id' => $client->id, 'status' => 'PENDING', 'amount' => 15000, 'currency' => 'GHS']);

    $response = $this->actingAs($counsellor->user)->patchJson(route('api.sessions.update', ['sessionId' => $session->id]), ['type' => 'ONLINE'])
        ->assertStatus($status);

    if ($status === 422) {
        $response->assertJsonPath('message', __('sessions.type_locked'));
        expect($session->fresh()->type)->toBe('IN_PERSON');
    } else {
        expect($session->fresh()->type)->toBe('ONLINE');
    }
})->with([
    'priced differently in person' => [['amount' => 100, 'inPersonAmount' => 150], 422],
    'one price for both' => [['amount' => 100], 200],
]);

// Notifications ask the gate once per recipient.

test('a session notification asks the payment gate once per recipient, across its channels', function () {
    $f = pssGroup();
    $f['unpaid']->forceFill(['email_verified_at' => now()])->save();
    $session = pssSession($f, SessionStatusEnum::pending->value, 60, 120);

    // Queries of the payments table: what the gate reads.
    $gateQueries = function (Closure $run): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $run();
        $count = collect(DB::getQueryLog())->filter(fn (array $query) => str_contains($query['query'], '"transactions"'))->count();
        DB::disableQueryLog();

        return $count;
    };

    $once = $gateQueries(fn () => SessionNotice::hidesNameFrom(Session::find($session->id), $f['unpaid']));
    // Three channels for this recipient -- database, broadcast, mail -- two of which name the session.
    $sent = $gateQueries(fn () => Notification::sendNow($f['unpaid'], new SessionCreatedNotification(Session::find($session->id))));

    expect($once)->toBeGreaterThan(0)
        ->and($sent)->toBe($once);

    // And the answer is still the recipient's own: the unpaid member's stored notice never names the session.
    $stored = $f['unpaid']->notifications()->latest('id')->first();
    expect(json_encode($stored?->data))->not->toContain($session->name);
});
