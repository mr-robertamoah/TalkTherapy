<?php

use App\Actions\Therapy\CreateTherapyAction;
use App\Actions\Transaction\EnsureStrictPaymentGateSatisfiedAction;
use App\DTOs\CreateTherapyDTO;
use App\Enums\AdministratorTypeEnum;
use App\Enums\CounsellorEarningStatusEnum;
use App\Enums\CounsellorPayoutStatusEnum;
use App\Enums\OrganizationEarningStatusEnum;
use App\Enums\OrganizationInvoiceStatusEnum;
use App\Enums\OrganizationPayoutAccountStatusEnum;
use App\Enums\RequestStatusEnum;
use App\Enums\RequestTypeEnum;
use App\Enums\TherapyPaymentTypeEnum;
use App\Enums\TherapyPerPaymentEnum;
use App\Enums\TherapySessionTypeEnum;
use App\Enums\TherapyStatusEnum;
use App\Enums\TransactionStatusEnum;
use App\Exceptions\PaymentRequiredException;
use App\Jobs\ProcessPaystackWebhookJob;
use App\Models\Administrator;
use App\Models\Counsellor;
use App\Models\CounsellorEarning;
use App\Models\CounsellorPayout;
use App\Models\CounsellorPayoutAccount;
use App\Models\Organization;
use App\Models\OrganizationEarning;
use App\Models\OrganizationInvoice;
use App\Models\OrganizationPaymentInstrument;
use App\Models\OrganizationPayout;
use App\Models\OrganizationPayoutAccount;
use App\Models\PaymentAccessGrant;
use App\Models\Refund;
use App\Models\Request as ModelsRequest;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use App\Support\SimulatedPayments;
use Database\Seeders\SimulatedPaymentsDemoSeeder;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;

// SCRUM-570 (SCRUM-561 M8): flipping the switch mid-flight -- a real checkout started before it went on still completes
// as a real payment through Paystack's webhook; a therapy started while it was on stays free after it goes off -- and
// the demo seeder (SimulatedPaymentsDemoSeeder). Helpers are file-local and ssf-prefixed (--parallel).

beforeEach(function () {
    config([
        'payments.simulated' => false,
        'services.paystack.secret_key' => 'sk_test_ssf', 'services.paystack.public_key' => 'pk_test_ssf',
        'settings.platform_fee_percentage' => 10,
        'settings.minimum_payout_amount.GHS' => 5000,
        'payments.organization_revenue_share.enabled' => false,
    ]);
    Cache::flush();
});

function ssfSwitch(bool $on): void
{
    config(['payments.simulated' => $on]);
}

function ssfTherapy(): Therapy
{
    return Therapy::factory()->create([
        'addedby_type' => User::class,
        'addedby_id' => User::factory()->adult(),
        'counsellor_id' => Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id])->id,
        'session_type' => TherapySessionTypeEnum::once->value,
        'status' => TherapyStatusEnum::in_session->value,
        'payment_type' => TherapyPaymentTypeEnum::paid->value,
        'payment_data' => ['per' => TherapyPerPaymentEnum::therapy->value, 'amount' => 150, 'currency' => 'GHS', 'strictPaymentGate' => true],
    ]);
}

function ssfAdmin(): User
{
    return User::factory()->adult()->has(Administrator::factory()->state(['type' => AdministratorTypeEnum::super->value]))->create(['email_verified_at' => now()]);
}

function ssfSeed(): void
{
    test()->seed(SimulatedPaymentsDemoSeeder::class);
}

function ssfUser(string $username): User
{
    return User::query()->where('username', $username)->sole();
}

function ssfForgetOverride(): void
{
    putenv('ALLOW_DEMO_SEED');
    unset($_SERVER['ALLOW_DEMO_SEED'], $_ENV['ALLOW_DEMO_SEED']);
}

// --- switch flips ------------------------------------------------------------------------------------------------------

