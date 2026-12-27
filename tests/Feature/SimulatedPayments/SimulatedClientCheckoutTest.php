<?php

use App\Actions\GroupTherapy\CreateGroupTherapyAction;
use App\Actions\PaymentHistory\GetPaymentReceiptAction;
use App\Actions\Therapy\CreateTherapyAction;
use App\Actions\Transaction\EnsureStrictPaymentGateSatisfiedAction;
use App\Actions\Transaction\RequestRefundAction;
use App\DTOs\CreateTherapyDTO;
use App\DTOs\GroupTherapyDTO;
use App\Enums\CounsellorGroupTherapyStateEnum;
use App\Enums\OrganizationCounsellorCompensationTypeEnum;
use App\Enums\TherapyPaymentTypeEnum;
use App\Enums\TherapyPerPaymentEnum;
use App\Enums\TherapySessionTypeEnum;
use App\Enums\TherapyStatusEnum;
use App\Enums\TransactionStatusEnum;
use App\Exceptions\PaymentRequiredException;
use App\Http\Resources\GroupTherapyResource;
use App\Http\Resources\TherapyResource;
use App\Jobs\ProcessPaystackWebhookJob;
use App\Models\Counsellor;
use App\Models\CounsellorEarning;
use App\Models\GroupTherapy;
use App\Models\Organization;
use App\Models\OrganizationCounsellor;
use App\Models\OrganizationCounsellorCompensation;
use App\Models\OrganizationEarning;
use App\Models\PaymentAccessGrant;
use App\Models\Refund;
use App\Models\Request as RefundRequest;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Paystack\SimulatedPaystackClient;
use App\Support\SimulatedPayments;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

// SCRUM-564 (SCRUM-561 M2): a client's checkout while payments are simulated -- a 1:1 therapy paid as a whole or per
// session, and a group place. No Paystack call at all; the simulated client's "checkout" is our own callback, whose
// verify records the success through RecordTransactionStatusAction, so access, earnings and the platform fee come out
// exactly as for a real payment, all marked simulated. Helpers are file-local and scc-prefixed (--parallel).

function sccSwitch(bool $on): void
{
    config(['payments.simulated' => $on, 'services.paystack.secret_key' => 'sk_test_scc', 'services.paystack.public_key' => 'pk_test_scc']);
}

function sccCounsellor(): Counsellor
{
    return Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
}

function sccTherapy(string $per, array $overrides = []): Therapy
{
    return Therapy::factory()->create(array_merge([
        'addedby_type' => User::class,
        'addedby_id' => User::factory()->adult(),
        'counsellor_id' => sccCounsellor()->id,
        'session_type' => TherapySessionTypeEnum::once->value,
        'status' => TherapyStatusEnum::in_session->value,
        'payment_type' => TherapyPaymentTypeEnum::paid->value,
        'payment_data' => ['per' => $per, 'amount' => 150, 'currency' => 'GHS', 'strictPaymentGate' => true],
    ], $overrides));
}

function sccSession(Therapy $therapy): Session
{
    return Session::factory()->create([
        'for_id' => $therapy->id,
        'for_type' => Therapy::class,
        'payment_type' => TherapyPaymentTypeEnum::paid->value,
    ]);
}

function sccGroup(array $overrides = []): GroupTherapy
{
    $group = GroupTherapy::factory()->create(array_merge([
        'payment_type' => TherapyPaymentTypeEnum::paid->value,
        'payment_data' => ['per' => 'PER_THERAPY', 'amount' => 100, 'currency' => 'GHS', 'shareEqually' => true, 'strictPaymentGate' => true],
        'public' => true,
    ], $overrides));
    $group->counsellors()->attach(sccCounsellor()->id, ['state' => CounsellorGroupTherapyStateEnum::active->value, 'role' => 'NORMAL']);

    return $group;
}

function sccMember(GroupTherapy $group): User
{
    $member = User::factory()->adult()->create();
    $group->users()->attach($member->id, ['anonymous' => false]);

    return $member;
}

