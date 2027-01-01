<?php

use App\Actions\Transaction\ChargeOrganizationForModelAction;
use App\Actions\Transaction\EnsureStrictPaymentGateSatisfiedAction;
use App\Actions\Transaction\InitiatePaystackChargeAction;
use App\Actions\Transaction\RecordRefundStatusAction;
use App\Actions\Transaction\RefundPaymentAfterPriceChangeAction;
use App\DTOs\TransactionDTO;
use App\Enums\CounsellorGroupTherapyStateEnum;
use App\Enums\OrganizationAdminRoleEnum;
use App\Enums\OrganizationCounsellorCompensationTypeEnum;
use App\Enums\OrganizationCounsellorStatusEnum;
use App\Enums\RefundStatusEnum;
use App\Enums\RefundStatusSourceEnum;
use App\Enums\TransactionStatusEnum;
use App\Exceptions\PaymentRequiredException;
use App\Models\Counsellor;
use App\Models\CounsellorEarning;
use App\Models\GroupTherapy;
use App\Models\Organization;
use App\Models\OrganizationCounsellor;
use App\Models\OrganizationCounsellorCompensation;
use App\Models\OrganizationPaymentInstrument;
use App\Models\PaymentAccessGrant;
use App\Models\Refund;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use App\Notifications\OrganizationFinancedRefundFailedNotification;
use App\Notifications\OrganizationFinancedTransactionRefundedNotification;
use App\Notifications\PaymentRefundedAfterPriceChangeNotification;
use App\Notifications\RefundFailedNotification;
use App\Notifications\RefundSucceededNotification;
use App\Support\SimulatedPayments;
use App\Support\TherapyPrice;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

// SCRUM-612 (the user's decision, option C): a price is held for an hour from a payer's FIRST attempt at paying for
// something -- restarting a checkout doesn't extend it -- and a payment that comes back successful after the price
// changed is not accepted: it is recorded PRICE_CHANGED, refunded automatically (no admin), grants nothing, and the
// payer is told to pay the new price. Helpers are file-local and phh-prefixed (--parallel).

beforeEach(function () {
    Notification::fake();
    config(['services.paystack.secret_key' => 'phh_secret', 'payments.simulated' => false]);
});

function phhCounsellor(): Counsellor
{
    return Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
}

// A private, paid 1:1 therapy behind the strict payment gate, started by its client.
function phhTherapy(string $per = 'PER_THERAPY', ?User $client = null): Therapy
{
    return Therapy::factory()->create([
        'addedby_type' => User::class, 'addedby_id' => ($client ?? User::factory()->adult()->create())->id, 'counsellor_id' => phhCounsellor()->id,
        'public' => false, 'payment_type' => 'PAID', 'session_type' => 'PERIODIC', 'status' => 'IN_SESSION', 'max_sessions' => 5,
        'payment_data' => ['per' => $per, 'amount' => 150, 'currency' => 'GHS', 'inPersonAmount' => 0, 'strictPaymentGate' => true],
    ]);
}

function phhGroup(): GroupTherapy
{
    $counsellor = phhCounsellor();
    $group = GroupTherapy::factory()->create([
        'addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id, 'public' => true, 'payment_type' => 'PAID',
        'payment_data' => ['per' => 'PER_THERAPY', 'amount' => 100, 'currency' => 'GHS', 'shareEqually' => true, 'strictPaymentGate' => true],
    ]);
    $group->counsellors()->attach($counsellor->id, ['state' => CounsellorGroupTherapyStateEnum::active->value, 'role' => 'NORMAL']);

    return $group;
}

function phhMember(GroupTherapy $group): User
{
    $member = User::factory()->adult()->create();
    $group->users()->attach($member->id, ['anonymous' => false]);

    return $member;
}

// A pending attempt by $payer, started $minutesAgo.
function phhAttempt(Therapy|GroupTherapy|Session $for, User $payer, int $minutesAgo = 0, string $status = 'PENDING'): Transaction
{
    $transaction = Transaction::factory()->create([
        'for_type' => $for::class, 'for_id' => $for->id, 'user_id' => $payer->id, 'status' => $status, 'amount' => 15000, 'currency' => 'GHS',
    ]);
    $transaction->forceFill(['created_at' => now()->subMinutes($minutesAgo)])->save();

    return $transaction;
}