test('a real checkout started with the switch off is still completed as a real payment by the webhook after it goes on', function () {
    Http::fake([
        '*/transaction/initialize' => Http::response(['status' => true, 'data' => [
            'authorization_url' => 'https://checkout.paystack.com/ssf_real', 'access_code' => 'ssf_real', 'reference' => 'ssf_real',
        ]]),
    ]);
    $therapy = ssfTherapy();

    $this->actingAs($therapy->addedby)
        ->postJson(route('transactions.initiate.therapy', ['therapyId' => $therapy->id]))
        ->assertOk()
        ->assertJsonPath('authorizationUrl', 'https://checkout.paystack.com/ssf_real');
    $transaction = Transaction::query()->where('reference', 'ssf_real')->sole();
    expect($transaction->is_simulated)->toBeFalse();

    // The client pays on Paystack's page; meanwhile the server's switch goes on.
    ssfSwitch(true);

    ProcessPaystackWebhookJob::dispatchSync(['event' => 'charge.success', 'data' => [
        'reference' => 'ssf_real', 'amount' => 15000, 'currency' => 'GHS', 'gateway_response' => 'Successful',
    ]]);

    $transaction->refresh();
    expect($transaction->status)->toBe(TransactionStatusEnum::success->value)
        ->and($transaction->is_simulated)->toBeFalse()
        ->and(CounsellorEarning::query()->where('transaction_id', $transaction->id)->sole()->is_simulated)->toBeFalse();

    EnsureStrictPaymentGateSatisfiedAction::new()->execute($therapy, $therapy->addedby);
    expect(PaymentAccessGrant::query()->where('transaction_id', $transaction->id)->where('user_id', $therapy->addedby_id)->exists())->toBeTrue();
    // Only the initialize call left the app: the webhook is inbound, and nothing asked Paystack while the switch was on.
    Http::assertSentCount(1);
});

test('a therapy started and paid with the switch on stays free after it goes off: access kept, nothing charged', function () {
    Http::fake();
    ssfSwitch(true);
    $client = User::factory()->adult()->create();
    $therapy = CreateTherapyAction::new()->execute(CreateTherapyDTO::new()->fromArray([
        'user' => $client, 'name' => 'ssf therapy', 'backgroundStory' => 'ssf story', 'maxSessions' => 3, 'paymentType' => 'PAID',
        'per' => 'PER_THERAPY', 'amount' => 150, 'currency' => 'GHS', 'sessionType' => TherapySessionTypeEnum::once->value,
        'public' => false, 'anonymous' => false, 'allowInPerson' => false,
    ]));
    $therapy->update(['counsellor_id' => Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id])->id]);

    $url = $this->actingAs($client)->postJson(route('transactions.initiate.therapy', ['therapyId' => $therapy->id]))->assertOk()->json('authorizationUrl');
    $this->actingAs($client)->get($url)->assertRedirect()->assertSessionHasNoErrors();

    ssfSwitch(false);
    $therapy->refresh();

    $transaction = Transaction::query()->where('user_id', $client->id)->sole();
    expect($therapy->payments_simulated_at)->not->toBeNull()
        ->and(SimulatedPayments::appliesTo($therapy))->toBeTrue()
        ->and($transaction->is_simulated)->toBeTrue()
        ->and($transaction->status)->toBe(TransactionStatusEnum::success->value);

    // Access is kept with the switch off -- the simulated payment still counts.
    EnsureStrictPaymentGateSatisfiedAction::new()->execute($therapy, $client);

    // Nothing is due: a second checkout is refused as already paid, and still no Paystack call has been made.
    $this->actingAs($client)->postJson(route('transactions.initiate.therapy', ['therapyId' => $therapy->id]))->assertStatus(422);
    Http::assertNothingSent();
    expect(Transaction::query()->where('user_id', $client->id)->count())->toBe(1);
});

// --- the demo seeder ---------------------------------------------------------------------------------------------------