// Starts the checkout through the real route, then follows the "authorization URL" as the browser would. Returns the
// transaction it made.
function sccCheckout(User $payer, string $route, array $parameters): Transaction
{
    $authorizationUrl = test()->actingAs($payer)->postJson(route($route, $parameters))
        ->assertOk()
        ->json('authorizationUrl');

    expect($authorizationUrl)->toStartWith(route('transactions.callback').'?');

    test()->actingAs($payer)->get($authorizationUrl)->assertRedirect()->assertSessionHasNoErrors();

    return Transaction::query()->where('user_id', $payer->id)->latest('id')->firstOrFail();
}

// What a simulated success must have made: a simulated, successful transaction with a simulated reference, each
// earning (and organisation earning) simulated too, and access through the payment gate as a real payment gives.
function sccExpectSimulatedSuccess(Transaction $transaction, User $payer, Therapy|GroupTherapy $therapy, ?Session $session = null): void
{
    $transaction->refresh();

    expect($transaction->is_simulated)->toBeTrue()
        ->and($transaction->status)->toBe(TransactionStatusEnum::success->value)
        ->and(SimulatedPayments::isSimulatedIdentifier($transaction->reference))->toBeTrue()
        ->and($transaction->statusHistories()->pluck('message')->all())
        ->toContain('Simulated charge initiated: nothing to pay.', SimulatedPaystackClient::GATEWAY_RESPONSE);

    $earnings = CounsellorEarning::query()->where('transaction_id', $transaction->id)->get();
    expect($earnings)->not->toBeEmpty()
        ->and($earnings->every(fn (CounsellorEarning $earning) => $earning->is_simulated))->toBeTrue()
        ->and($earnings->sum('gross_amount'))->toBe($transaction->amount);

    EnsureStrictPaymentGateSatisfiedAction::new()->execute($therapy, $payer, $session);

    expect(PaymentAccessGrant::query()->where('user_id', $payer->id)->where('transaction_id', $transaction->id)->exists())->toBeTrue();
}

test('a PER_THERAPY payment with the switch on makes no Paystack call and unlocks the therapy as a real one would', function () {
    Http::fake();
    sccSwitch(true);
    $therapy = sccTherapy(TherapyPerPaymentEnum::therapy->value);

    expect(fn () => EnsureStrictPaymentGateSatisfiedAction::new()->execute($therapy, $therapy->addedby))->toThrow(PaymentRequiredException::class);

    $transaction = sccCheckout($therapy->addedby, 'transactions.initiate.therapy', ['therapyId' => $therapy->id]);

    Http::assertNothingSent();
    expect($transaction->amount)->toBe(15000)->and($transaction->currency)->toBe('GHS');
    sccExpectSimulatedSuccess($transaction, $therapy->addedby, $therapy);
});

test('a PER_SESSION payment with the switch on makes no Paystack call and unlocks that session', function () {
    Http::fake();
    sccSwitch(true);
    $therapy = sccTherapy(TherapyPerPaymentEnum::session->value);
    $session = sccSession($therapy);

    $transaction = sccCheckout($therapy->addedby, 'transactions.initiate.session', ['sessionId' => $session->id]);

    Http::assertNothingSent();
    expect($transaction->for_type)->toBe(Session::class)->and($transaction->for_id)->toBe($session->id);
    sccExpectSimulatedSuccess($transaction, $therapy->addedby, $therapy, $session);
});

test('a group place with the switch on makes no Paystack call and unlocks the group for that member only', function () {
    Http::fake();
    sccSwitch(true);
    $group = sccGroup();
    $member = sccMember($group);
    $other = sccMember($group);

    $transaction = sccCheckout($member, 'transactions.initiate.group_therapy', ['groupTherapyId' => $group->id]);

    Http::assertNothingSent();
    sccExpectSimulatedSuccess($transaction, $member, $group);
    expect(fn () => EnsureStrictPaymentGateSatisfiedAction::new()->execute($group, $other))->toThrow(PaymentRequiredException::class);
});