// A payment by $payer refused because the price changed, $minutesAgo (its PRICE_CHANGED history row, as the app records it).
function phhRefusedForPriceChange(Therapy|GroupTherapy|Session $for, User $payer, int $minutesAgo): Transaction
{
    $transaction = phhAttempt($for, $payer, $minutesAgo + 5, 'PRICE_CHANGED');
    $history = $transaction->statusHistories()->create(['status' => 'PRICE_CHANGED', 'source' => 'WEBHOOK', 'message' => 'phh']);
    $history->forceFill(['created_at' => now()->subMinutes($minutesAgo)])->save();

    return $transaction;
}

// Starts a real checkout through the route (Paystack's initialize faked, a new reference each time) and returns the
// pending transaction.
function phhStartCheckout(User $payer, string $route, array $parameters): Transaction
{
    Http::fake(['*/transaction/initialize' => fn () => Http::response([
        'status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.test/phh', 'reference' => 'phh_ref_'.Str::random(12)],
    ])]);

    test()->actingAs($payer)->postJson(route($route, $parameters))->assertOk();

    return Transaction::query()->where('user_id', $payer->id)->latest('id')->firstOrFail();
}

function phhWebhook(string $reference, int $amount): void
{
    $payload = ['event' => 'charge.success', 'data' => ['reference' => $reference, 'amount' => $amount, 'currency' => 'GHS', 'gateway_response' => 'Successful']];
    $raw = json_encode($payload);

    test()->postJson('/api/paystack/webhook', $payload, ['x-paystack-signature' => hash_hmac('sha512', $raw, 'phh_secret')])->assertOk();
}

function phhFakeRefunds(): void
{
    Http::fake(['*/refund' => Http::response(['status' => true, 'data' => ['id' => 9612, 'status' => 'processed']])]);
}

function phhRefundCalls(): int
{
    return Http::recorded(fn ($request) => str_ends_with($request->url(), '/refund'))->count();
}

// What a payment refused for a price change must leave: PRICE_CHANGED, no earnings, no access, one automatic refund.
function phhExpectRefused(Transaction $transaction, User $payer): Refund
{
    $transaction->refresh();

    expect($transaction->status)->toBe(TransactionStatusEnum::priceChanged->value)
        ->and($transaction->statusHistories()->latest('id')->first()->message)->toStartWith('Paid after the price changed')
        ->and(CounsellorEarning::query()->where('transaction_id', $transaction->id)->exists())->toBeFalse()
        ->and(PaymentAccessGrant::query()->where('transaction_id', $transaction->id)->exists())->toBeFalse();

    $refund = Refund::query()->where('transaction_id', $transaction->id)->sole();
    expect($refund->request_id)->toBeNull()
        ->and($refund->requested_by_id)->toBe($payer->id)
        ->and($refund->amount)->toBe($transaction->amount)
        ->and($refund->statusHistories()->oldest('id')->first()->message)->toStartWith(RefundPaymentAfterPriceChangeAction::HISTORY_MESSAGE);

    return $refund;
}

test('restarting a checkout does not extend the hold: the price can change an hour after the first attempt', function () {
    $therapy = phhTherapy();
    $client = $therapy->addedby;

    phhAttempt($therapy, $client, minutesAgo: 50);
    phhAttempt($therapy, $client, minutesAgo: 5);

    expect(TherapyPrice::isLocked($therapy))->toBeTrue();

    $this->travel(11)->minutes();

    // The first attempt is now 61 minutes old; the newer one (16 minutes) no longer holds the price.
    expect(TherapyPrice::isLocked($therapy))->toBeFalse();
    $this->actingAs($client)->patchJson(route('api.therapies.update', ['therapyId' => $therapy->id]), ['amount' => 200])->assertSuccessful();
    expect((float) $therapy->fresh()->payment_data['amount'])->toBe(200.0);
});