test('the demo seeder builds the simulated world with no Paystack call, no email, and leaves the switch as it was', function () {
    Http::preventStrayRequests();
    Http::fake([]);
    Mail::fake();
    config(['queue.default' => 'database']); // the seeder runs its jobs at once, then puts the connection back
    ssfAdmin();

    ssfSeed();

    Http::assertNothingSent();
    Mail::assertNothingOutgoing();
    expect(DB::table('notifications')->count())->toBe(0)
        ->and(config('payments.simulated'))->toBeFalse()
        ->and(config('payments.organization_revenue_share.enabled'))->toBeFalse()
        ->and(config('queue.default'))->toBe('database')
        ->and(SimulatedPayments::isOn())->toBeFalse();

    // Every money row is simulated, and every identifier carries the marker -- never a Paystack-looking code.
    foreach ([Transaction::class, CounsellorEarning::class, OrganizationEarning::class, CounsellorPayout::class, OrganizationPayout::class,
        OrganizationInvoice::class, CounsellorPayoutAccount::class, OrganizationPayoutAccount::class, OrganizationPaymentInstrument::class] as $model) {
        expect($model::query()->whereReal()->count())->toBe(0, $model)
            ->and($model::query()->whereSimulated()->count())->toBeGreaterThan(0, $model);
    }
    expect(Transaction::query()->pluck('reference')->every(fn ($reference) => SimulatedPayments::isSimulatedIdentifier($reference)))->toBeTrue()
        ->and(CounsellorPayout::query()->pluck('reference')->every(fn ($reference) => SimulatedPayments::isSimulatedIdentifier($reference)))->toBeTrue()
        ->and(OrganizationPayout::query()->pluck('reference')->every(fn ($reference) => SimulatedPayments::isSimulatedIdentifier($reference)))->toBeTrue();

    // The client: a paid, started therapy with access, and one still to pay -- both started while simulated.
    $client = ssfUser(SimulatedPaymentsDemoSeeder::CLIENT);
    $paid = Therapy::query()->where('name', SimulatedPaymentsDemoSeeder::PAID_THERAPY)->sole();
    $toPay = Therapy::query()->where('name', SimulatedPaymentsDemoSeeder::TO_PAY_THERAPY)->sole();
    EnsureStrictPaymentGateSatisfiedAction::new()->execute($paid, $client);
    expect(fn () => EnsureStrictPaymentGateSatisfiedAction::new()->execute($toPay, $client))->toThrow(PaymentRequiredException::class)
        ->and($paid->payments_simulated_at)->not->toBeNull()
        ->and(SimulatedPayments::appliesTo($toPay))->toBeTrue();

    // The refund request, waiting for an administrator.
    $request = ModelsRequest::query()->where('type', RequestTypeEnum::refund->value)->sole();
    expect($request->status)->toBe(RequestStatusEnum::pending->value)
        ->and($request->for->is_simulated)->toBeTrue()
        ->and($request->for->for->name)->toBe(SimulatedPaymentsDemoSeeder::REFUND_THERAPY)
        ->and(Refund::query()->count())->toBe(0);

    // The counsellor: a usable simulated destination, a past simulated payout, and GHS 225.00 ready to pay out.
    $counsellor = ssfUser(SimulatedPaymentsDemoSeeder::COUNSELLOR)->counsellor;
    $payout = CounsellorPayout::query()->where('counsellor_id', $counsellor->id)->sole();
    expect($counsellor->payoutAccount->is_simulated)->toBeTrue()
        ->and($payout->status)->toBe(CounsellorPayoutStatusEnum::succeeded->value)
        ->and($payout->amount)->toBe(13500)
        ->and((int) CounsellorEarning::query()->where('counsellor_id', $counsellor->id)->where('status', CounsellorEarningStatusEnum::pending->value)->sum('net_amount'))->toBe(22500);

    // The organisation: approved and usable simulated payout account, a simulated card, GHS 72.00 of shares ready, a
    // past simulated payout, a settled and an open simulated invoice.
    $organization = Organization::query()->where('name', SimulatedPaymentsDemoSeeder::ORGANIZATION)->sole();
    $account = $organization->payoutAccount()->sole();
    expect($account->status)->toBe(OrganizationPayoutAccountStatusEnum::approved->value)
        ->and($account->isUsableForPayouts())->toBeTrue()
        ->and($organization->paymentInstrument->is_simulated)->toBeTrue()
        ->and((int) OrganizationEarning::query()->where('organization_id', $organization->id)->where('status', OrganizationEarningStatusEnum::pending->value)->sum('amount'))->toBe(7200)
        ->and(OrganizationPayout::query()->where('organization_id', $organization->id)->sole())
        ->status->toBe(CounsellorPayoutStatusEnum::succeeded->value)->amount->toBe(7200)
        ->and(OrganizationInvoice::query()->where('organization_id', $organization->id)->orderBy('period_start')->pluck('status')->all())
        ->toBe([OrganizationInvoiceStatusEnum::settled->value, OrganizationInvoiceStatusEnum::open->value]);
});