test('the earnings and the organisation\'s revenue share from a simulated payment are simulated too, at the usual amounts', function () {
    Http::fake();
    sccSwitch(true);
    config(['settings.platform_fee_percentage' => 10, 'payments.organization_revenue_share.enabled' => true]);
    $therapy = sccTherapy(TherapyPerPaymentEnum::therapy->value);
    $provider = Organization::factory()->create(['is_provider' => true, 'is_consumer' => false, 'verified_at' => now()->subMonth()]);
    OrganizationCounsellorCompensation::factory()->create([
        'organization_counsellor_id' => OrganizationCounsellor::query()->create([
            'organization_id' => $provider->id, 'counsellor_id' => $therapy->counsellor_id, 'status' => 'ACTIVE', 'source' => 'INVITED',
        ])->id,
        'type' => OrganizationCounsellorCompensationTypeEnum::free->value,
        'revenue_share_bps' => 2000,
        'effective_from' => now()->subWeek(),
    ]);

    $transaction = sccCheckout($therapy->addedby, 'transactions.initiate.therapy', ['therapyId' => $therapy->id]);

    Http::assertNothingSent();
    $earning = CounsellorEarning::query()->where('transaction_id', $transaction->id)->sole();
    $share = OrganizationEarning::query()->where('counsellor_earning_id', $earning->id)->sole();
    expect($earning->is_simulated)->toBeTrue()
        ->and($share->is_simulated)->toBeTrue()
        ->and($earning->fee_amount)->toBe(1500)
        ->and($share->amount)->toBeGreaterThan(0)
        ->and($earning->fee_amount + $earning->organization_share_amount + $earning->net_amount)->toBe($transaction->amount);
});

test('therapies and groups made while the switch is on are marked, and those made while it is off are not', function () {
    $client = User::factory()->adult()->create();
    $make = fn () => [
        CreateTherapyAction::new()->execute(CreateTherapyDTO::new()->fromArray([
            'user' => $client, 'name' => 'scc', 'backgroundStory' => 'scc story', 'maxSessions' => 3, 'paymentType' => 'PAID', 'per' => 'PER_SESSION', 'amount' => 150,
            'currency' => 'GHS', 'sessionType' => TherapySessionTypeEnum::once->value, 'public' => false, 'anonymous' => false,
            'allowInPerson' => false,
        ])),
        CreateGroupTherapyAction::new()->execute(GroupTherapyDTO::new()->fromArray([
            'user' => $client, 'name' => 'scc group', 'paymentType' => 'PAID', 'per' => 'PER_THERAPY', 'amount' => 100,
            'currency' => 'GHS', 'sessionType' => TherapySessionTypeEnum::once->value, 'public' => true, 'anonymous' => false,
            'allowInPerson' => false, 'allowAnyone' => true, 'shareEqually' => true,
        ])),
    ];

    sccSwitch(true);
    [$therapyOn, $groupOn] = $make();
    sccSwitch(false);
    [$therapyOff, $groupOff] = $make();

    expect($therapyOn->payments_simulated_at)->not->toBeNull()
        ->and($groupOn->payments_simulated_at)->not->toBeNull()
        ->and($therapyOff->payments_simulated_at)->toBeNull()
        ->and($groupOff->payments_simulated_at)->toBeNull()
        ->and(SimulatedPayments::appliesTo($therapyOn))->toBeTrue()
        ->and(SimulatedPayments::appliesTo($therapyOff))->toBeFalse();
});

test('after the switch goes off, a therapy started while it was on stays free: a new session is still simulated', function () {
    Http::fake();
    $therapy = sccTherapy(TherapyPerPaymentEnum::session->value, ['payments_simulated_at' => now()->subDay()]);
    sccSwitch(false);
    $session = sccSession($therapy); // a session made after the flip

    $transaction = sccCheckout($therapy->addedby, 'transactions.initiate.session', ['sessionId' => $session->id]);

    Http::assertNothingSent();
    sccExpectSimulatedSuccess($transaction, $therapy->addedby, $therapy, $session);
});

test('after the switch goes off, a group started while it was on stays free for a member who joins later', function () {
    Http::fake();
    $group = sccGroup(['payments_simulated_at' => now()->subDay()]);
    sccSwitch(false);
    $newcomer = sccMember($group);

    $transaction = sccCheckout($newcomer, 'transactions.initiate.group_therapy', ['groupTherapyId' => $group->id]);

    Http::assertNothingSent();
    sccExpectSimulatedSuccess($transaction, $newcomer, $group);
});