test('failed and abandoned attempts count as the first; six hours later the payer gets a fresh hour', function () {
    $therapy = phhTherapy();
    $client = $therapy->addedby;

    phhAttempt($therapy, $client, minutesAgo: 90, status: 'ABANDONED');
    phhAttempt($therapy, $client, minutesAgo: 2);
    expect(TherapyPrice::isLocked($therapy))->toBeFalse();

    Transaction::query()->delete();
    phhAttempt($therapy, $client, minutesAgo: 80, status: 'FAILED');
    phhAttempt($therapy, $client, minutesAgo: 2);
    expect(TherapyPrice::isLocked($therapy))->toBeFalse();

    // An attempt outside the window is not "the first" any more.
    Transaction::query()->delete();
    phhAttempt($therapy, $client, minutesAgo: (TherapyPrice::FIRST_ATTEMPT_WINDOW_HOURS * 60) + 1, status: 'ABANDONED');
    phhAttempt($therapy, $client, minutesAgo: 2);
    expect(TherapyPrice::isLocked($therapy))->toBeTrue();
});

test('the hour is each payer\'s own: another member\'s old attempt doesn\'t shorten a new payer\'s hold', function () {
    $group = phhGroup();
    $early = phhMember($group);
    $late = phhMember($group);

    phhAttempt($group, $early, minutesAgo: 70);
    phhAttempt($group, $early, minutesAgo: 3);
    expect(TherapyPrice::isLocked($group))->toBeFalse();

    phhAttempt($group, $late, minutesAgo: 3);
    expect(TherapyPrice::isLocked($group))->toBeTrue();
});

test('an attempt refunded because the price changed is not the first: paying the new price gets its own hour', function () {
    $therapy = phhTherapy();
    $client = $therapy->addedby;

    phhAttempt($therapy, $client, minutesAgo: 70, status: 'PRICE_CHANGED');
    phhAttempt($therapy, $client, minutesAgo: 2);

    expect(TherapyPrice::isLocked($therapy))->toBeTrue();
});

test('a checkout paid after the price changed is refunded, grants nothing and tells the payer -- once', function () {
    $therapy = phhTherapy();
    $client = $therapy->addedby;
    $transaction = phhStartCheckout($client, 'transactions.initiate.therapy', ['therapyId' => $therapy->id]);

    expect($transaction->price_snapshot)->toBe(['paymentType' => 'PAID', 'per' => 'PER_THERAPY', 'amount' => 15000, 'currency' => 'GHS']);

    $this->travel(TherapyPrice::PENDING_LOCK_MINUTES + 1)->minutes();
    $this->actingAs($client)->patchJson(route('api.therapies.update', ['therapyId' => $therapy->id]), ['amount' => 200])->assertSuccessful();

    phhFakeRefunds();
    phhWebhook($transaction->reference, 15000);

    $refund = phhExpectRefused($transaction, $client);
    expect($refund->fresh()->status)->toBe(RefundStatusEnum::success->value)
        ->and(fn () => EnsureStrictPaymentGateSatisfiedAction::new()->execute($therapy->fresh(), $client))->toThrow(PaymentRequiredException::class)
        ->and(TherapyPrice::isLocked($therapy->fresh()))->toBeFalse();
    expect(phhRefundCalls())->toBe(1);
    Notification::assertSentToTimes($client, PaymentRefundedAfterPriceChangeNotification::class, 1);
    Notification::assertSentTo($client, RefundSucceededNotification::class);

    // Paystack retries the webhook: nothing more happens.
    phhWebhook($transaction->reference, 15000);

    expect($transaction->fresh()->status)->toBe(TransactionStatusEnum::priceChanged->value)
        ->and(Refund::query()->where('transaction_id', $transaction->id)->count())->toBe(1)
        ->and(phhRefundCalls())->toBe(1);
    Notification::assertSentToTimes($client, PaymentRefundedAfterPriceChangeNotification::class, 1);

    // The payer can pay the new price: nothing says it was "already paid".
    $again = phhStartCheckout($client, 'transactions.initiate.therapy', ['therapyId' => $therapy->id]);
    expect($again->amount)->toBe(20000);
});