test('after seeding, every admin Simulated section has something to show', function () {
    $this->withoutVite();
    Http::preventStrayRequests();
    Http::fake([]);
    $admin = ssfAdmin();
    ssfSeed();
    config(['payments.organization_revenue_share.enabled' => true]);

    $this->actingAs($admin)->get(route('administrator'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('stats.periods.all.current.simulatedMoney.revenue', fn ($revenue) => collect($revenue)->sum() > 0));

    $this->actingAs($admin)->get(route('administrator.payouts', ['tab' => 'simulated']))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('tab', 'simulated')
        ->where('simulatedPayoutHistory.data', fn ($rows) => count($rows) === 1)
        ->where('simulatedOrganizationPayouts.data', fn ($rows) => count($rows) === 1)
        ->where('simulatedPayableOrganizations.data', fn ($rows) => collect($rows)->pluck('name')->all() === [SimulatedPaymentsDemoSeeder::ORGANIZATION]
            && $rows[0]['available'] === 7200));

    $this->actingAs($admin)->get(route('administrator.refund_requests'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('simulatedRefundRequests.data', fn ($rows) => count($rows) === 1));

    $this->actingAs($admin)->get(route('administrator.organization_billing'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('simulatedInvoices.data', fn ($rows) => count($rows) === 2));
});

test('the demo seeder is safe to run twice', function () {
    Http::preventStrayRequests();
    Http::fake([]);
    ssfAdmin();

    ssfSeed();
    $counts = fn () => [User::query()->count(), Transaction::query()->count(), Organization::query()->count(), OrganizationInvoice::query()->count()];
    $first = $counts();
    ssfSeed();

    expect($counts())->toBe($first);
});

test('the demo seeder refuses outside local and testing without the override, and creates nobody', function (string $environment) {
    ssfForgetOverride();
    ssfAdmin();
    app()->detectEnvironment(fn () => $environment);

    $this->artisan('db:seed', ['--class' => SimulatedPaymentsDemoSeeder::class, '--force' => true])
        ->expectsOutputToContain('Not seeding: APP_ENV is '.$environment)
        ->assertSuccessful();

    expect(User::query()->where('username', 'like', 'simpay_demo_%')->exists())->toBeFalse()
        ->and(Transaction::query()->exists())->toBeFalse();
})->with(['production', 'staging']);

test('the demo seeder refuses on staging with the override when a Paystack key is live, and makes nothing', function (string $key, string $value) {
    ssfForgetOverride();
    putenv('ALLOW_DEMO_SEED=true');
    app()->detectEnvironment(fn () => 'staging');
    config([$key => $value]);
    ssfAdmin();

    try {
        $this->artisan('db:seed', ['--class' => SimulatedPaymentsDemoSeeder::class, '--force' => true])
            ->expectsOutputToContain('Not seeding the simulated payments demo')
            ->assertSuccessful();
    } finally {
        ssfForgetOverride();
    }

    expect(User::query()->where('username', 'like', 'simpay_demo_%')->exists())->toBeFalse()
        ->and(Transaction::query()->exists())->toBeFalse()
        ->and(Organization::query()->exists())->toBeFalse();
})->with([
    'live secret key' => ['services.paystack.secret_key', 'sk_live_ssf'],
    'live public key' => ['services.paystack.public_key', 'pk_live_ssf'],
]);

test('the demo seeder refuses with no administrator to approve the payout account, and makes nothing', function () {
    $this->artisan('db:seed', ['--class' => SimulatedPaymentsDemoSeeder::class, '--force' => true])
        ->expectsOutputToContain('it needs a platform administrator')
        ->assertSuccessful();

    expect(User::query()->exists())->toBeFalse()
        ->and(Transaction::query()->exists())->toBeFalse();
});

test('a step failing mid-seed rolls everything back and puts the switch, the clock and notifications back', function () {
    Http::preventStrayRequests();
    Http::fake([]);
    config(['queue.default' => 'database']);
    $admin = ssfAdmin();
    Organization::creating(fn () => throw new RuntimeException('ssf: failed mid-seed'));

    try {
        expect(fn () => ssfSeed())->toThrow(RuntimeException::class, 'ssf: failed mid-seed');
    } finally {
        Organization::flushEventListeners();
    }

    expect(config('payments.simulated'))->toBeFalse()
        ->and(config('payments.organization_revenue_share.enabled'))->toBeFalse()
        ->and(config('queue.default'))->toBe('database')
        ->and(Carbon::getTestNow())->toBeNull()
        ->and(User::query()->where('username', 'like', 'simpay_demo_%')->exists())->toBeFalse()
        ->and(Transaction::query()->exists())->toBeFalse()
        // The seeder's listener lets a later notification through (an event halted by false would return false).
        ->and(Event::until(new NotificationSending($admin, new Notification, 'mail')))->not->toBeFalse();
});