test('with the switch off, a therapy that was never simulated is charged through Paystack as before', function () {
    sccSwitch(false);
    Http::fake([
        '*/transaction/initialize' => Http::response(['status' => true, 'data' => [
            'authorization_url' => 'https://checkout.paystack.com/scc_real', 'access_code' => 'scc_real', 'reference' => 'scc_real',
        ]]),
        '*/transaction/verify/*' => Http::response(['status' => true, 'data' => [
            'status' => 'success', 'amount' => 15000, 'currency' => 'GHS', 'gateway_response' => 'Successful',
        ]]),
    ]);
    $therapy = sccTherapy(TherapyPerPaymentEnum::therapy->value);

    $this->actingAs($therapy->addedby)
        ->postJson(route('transactions.initiate.therapy', ['therapyId' => $therapy->id]))
        ->assertOk()
        ->assertJsonPath('authorizationUrl', 'https://checkout.paystack.com/scc_real');
    $this->actingAs($therapy->addedby)->get(route('transactions.callback', ['reference' => 'scc_real']))->assertRedirect();

    $transaction = Transaction::query()->where('reference', 'scc_real')->firstOrFail();
    expect($transaction->is_simulated)->toBeFalse()
        ->and($transaction->status)->toBe(TransactionStatusEnum::success->value)
        ->and(CounsellorEarning::query()->where('transaction_id', $transaction->id)->whereReal()->exists())->toBeTrue()
        ->and(CounsellorEarning::query()->whereSimulated()->exists())->toBeFalse();
    Http::assertSentCount(2);
});

test('a simulated checkout is still verified without Paystack after the switch goes off', function () {
    Http::fake();
    sccSwitch(true);
    $therapy = sccTherapy(TherapyPerPaymentEnum::therapy->value);
    $this->actingAs($therapy->addedby)->postJson(route('transactions.initiate.therapy', ['therapyId' => $therapy->id]))->assertOk();
    $transaction = Transaction::query()->firstOrFail();
    sccSwitch(false);

    // Verified by the simulated client, chosen by the transaction itself -- never by Paystack.
    $this->actingAs($therapy->addedby)->get(route('transactions.callback', ['reference' => $transaction->reference]))->assertRedirect();

    expect($transaction->refresh()->status)->toBe(TransactionStatusEnum::success->value);
    Http::assertNothingSent();
});

test('a Paystack webhook never changes a simulated transaction or its refunds', function () {
    Http::fake();
    sccSwitch(true);
    $therapy = sccTherapy(TherapyPerPaymentEnum::therapy->value);
    $this->actingAs($therapy->addedby)->postJson(route('transactions.initiate.therapy', ['therapyId' => $therapy->id]))->assertOk();
    $pending = Transaction::query()->firstOrFail();

    // A charge event for a simulated, still-pending transaction: left as it was.
    ProcessPaystackWebhookJob::dispatchSync(['event' => 'charge.success', 'data' => [
        'reference' => $pending->reference, 'amount' => $pending->amount, 'currency' => 'GHS',
    ]]);
    expect($pending->refresh()->status)->toBe(TransactionStatusEnum::pending->value)
        ->and($pending->earnings()->exists())->toBeFalse();

    // A refund event for a simulated payment's refund: left as it was.
    $pending->update(['status' => TransactionStatusEnum::success->value]);
    $refund = Refund::factory()->create(['transaction_id' => $pending->id, 'amount' => $pending->amount, 'currency' => 'GHS', 'status' => 'PENDING', 'is_simulated' => true]);
    ProcessPaystackWebhookJob::dispatchSync(['event' => 'refund.processed', 'data' => ['transaction_reference' => $pending->reference, 'status' => 'processed']]);

    expect($refund->refresh()->status)->toBe('PENDING');
    Http::assertNothingSent();
});

test('a therapy or group says whether its payments are simulated, only when it is paid', function () {
    $resolve = fn ($resource) => $resource->toArray(Request::create('/'))['paymentsSimulated'];
    sccSwitch(false);
    $real = sccTherapy(TherapyPerPaymentEnum::therapy->value);
    $marked = sccTherapy(TherapyPerPaymentEnum::therapy->value, ['payments_simulated_at' => now()]);
    $markedGroup = sccGroup(['payments_simulated_at' => now()]);
    $free = sccTherapy(TherapyPerPaymentEnum::therapy->value, ['payment_type' => TherapyPaymentTypeEnum::free->value, 'payments_simulated_at' => now()]);

    expect($resolve(new TherapyResource($real)))->toBeFalse()
        ->and($resolve(new TherapyResource($marked)))->toBeTrue()
        ->and($resolve(new GroupTherapyResource($markedGroup)))->toBeTrue()
        ->and($resolve(new TherapyResource($free)))->toBeFalse();

    sccSwitch(true);
    expect($resolve(new TherapyResource($real)))->toBeTrue();
});