test('the payer\'s email says the price changed, gives the amount, and never says their access is unaffected', function () {
    $therapy = phhTherapy();
    $client = $therapy->addedby;
    $transaction = phhAttempt($therapy, $client, status: 'PRICE_CHANGED');

    $mail = (new PaymentRefundedAfterPriceChangeNotification($transaction))->toMail($client);
    $text = implode(' ', $mail->introLines);

    expect($mail->subject)->toBe(__('payments.price_changed_refund.subject'))
        ->and($text)->toContain('GHS')->toContain('150')->toContain('pay the new price')
        ->and($text)->not->toContain('unaffected');
});

test('a checkout paid at an unchanged price is accepted as before', function () {
    $therapy = phhTherapy();
    $client = $therapy->addedby;
    $transaction = phhStartCheckout($client, 'transactions.initiate.therapy', ['therapyId' => $therapy->id]);

    $this->travel(TherapyPrice::PENDING_LOCK_MINUTES + 30)->minutes();
    phhWebhook($transaction->reference, 15000);

    expect($transaction->fresh()->status)->toBe(TransactionStatusEnum::success->value)
        ->and(CounsellorEarning::query()->where('transaction_id', $transaction->id)->exists())->toBeTrue()
        ->and(Refund::query()->exists())->toBeFalse();
    EnsureStrictPaymentGateSatisfiedAction::new()->execute($therapy->fresh(), $client);
    Notification::assertNotSentTo($client, PaymentRefundedAfterPriceChangeNotification::class);
});

test('a session paid through the verify callback after its price changed is refused, and the page says so', function () {
    $therapy = phhTherapy('PER_SESSION');
    $client = $therapy->addedby;
    $session = Session::factory()->create(['for_type' => Therapy::class, 'for_id' => $therapy->id, 'payment_type' => 'PAID', 'type' => 'ONLINE']);
    $transaction = phhStartCheckout($client, 'transactions.initiate.session', ['sessionId' => $session->id]);

    // A change of the therapy's per-session price after the hold lapsed.
    $this->travel(TherapyPrice::PENDING_LOCK_MINUTES + 1)->minutes();
    $therapy->update(['payment_data' => [...$therapy->payment_data, 'amount' => 120]]);

    Http::fake([
        '*/transaction/verify/*' => Http::response(['status' => true, 'data' => ['status' => 'success', 'amount' => 15000, 'currency' => 'GHS', 'gateway_response' => 'Successful']]),
        '*/refund' => Http::response(['status' => true, 'data' => ['id' => 9613, 'status' => 'processed']]),
    ]);

    $this->actingAs($client)->get(route('transactions.callback', ['reference' => $transaction->reference]))
        ->assertRedirect()
        ->assertSessionHas('transactionStatus', TransactionStatusEnum::priceChanged->value);

    phhExpectRefused($transaction, $client);
    expect(fn () => EnsureStrictPaymentGateSatisfiedAction::new()->execute($therapy->fresh(), $client, $session->fresh()))->toThrow(PaymentRequiredException::class);

    // The payer reopens the return link: the verify says success again, and nothing changes.
    $histories = $transaction->statusHistories()->count();
    $this->actingAs($client)->get(route('transactions.callback', ['reference' => $transaction->reference]))
        ->assertSessionHas('transactionStatus', TransactionStatusEnum::priceChanged->value);

    expect($transaction->fresh()->status)->toBe(TransactionStatusEnum::priceChanged->value)
        ->and($transaction->statusHistories()->count())->toBe($histories)
        ->and(Refund::query()->where('transaction_id', $transaction->id)->count())->toBe(1)
        ->and(phhRefundCalls())->toBe(1);
    Notification::assertSentToTimes($client, PaymentRefundedAfterPriceChangeNotification::class, 1);
});

test('a simulated group payment after the price changed is refunded the simulated way, with no Paystack call', function () {
    Http::fake();
    config(['payments.simulated' => true, 'services.paystack.secret_key' => 'sk_test_phh', 'services.paystack.public_key' => 'pk_test_phh']);
    $group = phhGroup();
    $member = phhMember($group);

    $authorizationUrl = $this->actingAs($member)->postJson(route('transactions.initiate.group_therapy', ['groupTherapyId' => $group->id]))
        ->assertOk()->json('authorizationUrl');

    $group->update(['payment_data' => [...$group->payment_data, 'amount' => 80]]);

    $this->actingAs($member)->get($authorizationUrl)->assertRedirect();

    $transaction = Transaction::query()->where('user_id', $member->id)->sole();
    $refund = phhExpectRefused($transaction, $member);
    expect($transaction->is_simulated)->toBeTrue()
        ->and($refund->is_simulated)->toBeTrue()
        ->and(SimulatedPayments::isSimulatedIdentifier($refund->reference))->toBeTrue()
        ->and($refund->fresh()->status)->toBe(RefundStatusEnum::success->value);
    Http::assertNothingSent();
    Notification::assertSentTo($member, PaymentRefundedAfterPriceChangeNotification::class, fn ($notification) => $notification->toArray($member)['simulated'] === true);
});