test('the payment-required banner is told when that payment would be simulated', function () {
    sccSwitch(false);
    $real = sccTherapy(TherapyPerPaymentEnum::therapy->value);
    $marked = sccTherapy(TherapyPerPaymentEnum::therapy->value, ['payments_simulated_at' => now()]);

    $this->actingAs($marked->addedby)->withSession(['paymentRequired' => true, 'paymentRequiredTherapyId' => (string) $marked->id])
        ->get(route('home'))->assertInertia(fn (Assert $page) => $page->where('paymentRequiredSimulated', true));
    $this->actingAs($real->addedby)->withSession(['paymentRequired' => true, 'paymentRequiredTherapyId' => (string) $real->id])
        ->get(route('home'))->assertInertia(fn (Assert $page) => $page->where('paymentRequiredSimulated', false));
});

test('a simulated payment\'s receipt says it is simulated, and a real one\'s does not', function () {
    Http::fake();
    sccSwitch(true);
    $therapy = sccTherapy(TherapyPerPaymentEnum::therapy->value);
    $transaction = sccCheckout($therapy->addedby, 'transactions.initiate.therapy', ['therapyId' => $therapy->id]);

    $receipt = GetPaymentReceiptAction::new()->execute($therapy->addedby, $transaction->id);
    $html = view('pdf.receipt', $receipt)->render();

    expect($receipt['simulated'])->toBeTrue()
        ->and($html)->toContain(__('payments.receipt.pdf.simulated_title'))->toContain(e(__('payments.receipt.pdf.simulated_notice')));

    $transaction->forceFill(['is_simulated' => false])->save();
    $real = view('pdf.receipt', GetPaymentReceiptAction::new()->execute($therapy->addedby, $transaction->id))->render();
    expect($real)->not->toContain(__('payments.receipt.pdf.simulated_title'));
});

test('a real checkout still in flight when the switch goes on is left for the webhook, and the payer is told it will be confirmed', function () {
    Http::fake();
    sccSwitch(false);
    $therapy = sccTherapy(TherapyPerPaymentEnum::therapy->value);
    $transaction = Transaction::factory()->create([
        'for_type' => Therapy::class, 'for_id' => $therapy->id, 'user_id' => $therapy->addedby_id,
        'reference' => 'scc_inflight', 'amount' => 15000, 'currency' => 'GHS', 'status' => TransactionStatusEnum::pending->value,
    ]);
    sccSwitch(true);

    $this->actingAs($therapy->addedby)->get(route('transactions.callback', ['reference' => 'scc_inflight']))
        ->assertRedirect()
        ->assertSessionHasNoErrors()
        ->assertSessionHas('successAlert', __('payments.callback.confirm_shortly'))
        ->assertSessionMissing('transactionStatus');

    Http::assertNothingSent();
    expect($transaction->refresh()->status)->toBe(TransactionStatusEnum::pending->value);

    // Paystack's webhook (inbound, no outbound call) completes it -- as a real payment.
    ProcessPaystackWebhookJob::dispatchSync(['event' => 'charge.success', 'data' => [
        'reference' => 'scc_inflight', 'amount' => 15000, 'currency' => 'GHS', 'gateway_response' => 'Successful',
    ]]);

    expect($transaction->refresh()->status)->toBe(TransactionStatusEnum::success->value)
        ->and($transaction->is_simulated)->toBeFalse()
        ->and(CounsellorEarning::query()->where('transaction_id', $transaction->id)->whereReal()->exists())->toBeTrue();
    Http::assertNothingSent();
});