test('an organisation\'s charge confirmed after the price changed is returned to the organisation, and the member is told without its amount', function () {
    $organization = Organization::factory()->create();
    $owner = User::factory()->adult()->create();
    $organization->admins()->attach($owner->id, ['role' => OrganizationAdminRoleEnum::owner->value]);
    OrganizationPaymentInstrument::factory()->create(['organization_id' => $organization->id]);
    $therapy = phhTherapy();
    $member = $therapy->addedby;
    OrganizationCounsellorCompensation::factory()->create([
        'organization_counsellor_id' => OrganizationCounsellor::factory()->create([
            'organization_id' => $organization->id, 'counsellor_id' => $therapy->counsellor_id, 'status' => OrganizationCounsellorStatusEnum::active->value,
        ])->id,
        'type' => OrganizationCounsellorCompensationTypeEnum::fixed->value, 'amount' => 5000, 'currency' => 'GHS',
    ]);
    config(['settings.platform_fee_percentage' => 10]);

    // Paystack doesn't answer finally at once; the charge stays pending.
    Http::fake(['*/transaction/charge_authorization' => Http::response(['status' => true, 'data' => ['status' => 'processing', 'gateway_response' => null]])]);
    $transaction = ChargeOrganizationForModelAction::new()->execute(TransactionDTO::new()->fromArray([
        'user' => $member, 'for' => $therapy, 'organization' => $organization,
    ]));

    expect($transaction->status)->toBe(TransactionStatusEnum::pending->value)
        ->and($transaction->fresh()->price_snapshot)->toBe(['paymentType' => 'PAID', 'per' => 'PER_THERAPY', 'amount' => 15000, 'currency' => 'GHS']);

    $this->travel(TherapyPrice::PENDING_LOCK_MINUTES + 1)->minutes();
    $therapy->update(['payment_data' => [...$therapy->payment_data, 'amount' => 300]]);

    phhFakeRefunds();
    phhWebhook($transaction->reference, $transaction->amount);

    phhExpectRefused($transaction, $member);
    Notification::assertSentTo($member, PaymentRefundedAfterPriceChangeNotification::class, function ($notification) use ($member) {
        $mail = implode(' ', $notification->toMail($member)->introLines);

        return $notification->toArray($member)['byOrganisation'] === true && ! str_contains($mail, 'GHS');
    });
    // The member never paid it: the organisation's admins are told of the refund, not the member.
    Notification::assertNotSentTo($member, RefundSucceededNotification::class);
    Notification::assertSentTo($owner, OrganizationFinancedTransactionRefundedNotification::class);
    Notification::assertNotSentTo($owner, OrganizationFinancedRefundFailedNotification::class);
});

test('an organisation\'s charge still being confirmed keeps its hour, whatever the member\'s own earlier checkout', function () {
    $therapy = phhTherapy();
    $member = $therapy->addedby;

    phhAttempt($therapy, $member, minutesAgo: 90, status: 'ABANDONED');
    $charge = phhAttempt($therapy, $member, minutesAgo: 5);
    $charge->forceFill(['organization_id' => Organization::factory()->create()->id, 'reference' => ChargeOrganizationForModelAction::REFERENCE_PREFIX.'phh'])->save();

    expect(TherapyPrice::isLocked($therapy))->toBeTrue();

    // And a pending organisation charge isn't the member's "first attempt" at their own checkout.
    Transaction::query()->delete();
    $old = phhAttempt($therapy, $member, minutesAgo: 90);
    $old->forceFill(['organization_id' => Organization::factory()->create()->id])->save();
    phhAttempt($therapy, $member, minutesAgo: 5);

    expect(TherapyPrice::isLocked($therapy))->toBeTrue();
});