test('a refund of a simulated payment is refused for now, with a clear message', function () {
    Http::fake();
    sccSwitch(true);
    $therapy = sccTherapy(TherapyPerPaymentEnum::therapy->value);
    $transaction = sccCheckout($therapy->addedby, 'transactions.initiate.therapy', ['therapyId' => $therapy->id]);

    $this->actingAs($therapy->addedby)
        ->postJson(route('transactions.refund_request.store', $transaction->id), ['reason' => 'I changed my mind about this.'])
        ->assertStatus(422)
        ->assertJsonPath('message', RequestRefundAction::SIMULATED_NOT_YET);

    expect(RefundRequest::query()->where('for_type', Transaction::class)->where('for_id', $transaction->id)->exists())->toBeFalse();
});

test('the callback for someone else\'s simulated reference is refused, and theirs is left alone', function () {
    Http::fake();
    sccSwitch(true);
    $therapy = sccTherapy(TherapyPerPaymentEnum::therapy->value);
    $this->actingAs($therapy->addedby)->postJson(route('transactions.initiate.therapy', ['therapyId' => $therapy->id]))->assertOk();
    $transaction = Transaction::query()->sole();

    $this->actingAs(User::factory()->adult()->create())
        ->get(route('transactions.callback', ['reference' => $transaction->reference]))
        ->assertRedirect('/')
        ->assertSessionHasErrors(['alert' => 'Transaction not found.']);

    expect($transaction->refresh()->status)->toBe(TransactionStatusEnum::pending->value)
        ->and(PaymentAccessGrant::query()->exists())->toBeFalse();
});

test('a forged simulated reference matching no transaction unlocks nothing', function () {
    Http::fake();
    sccSwitch(true);
    $therapy = sccTherapy(TherapyPerPaymentEnum::therapy->value);

    $this->actingAs($therapy->addedby)
        ->get(route('transactions.callback', ['reference' => SimulatedPayments::identifier()]))
        ->assertRedirect('/')
        ->assertSessionHasErrors(['alert' => 'Transaction not found.']);

    Http::assertNothingSent();
    expect(Transaction::query()->exists())->toBeFalse()
        ->and(PaymentAccessGrant::query()->exists())->toBeFalse()
        ->and(fn () => EnsureStrictPaymentGateSatisfiedAction::new()->execute($therapy, $therapy->addedby))->toThrow(PaymentRequiredException::class);
});

test('a create request can never mark a therapy or group as simulated', function () {
    sccSwitch(false);
    $client = User::factory()->adult()->create();
    $forged = ['payments_simulated_at' => now()->toDateTimeString(), 'paymentsSimulatedAt' => now()->toDateTimeString(), 'is_simulated' => true, 'isSimulated' => true];

    $this->actingAs($client)->postJson(route('api.therapies.create'), [
        'name' => 'scc forged', 'backgroundStory' => 'scc story', 'anonymous' => false, 'allowInPerson' => false,
        'public' => false, 'sessionType' => 'ONCE', 'maxSessions' => 1, 'paymentType' => 'PAID', 'per' => 'PER_THERAPY',
        'amount' => 50, 'currency' => config('currencies.supported')[0], ...$forged,
    ])->assertSuccessful();
    $this->actingAs($client)->postJson(route('group.therapies.create'), [
        'name' => 'scc forged group', 'about' => 'scc about', 'anonymous' => false, 'allowInPerson' => false,
        'allowAnyone' => false, 'public' => true, 'sessionType' => 'ONCE', 'paymentType' => 'FREE', ...$forged,
    ])->assertSuccessful();

    $therapy = Therapy::query()->where('name', 'scc forged')->sole();
    $group = GroupTherapy::query()->where('name', 'scc forged group')->sole();
    expect($therapy->payments_simulated_at)->toBeNull()
        ->and($group->payments_simulated_at)->toBeNull()
        ->and(SimulatedPayments::appliesTo($therapy))->toBeFalse();
});

test('a simulated payment for one session does not unlock another', function () {
    Http::fake();
    sccSwitch(true);
    $therapy = sccTherapy(TherapyPerPaymentEnum::session->value);
    $paid = sccSession($therapy);
    $other = sccSession($therapy);

    sccCheckout($therapy->addedby, 'transactions.initiate.session', ['sessionId' => $paid->id]);

    EnsureStrictPaymentGateSatisfiedAction::new()->execute($therapy, $therapy->addedby, $paid);
    expect(fn () => EnsureStrictPaymentGateSatisfiedAction::new()->execute($therapy, $therapy->addedby, $other))
        ->toThrow(PaymentRequiredException::class);
});