test('starting again within the hour reopens the same checkout -- one live checkout per payer', function () {
    $therapy = phhTherapy();
    $client = $therapy->addedby;

    $first = phhStartCheckout($client, 'transactions.initiate.therapy', ['therapyId' => $therapy->id]);
    $url = $this->actingAs($client)->postJson(route('transactions.initiate.therapy', ['therapyId' => $therapy->id]))
        ->assertOk()->json('authorizationUrl');

    expect(Transaction::query()->count())->toBe(1)
        ->and($url)->toBe($first->authorization_url)
        ->and(Http::recorded(fn ($request) => str_contains($request->url(), 'transaction/initialize'))->count())->toBe(1);
});

test('a checkout that can\'t be reopened is replaced: marked abandoned, and a new one starts', function (Closure $make) {
    $therapy = phhTherapy();
    $client = $therapy->addedby;
    $open = $make($therapy, $client);

    $again = phhStartCheckout($client, 'transactions.initiate.therapy', ['therapyId' => $therapy->id]);

    expect($again->id)->not->toBe($open->id)
        ->and($again->status)->toBe(TransactionStatusEnum::pending->value)
        ->and($open->fresh()->status)->toBe(TransactionStatusEnum::abandoned->value)
        ->and($open->statusHistories()->latest('id')->first()->message)->toBe(InitiatePaystackChargeAction::REPLACED_MESSAGE);
})->with([
    'no link kept (older rows)' => [fn (Therapy $therapy, User $client) => phhAttempt($therapy, $client, minutesAgo: 5)],
    'for a price that has since changed' => [fn (Therapy $therapy, User $client) => tap(phhAttempt($therapy, $client, minutesAgo: 5), fn (Transaction $open) => $open->forceFill([
        'authorization_url' => 'https://checkout.paystack.test/old', 'price_snapshot' => ['paymentType' => 'PAID', 'per' => 'PER_THERAPY', 'amount' => 9900, 'currency' => 'GHS'],
    ])->save())],
    'older than the reopen window' => [fn (Therapy $therapy, User $client) => tap(phhAttempt($therapy, $client, minutesAgo: InitiatePaystackChargeAction::REOPEN_CHECKOUT_MINUTES + 1), fn (Transaction $open) => $open->forceFill([
        'authorization_url' => 'https://checkout.paystack.test/old', 'price_snapshot' => ['paymentType' => 'PAID', 'per' => 'PER_THERAPY', 'amount' => 15000, 'currency' => 'GHS'],
    ])->save())],
]);

test('a real checkout still open is not reopened as a simulated one after payments are switched to simulated', function () {
    $therapy = phhTherapy();
    $client = $therapy->addedby;
    $real = phhAttempt($therapy, $client, minutesAgo: 5);
    $real->forceFill(['authorization_url' => 'https://checkout.paystack.test/real', 'price_snapshot' => ['paymentType' => 'PAID', 'per' => 'PER_THERAPY', 'amount' => 15000, 'currency' => 'GHS']])->save();
    config(['payments.simulated' => true, 'services.paystack.secret_key' => 'sk_test_phh', 'services.paystack.public_key' => 'pk_test_phh']);

    $url = $this->actingAs($client)->postJson(route('transactions.initiate.therapy', ['therapyId' => $therapy->id]))->assertOk()->json('authorizationUrl');

    expect($url)->not->toBe('https://checkout.paystack.test/real')
        ->and($real->fresh()->status)->toBe(TransactionStatusEnum::pending->value)
        ->and(Transaction::query()->where('is_simulated', true)->count())->toBe(1);
});

test('after two self-caused price-change refunds for the same thing in a day, paying for it again is refused until the day is up', function () {
    $therapy = phhTherapy();
    $client = $therapy->addedby; // its creator: may change its price
    phhRefusedForPriceChange($therapy, $client, minutesAgo: 300);
    phhRefusedForPriceChange($therapy, $client, minutesAgo: 200);

    $this->actingAs($client)->postJson(route('transactions.initiate.therapy', ['therapyId' => $therapy->id]))
        ->assertStatus(429)
        ->assertJsonPath('message', __('payments.errors.price_changed_too_often'));

    // Once the first refusal is over a day old, one is left in the window: under the cap again.
    $this->travel(24 * 60 - 250)->minutes();
    phhStartCheckout($client, 'transactions.initiate.therapy', ['therapyId' => $therapy->id]);
});

test('a member refunded because someone else changed the price is never held back by the cap', function () {
    $group = phhGroup(); // started by its counsellor: the member can't change its price
    $member = phhMember($group);
    phhRefusedForPriceChange($group, $member, minutesAgo: 120);
    phhRefusedForPriceChange($group, $member, minutesAgo: 60);
    phhRefusedForPriceChange($group, $member, minutesAgo: 30);

    phhStartCheckout($member, 'transactions.initiate.group_therapy', ['groupTherapyId' => $group->id]);
});

test('the daily cap across everything stops the loop being spread over many therapies of one\'s own', function () {
    config(['payments.price_change_refunds_per_day_total' => 3]);
    $client = User::factory()->adult()->create();
    $own = fn () => phhTherapy(client: $client);

    foreach (range(1, 3) as $i) {
        phhRefusedForPriceChange($own(), $client, minutesAgo: 10 * $i);
    }

    $this->actingAs($client)->postJson(route('transactions.initiate.therapy', ['therapyId' => $own()->id]))->assertStatus(429);
});

test('the refund emails for a payment refused because the price changed don\'t say access is unaffected; others still do', function (string $status, bool $saysUnaffected) {
    $therapy = phhTherapy();
    $client = $therapy->addedby;
    $refund = Refund::factory()->create([
        'transaction_id' => phhAttempt($therapy, $client, status: $status)->id, 'requested_by_id' => $client->id, 'amount' => 15000, 'currency' => 'GHS',
    ]);

    foreach ([new RefundSucceededNotification($refund), new RefundFailedNotification($refund)] as $notification) {
        $text = implode(' ', $notification->toMail($client)->introLines);

        expect(str_contains($text, 'unaffected'))->toBe($saysUnaffected);
    }
})->with([
    'refused for a price change' => ['PRICE_CHANGED', false],
    'an accepted payment' => ['SUCCESS', true],
]);

test('a failed automatic refund of an organisation\'s charge tells that organisation\'s admins too', function () {
    $organization = Organization::factory()->create();
    $owner = User::factory()->adult()->create();
    $organization->admins()->attach($owner->id, ['role' => OrganizationAdminRoleEnum::owner->value]);
    $therapy = phhTherapy();
    $member = $therapy->addedby;
    $transaction = phhAttempt($therapy, $member, status: 'PRICE_CHANGED');
    $transaction->forceFill(['organization_id' => $organization->id])->save();
    $refund = Refund::factory()->create([
        'transaction_id' => $transaction->id, 'requested_by_id' => $member->id, 'amount' => 15000, 'currency' => 'GHS', 'status' => RefundStatusEnum::processing->value,
    ]);

    RecordRefundStatusAction::new()->execute($refund, RefundStatusEnum::failed->value, RefundStatusSourceEnum::webhook->value, 'Declined');

    Notification::assertSentTo($owner, OrganizationFinancedRefundFailedNotification::class);
    Notification::assertNotSentTo($member, RefundFailedNotification::class);
});

test('a late success for a session that has since been deleted is accepted as before (nothing to compare the price with)', function () {
    $therapy = phhTherapy('PER_SESSION');
    $client = $therapy->addedby;
    $session = Session::factory()->create(['for_type' => Therapy::class, 'for_id' => $therapy->id, 'payment_type' => 'PAID', 'type' => 'ONLINE']);
    $transaction = phhStartCheckout($client, 'transactions.initiate.session', ['sessionId' => $session->id]);

    $this->travel(TherapyPrice::PENDING_LOCK_MINUTES + 1)->minutes();
    $therapy->update(['payment_data' => [...$therapy->payment_data, 'amount' => 120]]);
    $session->delete();

    phhWebhook($transaction->reference, 15000);

    expect($transaction->fresh()->status)->toBe(TransactionStatusEnum::success->value)
        ->and(Refund::query()->exists())->toBeFalse();
});
