<?php

use App\Actions\Admin\GetAdminToDoCountsAction;
use App\Actions\Admin\GetPlatformStatsAction;
use App\Enums\AdministratorTypeEnum;
use App\Enums\CounsellorEarningStatusEnum;
use App\Enums\CounsellorPayoutStatusEnum;
use App\Enums\OrganizationAdminRoleEnum;
use App\Enums\OrganizationEarningStatusEnum;
use App\Enums\OrganizationInvoiceStatusEnum;
use App\Enums\RefundStatusEnum;
use App\Enums\RequestTypeEnum;
use App\Enums\TherapyPaymentTypeEnum;
use App\Enums\TransactionStatusEnum;
use App\Http\Middleware\EnsureUserIsAdmin;
use App\Jobs\ProcessPaystackWebhookJob;
use App\Models\Administrator;
use App\Models\Counsellor;
use App\Models\CounsellorEarning;
use App\Models\CounsellorPayout;
use App\Models\CounsellorPayoutAccount;
use App\Models\GroupTherapy;
use App\Models\Organization;
use App\Models\OrganizationEarning;
use App\Models\OrganizationInvoice;
use App\Models\OrganizationPayout;
use App\Models\OrganizationPayoutAccount;
use App\Models\OrganizationPayoutAccountEvent;
use App\Models\Refund;
use App\Models\Request as RefundRequest;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use App\Notifications\OrganizationBillingSuspensionMayBeResolvedNotification;
use App\Notifications\OrganizationFinancedTransactionRefundedNotification;
use App\Notifications\OrganizationPayoutAccountAwaitingReviewNotification;
use App\Notifications\OrganizationPayoutAccountChangedNotification;
use App\Notifications\OrganizationPayoutFailedAdminNotification;
use App\Notifications\OrganizationPayoutStatusNotification;
use App\Notifications\OrganizationShareRefundedAfterPayoutNotification;
use App\Notifications\PayoutDestinationChangedNotification;
use App\Notifications\PayoutFailedNotification;
use App\Notifications\RefundedEarningNeedsManualReviewNotification;
use App\Notifications\RefundExecutionFailedNotification;
use App\Notifications\RefundFailedNotification;
use App\Notifications\RefundRequestedNotification;
use App\Notifications\RefundRequestRejectedNotification;
use App\Notifications\RefundStuckAdminNotification;
use App\Notifications\RefundSucceededNotification;
use App\Services\OrganizationPayoutService;
use App\Support\SimulatedPayments;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

// SCRUM-569 (SCRUM-561 M7): the admin finance pages while payments are simulated -- real figures and lists are real
// rows only, and simulated ones appear in their own "Simulated" section (the overview's platform money, the payouts
// page's Simulated tab, the refund requests page and the organisation billing page). Plus the paid-therapies audit, the
// Paystack webhook guard over every row type it can touch, and the one shared label on every simulated money email.
// Helpers are file-local and smaf-prefixed (--parallel).

beforeEach(function () {
    $this->withoutVite();
    config([
        'payments.simulated' => false,
        'services.paystack.secret_key' => 'sk_test_smaf', 'services.paystack.public_key' => 'pk_test_smaf',
        'settings.minimum_payout_amount.GHS' => 1000,
        'payments.organization_revenue_share.enabled' => true, 'payments.organization_payout_account.usable_after_hours' => 72,
    ]);
    Notification::fake();
    Bus::fake();
    Http::fake(['*' => Http::response(['status' => false, 'message' => 'smaf'], 500)]);
    Cache::flush();
    $this->travelTo(Carbon::parse('2026-12-18 12:00:00'));
});

function smafSwitch(bool $on): void
{
    config(['payments.simulated' => $on]);
}

function smafUser(): User
{
    return User::factory()->adult()->create(['email_verified_at' => now()]);
}

function smafAdmin(): User
{
    return User::factory()->adult()->has(Administrator::factory()->state(['type' => AdministratorTypeEnum::super->value]))->create(['email_verified_at' => now()]);
}

function smafCounsellor(): Counsellor
{
    return Counsellor::factory()->create(['user_id' => smafUser()->id]);
}

function smafPayment(bool $simulated, int $amount = 10000, array $attributes = []): Transaction
{
    $client = smafUser();
    $therapy = Therapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $client->id, 'counsellor_id' => smafCounsellor()->id]);

    return Transaction::factory()->create([
        'for_type' => Therapy::class, 'for_id' => $therapy->id, 'user_id' => $client->id,
        'reference' => $simulated ? SimulatedPayments::identifier() : 'smaf_'.Str::uuid(), 'amount' => $amount, 'currency' => 'GHS',
        'status' => TransactionStatusEnum::success->value, 'is_simulated' => $simulated, ...$attributes,
    ]);
}

// A verified provider with an owner and an approved GHS payout account past its wait (real or simulated).
function smafOrganization(string $name, bool $simulatedAccount): Organization
{
    $organization = Organization::factory()->create(['name' => $name, 'is_provider' => true, 'verified_at' => now()->subYear()]);
    $owner = smafUser();
    $organization->admins()->attach($owner->id, ['role' => OrganizationAdminRoleEnum::owner->value]);
    OrganizationPayoutAccount::factory()->approved(now()->subDays(10))->create([
        'organization_id' => $organization->id, 'currency' => 'GHS', 'revision' => 1, 'is_simulated' => $simulatedAccount, 'created_by_id' => $owner->id,
        'recipient_code' => $simulatedAccount ? SimulatedPayments::identifier('RCP_') : 'RCP_smaf_'.Str::random(6),
    ]);

    return $organization;
}

// A pending revenue share of a successful payment (real or simulated).
function smafShare(Organization $organization, int $amount, bool $simulated): OrganizationEarning
{
    $transaction = smafPayment($simulated);
    $earning = CounsellorEarning::factory()->create([
        'transaction_id' => $transaction->id, 'counsellor_id' => Therapy::query()->findOrFail($transaction->for_id)->counsellor_id,
        'gross_amount' => 10000, 'fee_amount' => 0, 'organization_share_amount' => $amount, 'net_amount' => 10000 - $amount, 'currency' => 'GHS',
        'revenue_share_organization_id' => $organization->id, 'status' => CounsellorEarningStatusEnum::pending->value, 'is_simulated' => $simulated,
    ]);

    return OrganizationEarning::factory()->create([
        'organization_id' => $organization->id, 'counsellor_earning_id' => $earning->id, 'amount' => $amount, 'base_amount' => 10000,
        'share_bps' => 2000, 'currency' => 'GHS', 'status' => OrganizationEarningStatusEnum::pending->value, 'is_simulated' => $simulated,
    ]);
}

function smafRefundRequest(Transaction $transaction): RefundRequest
{
    $request = new RefundRequest(['type' => RequestTypeEnum::refund->value, 'status' => 'PENDING', 'data' => ['reason' => 'Smaf.']]);
    $request->from()->associate($transaction->user);
    $request->for()->associate($transaction);
    $request->save();

    return $request;
}

function smafFailedRefund(bool $simulated): Refund
{
    $transaction = smafPayment($simulated);

    return Refund::factory()->create([
        'transaction_id' => $transaction->id, 'requested_by_id' => $transaction->user_id, 'amount' => 4000,
        'status' => RefundStatusEnum::failed->value, 'is_simulated' => $simulated,
    ]);
}

function smafStatsMoney(string $which = 'money'): array
{
    Cache::flush();

    return GetPlatformStatsAction::new()->execute(smafAdmin())['periods']['all']['current'][$which];
}

// ---- Platform stats (the admin overview) ----

test('platform money figures count real rows only, and simulated ones apart', function () {
    $real = smafPayment(false, 10000);
    $simulated = smafPayment(true, 7000);
    Refund::factory()->create(['transaction_id' => $real->id, 'amount' => 3000, 'status' => RefundStatusEnum::success->value]);
    Refund::factory()->create(['transaction_id' => $simulated->id, 'amount' => 2000, 'status' => RefundStatusEnum::success->value, 'is_simulated' => true]);
    CounsellorPayout::factory()->create(['counsellor_id' => smafCounsellor()->id, 'amount' => 5000, 'status' => CounsellorPayoutStatusEnum::succeeded->value]);
    CounsellorPayout::factory()->create(['counsellor_id' => smafCounsellor()->id, 'amount' => 4000, 'status' => CounsellorPayoutStatusEnum::succeeded->value, 'is_simulated' => true]);
    CounsellorEarning::factory()->create(['transaction_id' => $simulated->id, 'counsellor_id' => smafCounsellor()->id, 'fee_amount' => 500, 'waived_fee_amount' => 700, 'currency' => 'GHS', 'is_simulated' => true]);

    $money = smafStatsMoney();
    $simulatedMoney = smafStatsMoney('simulatedMoney');

    expect($money['revenue'])->toBe(['GHS' => 10000])
        ->and($money['refundsPaid'])->toBe(['GHS' => 3000])
        ->and($money['payoutsPaid'])->toBe(['GHS' => 5000])
        ->and($money['platformFees'])->toBe([])
        ->and(smafStatsMoney('commissionWaived')['total'])->toBe([])
        ->and($simulatedMoney['revenue'])->toBe(['GHS' => 7000])
        ->and($simulatedMoney['refundsPaid'])->toBe(['GHS' => 2000])
        ->and($simulatedMoney['payoutsPaid'])->toBe(['GHS' => 4000])
        ->and($simulatedMoney['platformFees'])->toBe(['GHS' => 500])
        ->and($simulatedMoney['commissionWaived'])->toBe(['GHS' => 700]);
});

test('a real server has no simulated platform money, and the overview page gets it apart', function () {
    smafPayment(false, 10000);

    expect(array_filter(smafStatsMoney('simulatedMoney')))->toBe([]);

    smafPayment(true, 7000);
    Cache::flush();

    $this->actingAs(smafAdmin())->get(route('administrator'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Admin/Overview')
        ->where('stats.periods.all.current.money.revenue', ['GHS' => 10000])
        ->where('stats.periods.all.current.simulatedMoney.revenue', ['GHS' => 7000]));
});

// ---- The payouts page ----

test('the payouts page lists real payouts in its tabs and simulated ones in the Simulated tab', function () {
    $real = CounsellorPayout::factory()->create(['counsellor_id' => smafCounsellor()->id, 'status' => CounsellorPayoutStatusEnum::succeeded->value]);
    $simulated = CounsellorPayout::factory()->create(['counsellor_id' => smafCounsellor()->id, 'status' => CounsellorPayoutStatusEnum::succeeded->value, 'is_simulated' => true, 'reference' => SimulatedPayments::identifier('payout_')]);
    $realOrg = OrganizationPayout::factory()->create();
    $simulatedOrg = OrganizationPayout::factory()->create(['is_simulated' => true, 'reference' => SimulatedPayments::identifier(OrganizationPayout::REFERENCE_PREFIX)]);
    $admin = smafAdmin();

    $this->actingAs($admin)->get(route('administrator.payouts'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('tabs', fn ($tabs) => collect($tabs)->pluck('key')->contains('simulated'))
        ->where('payoutHistory.data', fn ($rows) => collect($rows)->pluck('id')->all() === [$real->id])
        ->where('simulatedPayoutHistory', null));

    $this->actingAs($admin)->get(route('administrator.payouts', ['tab' => 'organisations']))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('organizationPayouts.data', fn ($rows) => collect($rows)->pluck('id')->all() === [$realOrg->id]));

    $this->actingAs($admin)->get(route('administrator.payouts', ['tab' => 'simulated']))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('tab', 'simulated')
        ->where('payoutHistory', null)
        ->where('simulatedPayoutHistory.data', fn ($rows) => collect($rows)->pluck('id')->all() === [$simulated->id] && $rows[0]['isSimulated'] === true)
        ->where('simulatedOrganizationPayouts.data', fn ($rows) => collect($rows)->pluck('id')->all() === [$simulatedOrg->id]));
});

test('the Simulated tab shows only while payments are simulated or once there is a simulated record', function () {
    CounsellorPayout::factory()->create(['counsellor_id' => smafCounsellor()->id]);
    $admin = smafAdmin();
    $hasTab = fn () => $this->actingAs($admin)->get(route('administrator.payouts'))->assertOk()
        ->viewData('page')['props']['tabs'];

    expect(collect($hasTab())->pluck('key')->contains('simulated'))->toBeFalse();

    // A simulated tab asked for on a real server falls back to the first tab.
    $this->actingAs($admin)->get(route('administrator.payouts', ['tab' => 'simulated']))->assertInertia(fn (Assert $page) => $page->where('tab', 'counsellors'));

    smafSwitch(true);
    expect(collect($hasTab())->pluck('key')->contains('simulated'))->toBeTrue();

    smafSwitch(false);
    smafShare(smafOrganization('Smaf Leftover', true), 3000, true);
    expect(collect($hasTab())->pluck('key')->contains('simulated'))->toBeTrue();
});

test('organisations to pay out: real balances in the real list, simulated ones in the Simulated tab, and Pay out only where it pays what is shown', function () {
    $realOrganization = smafOrganization('Smaf Real', false);
    smafShare($realOrganization, 6000, false);
    $simulatedOrganization = smafOrganization('Smaf Simulated', true);
    smafShare($simulatedOrganization, 4000, true);
    $admin = smafAdmin();
    $list = fn (string $prop, string $tab) => collect($this->actingAs($admin)->get(route('administrator.payouts', ['tab' => $tab]))->assertOk()
        ->viewData('page')['props'][$prop]['data'])->keyBy('name');

    // Payments real: the real balance can be paid; the simulated one is listed, labelled, never payable.
    $real = $list('payableOrganizations', 'organisations');
    $simulated = $list('simulatedPayableOrganizations', 'simulated');
    expect($real->keys()->all())->toBe(['Smaf Real'])
        ->and($real['Smaf Real']['available'])->toBe(6000)
        ->and($real['Smaf Real']['canStart'])->toBeTrue()
        ->and($real['Smaf Real']['payOutMessage'])->toBeNull()
        ->and($simulated->keys()->all())->toBe(['Smaf Simulated'])
        ->and($simulated['Smaf Simulated']['available'])->toBe(4000)
        ->and($simulated['Smaf Simulated']['simulated'])->toBeTrue()
        ->and($simulated['Smaf Simulated']['canStart'])->toBeFalse()
        ->and($simulated['Smaf Simulated']['payOutMessage'])->toBe(OrganizationPayoutService::ADMIN_SIMULATED_NOT_PAYABLE);

    // Payments simulated: the other way round -- Pay out would run a simulated payout, so only the simulated row has it.
    smafSwitch(true);
    $real = $list('payableOrganizations', 'organisations');
    $simulated = $list('simulatedPayableOrganizations', 'simulated');
    expect($real['Smaf Real']['canStart'])->toBeFalse()
        ->and($real['Smaf Real']['payOutMessage'])->toBe(OrganizationPayoutService::ADMIN_REAL_WHILE_SIMULATED)
        ->and($simulated['Smaf Simulated']['canStart'])->toBeTrue()
        ->and($simulated['Smaf Simulated']['payOutMessage'])->toBeNull();
});

test('a simulated balance whose payout account is a real one says so and is not payable', function () {
    smafSwitch(true);
    smafShare(smafOrganization('Smaf Mismatch', false), 4000, true);

    $row = $this->actingAs(smafAdmin())->get(route('administrator.payouts', ['tab' => 'simulated']))->assertOk()
        ->viewData('page')['props']['simulatedPayableOrganizations']['data'][0];

    expect($row['canStart'])->toBeFalse()
        ->and($row['payOutMessage'])->toBe(__('organizations.payouts.account_real_while_simulated'));
});

test('an administrator\'s Pay out runs the kind of payout shown, and is refused if the switch changed since', function () {
    $organization = smafOrganization('Smaf Payout', true);
    smafShare($organization, 4000, true);
    $admin = smafAdmin();
    smafSwitch(true);

    // Pressed on the real list (an old page) while payments are simulated: refused, nothing claimed.
    $this->actingAs($admin)->from(route('administrator.payouts'))
        ->post(route('admin.organization_payouts.store', ['organizationId' => $organization->id]), ['simulated' => false])
        ->assertSessionHasErrors(['alert' => SimulatedPayments::SWITCH_CHANGED]);
    expect(OrganizationPayout::query()->exists())->toBeFalse();

    // Pressed on the Simulated tab: a simulated payout of the simulated balance.
    $this->actingAs($admin)->from(route('administrator.payouts'))
        ->post(route('admin.organization_payouts.store', ['organizationId' => $organization->id]), ['simulated' => true])
        ->assertSessionHasNoErrors();
    expect(OrganizationPayout::query()->sole()->only(['amount', 'is_simulated']))->toBe(['amount' => 4000, 'is_simulated' => true]);
});

// SCRUM-569 review (security L1/L2): both payout triggers carry the kind of balance the page showed, and refuse (409)
// before anything is claimed when the switch no longer matches it -- in both directions.
test('an organisation payout is refused when the page showed the other kind of balance, either way, and needs the field', function (bool $switchOn) {
    $organization = smafOrganization('Smaf Guard', $switchOn);
    smafShare($organization, 4000, false);
    smafShare($organization, 4000, true);
    smafSwitch($switchOn);
    $admin = smafAdmin();
    $url = route('admin.organization_payouts.store', ['organizationId' => $organization->id]);

    $this->actingAs($admin)->postJson($url, ['simulated' => ! $switchOn])->assertStatus(409)->assertJson(['message' => SimulatedPayments::SWITCH_CHANGED]);
    $this->actingAs($admin)->postJson($url)->assertStatus(422)->assertJsonValidationErrors('simulated');
    $this->actingAs($admin)->postJson($url, ['simulated' => 'perhaps'])->assertStatus(422)->assertJsonValidationErrors('simulated');

    expect(OrganizationPayout::query()->exists())->toBeFalse()
        ->and(OrganizationEarning::query()->where('status', OrganizationEarningStatusEnum::pending->value)->count())->toBe(2);
})->with(['payments real' => false, 'payments simulated' => true]);

test('an owner\'s Withdraw is refused when the dashboard showed the other kind of balance, either way, and needs the field', function (bool $switchOn) {
    $organization = smafOrganization('Smaf Owner', $switchOn);
    smafShare($organization, 4000, false);
    smafShare($organization, 4000, true);
    smafSwitch($switchOn);
    $owner = $organization->admins()->firstOrFail();
    $url = route('organizations.payouts.store', ['organizationId' => $organization->id]);

    $this->actingAs($owner)->postJson($url, ['simulated' => ! $switchOn])->assertStatus(409)->assertJson(['message' => SimulatedPayments::SWITCH_CHANGED]);
    $this->actingAs($owner)->postJson($url)->assertStatus(422)->assertJsonValidationErrors('simulated');

    expect(OrganizationPayout::query()->exists())->toBeFalse()
        ->and(OrganizationEarning::query()->where('status', OrganizationEarningStatusEnum::pending->value)->count())->toBe(2);

    // The kind the dashboard showed goes through.
    $this->actingAs($owner)->post($url, ['simulated' => $switchOn])->assertSessionHasNoErrors();
    expect(OrganizationPayout::query()->sole()->only(['amount', 'is_simulated']))->toBe(['amount' => 4000, 'is_simulated' => $switchOn]);
})->with(['payments real' => false, 'payments simulated' => true]);

test('a counsellor payout is refused when the page showed the other kind of balance, either way, and needs the field', function (bool $switchOn) {
    $counsellor = smafCounsellor();
    CounsellorPayoutAccount::factory()->create([
        'counsellor_id' => $counsellor->id, 'currency' => 'GHS', 'is_simulated' => $switchOn,
        'recipient_code' => $switchOn ? SimulatedPayments::identifier('RCP_') : 'RCP_smaf_'.Str::random(6),
    ]);
    foreach ([false, true] as $simulated) {
        CounsellorEarning::factory()->create([
            'transaction_id' => smafPayment($simulated)->id, 'counsellor_id' => $counsellor->id, 'gross_amount' => 5000, 'fee_amount' => 0,
            'net_amount' => 5000, 'currency' => 'GHS', 'status' => CounsellorEarningStatusEnum::pending->value, 'is_simulated' => $simulated,
        ]);
    }
    smafSwitch($switchOn);
    $admin = smafAdmin();

    // The counsellor's own Withdraw, and an administrator on their behalf.
    foreach ([[$counsellor->user, []], [$admin, ['counsellorId' => $counsellor->id]]] as [$user, $data]) {
        $this->actingAs($user)->postJson(route('payout.trigger'), [...$data, 'simulated' => ! $switchOn])
            ->assertStatus(409)->assertJson(['message' => SimulatedPayments::SWITCH_CHANGED]);
        $this->actingAs($user)->postJson(route('payout.trigger'), $data)->assertStatus(422)->assertJsonValidationErrors('simulated');
    }

    expect(CounsellorPayout::query()->exists())->toBeFalse()
        ->and(CounsellorEarning::query()->where('status', CounsellorEarningStatusEnum::pending->value)->count())->toBe(2);

    // The kind the page showed goes through.
    $this->actingAs($counsellor->user)->post(route('payout.trigger'), ['simulated' => $switchOn])->assertSessionHasNoErrors();
    expect(CounsellorPayout::query()->sole()->is_simulated)->toBe($switchOn);
})->with(['payments real' => false, 'payments simulated' => true]);

// SCRUM-569 review (security): the pages refuse anyone but an administrator, so no simulated list reaches them.
test('a non-administrator gets none of the admin finance pages or their simulated lists', function (string $route, array $params) {
    smafSwitch(true);
    smafRefundRequest(smafPayment(true));
    CounsellorPayout::factory()->create(['counsellor_id' => smafCounsellor()->id, 'is_simulated' => true, 'reference' => SimulatedPayments::identifier('payout_')]);

    foreach ([smafUser(), smafCounsellor()->user] as $user) {
        $response = $this->actingAs($user)->get(route($route, $params));

        // Sent home with the admin-only message: no page, so none of its lists.
        $response->assertRedirect(route('home'))->assertSessionHas('message', EnsureUserIsAdmin::MESSAGE);
    }
})->with([
    'payouts, Simulated tab' => ['administrator.payouts', ['tab' => 'simulated']],
    'refund requests' => ['administrator.refund_requests', []],
    'organisation billing' => ['administrator.organization_billing', []],
]);

// ---- The refund requests page ----

test('the refund requests page lists real requests and failed refunds, and simulated ones in their own section', function () {
    $realRequest = smafRefundRequest(smafPayment(false));
    $simulatedRequest = smafRefundRequest(smafPayment(true));
    $realFailed = smafFailedRefund(false);
    $simulatedFailed = smafFailedRefund(true);

    $this->actingAs(smafAdmin())->get(route('administrator.refund_requests'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('refundRequests.data', fn ($rows) => collect($rows)->pluck('id')->all() === [$realRequest->id])
        ->where('failedRefunds.data', fn ($rows) => collect($rows)->pluck('id')->all() === [$realFailed->id])
        ->where('simulatedRefundRequests.data', fn ($rows) => collect($rows)->pluck('id')->all() === [$simulatedRequest->id])
        ->where('simulatedFailedRefunds.data', fn ($rows) => collect($rows)->pluck('id')->all() === [$simulatedFailed->id] && $rows[0]['isSimulated'] === true));
});

test('a real server\'s refund requests page has no Simulated section', function () {
    smafRefundRequest(smafPayment(false));

    $this->actingAs(smafAdmin())->get(route('administrator.refund_requests'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('simulatedRefundRequests', null)
        ->where('simulatedFailedRefunds', null));

    smafSwitch(true);
    $this->actingAs(smafAdmin())->get(route('administrator.refund_requests'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('simulatedRefundRequests.data', []));
});

// ---- The organisation billing page ----

test('organisation billing lists real billing problems, and simulated invoices in their own section', function () {
    $real = smafOrganization('Smaf Billing Real', false);
    $realInvoice = OrganizationInvoice::factory()->create(['organization_id' => $real->id, 'status' => OrganizationInvoiceStatusEnum::failed->value, 'amount' => 5000]);
    $simulatedOnly = smafOrganization('Smaf Billing Simulated', true);
    $failedSimulated = OrganizationInvoice::factory()->create(['organization_id' => $simulatedOnly->id, 'status' => OrganizationInvoiceStatusEnum::failed->value, 'amount' => 3000, 'is_simulated' => true]);
    $settledSimulated = OrganizationInvoice::factory()->create([
        'organization_id' => $simulatedOnly->id, 'status' => OrganizationInvoiceStatusEnum::settled->value, 'amount' => 2000, 'is_simulated' => true,
        'period_start' => now()->subMonthsNoOverflow(2)->startOfMonth()->toDateString(), 'period_end' => now()->subMonthsNoOverflow(2)->endOfMonth()->toDateString(),
    ]);
    $admin = smafAdmin();

    $this->actingAs($admin)->get(route('administrator.organization_billing'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('organizations.data', fn ($rows) => collect($rows)->pluck('id')->all() === [$real->id] && $rows[0]['latestFailedInvoice']['id'] === $realInvoice->id)
        ->where('simulatedInvoices.data', fn ($rows) => collect($rows)->pluck('id')->all() === [$failedSimulated->id, $settledSimulated->id]
            && $rows[0]['canRetry'] === true && $rows[1]['canRetry'] === false));

    // The to-do list counts the real billing problem only.
    expect(collect(GetAdminToDoCountsAction::new()->execute($admin))->firstWhere('key', 'organizationBilling')['count'])->toBe(1);

    // Organization::latestFailedInvoice() is real-only, so the organisation's own admin page (and the organisations
    // list's "failed invoice" flag) ignore a failed simulated invoice.
    $show = fn (Organization $organization) => (fn (array $props) => $props['data'] ?? $props)(
        $this->actingAs($admin)->get(route('administrator.organizations.show', ['organization' => $organization->id]))->assertOk()->viewData('page')['props']['organization']
    );
    expect($show($simulatedOnly)['billing']['latestFailedInvoice'])->toBeNull()
        ->and($show($real)['billing']['latestFailedInvoice']['amount'])->toBe(5000);
});

test('a real server\'s organisation billing page has no Simulated section', function () {
    $this->actingAs(smafAdmin())->get(route('administrator.organization_billing'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('simulatedInvoices', null));
});

// ---- The paid-therapies audit ----

test('the paid-therapies audit lists simulated therapies apart and does not count them', function () {
    $owner = smafUser();
    $simulated = GroupTherapy::factory()->create([
        'name' => 'Smaf Simulated Group', 'payment_type' => TherapyPaymentTypeEnum::paid->value, 'payment_data' => ['amount' => 100],
        'payments_simulated_at' => now()->subDay(), 'addedby_type' => User::class, 'addedby_id' => $owner->id,
    ]);

    $this->artisan('payments:audit-paid-therapies')
        ->expectsOutputToContain('No paid therapy or group therapy is missing its payment settings.')
        ->expectsOutputToContain('Simulated: 1 started while payments were simulated')
        ->expectsOutputToContain('Smaf Simulated Group')
        ->assertExitCode(0);

    Therapy::factory()->create([
        'name' => 'Smaf Real Therapy', 'payment_type' => TherapyPaymentTypeEnum::paid->value, 'payment_data' => ['amount' => 100],
        'addedby_type' => User::class, 'addedby_id' => $owner->id,
    ]);

    $this->artisan('payments:audit-paid-therapies')
        ->expectsOutputToContain('Smaf Real Therapy')
        ->expectsOutputToContain('1 record(s) need their owner')
        ->assertExitCode(1);

    expect($simulated->exists)->toBeTrue();
});

// ---- The Paystack webhook ----

test('a Paystack transfer event never changes a simulated counsellor or organisation payout, and still records a real one', function () {
    Log::spy();
    $simulated = CounsellorPayout::factory()->create(['counsellor_id' => smafCounsellor()->id, 'is_simulated' => true, 'reference' => SimulatedPayments::identifier('payout_')]);
    $simulatedOrg = OrganizationPayout::factory()->create(['is_simulated' => true, 'reference' => SimulatedPayments::identifier(OrganizationPayout::REFERENCE_PREFIX)]);
    $real = CounsellorPayout::factory()->create(['counsellor_id' => smafCounsellor()->id]);
    // Run here, not dispatched: the bus is faked for this file.
    $event = fn ($payout, string $name = 'transfer.failed') => (new ProcessPaystackWebhookJob(['event' => $name, 'data' => [
        'reference' => $payout->reference, 'amount' => $payout->amount, 'currency' => $payout->currency, 'reason' => 'smaf',
    ]]))->handle();

    $event($simulated);
    $event($simulated, 'transfer.success');
    $event($simulatedOrg);
    $event($simulatedOrg, 'transfer.success');

    expect($simulated->refresh()->status)->toBe(CounsellorPayoutStatusEnum::pending->value)
        ->and($simulated->statusHistories()->count())->toBe(0)
        ->and($simulatedOrg->refresh()->status)->toBe(CounsellorPayoutStatusEnum::pending->value);
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context) => $message === 'A Paystack webhook named a simulated counsellor payout -- ignored.' && $context['id'] === $simulated->id);
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context) => $message === 'A Paystack webhook named a simulated organization payout -- ignored.' && $context['id'] === $simulatedOrg->id);

    $event($real);
    expect($real->refresh()->status)->toBe(CounsellorPayoutStatusEnum::failed->value);
});

test('a Paystack charge or refund event never changes a simulated organisation charge, invoice settlement or refund', function () {
    $organization = smafOrganization('Smaf Webhook', true);
    $invoice = OrganizationInvoice::factory()->create(['organization_id' => $organization->id, 'status' => OrganizationInvoiceStatusEnum::pending->value, 'amount' => 3000, 'is_simulated' => true]);
    $settlement = Transaction::factory()->create([
        'for_type' => OrganizationInvoice::class, 'for_id' => $invoice->id, 'organization_id' => $organization->id,
        'reference' => SimulatedPayments::identifier('org_settlement_'), 'amount' => 3000, 'is_simulated' => true,
    ]);
    $charge = smafPayment(true, 2500, ['status' => TransactionStatusEnum::pending->value, 'organization_id' => $organization->id, 'reference' => SimulatedPayments::identifier('org_charge_')]);

    foreach ([$settlement, $charge] as $transaction) {
        (new ProcessPaystackWebhookJob(['event' => 'charge.success', 'data' => ['reference' => $transaction->reference, 'amount' => $transaction->amount, 'currency' => 'GHS']]))->handle();
        expect($transaction->refresh()->status)->toBe(TransactionStatusEnum::pending->value);
    }
    expect($invoice->refresh()->status)->toBe(OrganizationInvoiceStatusEnum::pending->value);

    // A simulated refund is ignored by its own flag too, even named through a real payment (a bad record).
    $realPayment = smafPayment(false);
    $refund = Refund::factory()->create(['transaction_id' => $realPayment->id, 'amount' => $realPayment->amount, 'status' => RefundStatusEnum::pending->value, 'is_simulated' => true]);
    (new ProcessPaystackWebhookJob(['event' => 'refund.processed', 'data' => ['transaction_reference' => $realPayment->reference, 'status' => 'processed']]))->handle();

    expect($refund->refresh()->status)->toBe(RefundStatusEnum::pending->value);
});

// ---- The one label on every simulated money email ----

/**
 * Every money email, built for a simulated record and for a real one.
 *
 * @return array<string, Closure(bool): array{0: object, 1: User}>
 */
function smafEmails(): array
{
    $refund = function (bool $simulated, string $status = RefundStatusEnum::success->value): Refund {
        $payment = smafPayment($simulated);

        return Refund::factory()->create(['transaction_id' => $payment->id, 'requested_by_id' => $payment->user_id, 'amount' => 4000, 'status' => $status, 'is_simulated' => $simulated]);
    };
    $payout = fn (bool $simulated) => CounsellorPayout::factory()->create(['counsellor_id' => smafCounsellor()->id, 'is_simulated' => $simulated, 'status' => CounsellorPayoutStatusEnum::failed->value]);
    $organizationPayout = fn (bool $simulated) => OrganizationPayout::factory()->create(['is_simulated' => $simulated, 'status' => CounsellorPayoutStatusEnum::succeeded->value]);
    $account = fn (bool $simulated) => OrganizationPayoutAccount::factory()->create(['is_simulated' => $simulated]);

    return [
        'counsellor payout failed' => fn (bool $simulated) => new PayoutFailedNotification($payout($simulated), 'smaf'),
        'organisation payout status' => fn (bool $simulated) => new OrganizationPayoutStatusNotification($organizationPayout($simulated)),
        'organisation payout failed (administrators)' => fn (bool $simulated) => new OrganizationPayoutFailedAdminNotification($organizationPayout($simulated), 1000, 0, true),
        'refund succeeded' => fn (bool $simulated) => new RefundSucceededNotification($refund($simulated)),
        'refund failed' => fn (bool $simulated) => new RefundFailedNotification($refund($simulated, RefundStatusEnum::failed->value)),
        'refund failed (administrators)' => fn (bool $simulated) => new RefundExecutionFailedNotification($refund($simulated, RefundStatusEnum::failed->value), 'smaf'),
        'refund stuck (administrators)' => fn (bool $simulated) => new RefundStuckAdminNotification($refund($simulated, RefundStatusEnum::pending->value)),
        'refund requested (administrators)' => fn (bool $simulated) => new RefundRequestedNotification(smafRefundRequest(smafPayment($simulated))),
        'refund request rejected' => fn (bool $simulated) => new RefundRequestRejectedNotification(smafRefundRequest(smafPayment($simulated))),
        'refunded earning needs manual review (administrators)' => fn (bool $simulated) => new RefundedEarningNeedsManualReviewNotification(smafPayment($simulated), []),
        'organisation-financed payment refunded' => fn (bool $simulated) => new OrganizationFinancedTransactionRefundedNotification(smafPayment($simulated), false),
        'organisation share refunded after payout' => fn (bool $simulated) => new OrganizationShareRefundedAfterPayoutNotification(Organization::factory()->create()->id, [], $simulated),
        'suspended organisation invoice settled (administrators)' => fn (bool $simulated) => new OrganizationBillingSuspensionMayBeResolvedNotification(OrganizationInvoice::factory()->create(['is_simulated' => $simulated])),
        // Approved: an added or changed account is a security alert, its label after the warning (tested on its own).
        'organisation payout account approved' => function (bool $simulated) use ($account) {
            $payoutAccount = $account($simulated);

            return new OrganizationPayoutAccountChangedNotification($payoutAccount->organization, $payoutAccount, OrganizationPayoutAccountEvent::APPROVED);
        },
        'organisation payout account needs review (administrators)' => function (bool $simulated) use ($account) {
            $payoutAccount = $account($simulated);

            return new OrganizationPayoutAccountAwaitingReviewNotification($payoutAccount->organization, $payoutAccount, true);
        },
    ];
}

test('every simulated money email carries the one shared label, and a real one does not', function (string $email) {
    // A counsellor, as the payout-destination email is addressed to one (getName()); every other email reads `name`.
    $recipient = fn () => Counsellor::factory()->create(['user_id' => smafAdmin()->id]);

    /** @var MailMessage $simulated */
    $simulated = smafEmails()[$email](true)->toMail($recipient());
    $real = smafEmails()[$email](false)->toMail($recipient());

    expect($simulated->subject)->toStartWith(SimulatedPayments::MAIL_SUBJECT_PREFIX)
        // The prefix says it; the rest of the subject doesn't say it again (QA: "[Simulated] Simulated ...").
        ->and(substr_count(strtolower($simulated->subject), 'simulated'))->toBe(1)
        ->and($simulated->introLines[0])->toBe(SimulatedPayments::MAIL_NOTICE)
        ->and($real->subject)->not->toContain('Simulated')
        ->and($real->introLines)->not->toContain(SimulatedPayments::MAIL_NOTICE);
})->with(array_keys(smafEmails()));

// SCRUM-569 review (security L3): a takeover alert keeps its warning first; the simulated label comes after it and says
// the change itself is real, never that the email can be ignored.
test('a simulated payout destination change still leads with the takeover warning', function () {
    $counsellor = smafCounsellor();
    $simulated = (new PayoutDestinationChangedNotification(true))->toMail($counsellor);
    $real = (new PayoutDestinationChangedNotification(false))->toMail($counsellor);
    $warning = fn (MailMessage $mail) => collect($mail->introLines)->search(fn (string $line) => str_starts_with($line, 'If you did NOT make this change'));

    expect($simulated->subject)->toBe(SimulatedPayments::MAIL_SUBJECT_PREFIX.'Your Payout Destination Was Changed')
        ->and($warning($simulated))->toBe(1)
        ->and($simulated->introLines)->not->toContain(SimulatedPayments::MAIL_NOTICE)
        ->and(array_search(SimulatedPayments::SECURITY_MAIL_NOTICE, $simulated->introLines, true))->toBeGreaterThan($warning($simulated))
        ->and(SimulatedPayments::SECURITY_MAIL_NOTICE)->toContain('The change itself is real')
        ->and($real->subject)->toBe('Your Payout Destination Was Changed')
        ->and($warning($real))->toBe(1)
        ->and($real->introLines)->not->toContain(SimulatedPayments::SECURITY_MAIL_NOTICE);
});

// SCRUM-569 review (security): an organisation payout account added or changed is a takeover-style alert too -- its
// warning comes before the simulated label; an approval or rejection keeps the label first.
test('a simulated organisation payout account change still leads with its warning', function (string $event, bool $alert) {
    $account = OrganizationPayoutAccount::factory()->create(['is_simulated' => true]);
    $lines = (new OrganizationPayoutAccountChangedNotification($account->organization, $account, $event))->toMail(smafUser())->introLines;
    $warning = collect($lines)->search(fn (string $line) => str_starts_with($line, 'If you did not expect this change'));

    if ($alert) {
        expect($warning)->toBe(1)
            ->and($lines)->not->toContain(SimulatedPayments::MAIL_NOTICE)
            ->and(array_search(SimulatedPayments::SECURITY_MAIL_NOTICE, $lines, true))->toBeGreaterThan($warning);
    } else {
        expect($lines[0])->toBe(SimulatedPayments::MAIL_NOTICE)->and($warning)->toBeFalse();
    }
})->with([
    'added' => [OrganizationPayoutAccountEvent::CREATED, true],
    'changed' => [OrganizationPayoutAccountEvent::CHANGED, true],
    'approved' => [OrganizationPayoutAccountEvent::APPROVED, false],
]);

// SCRUM-569 review: a simulated refund email says "no money moved" once -- in the shared label -- and its own line
// only adds what the label doesn't.
test('the simulated refund emails say no money moved only once', function () {
    $payment = smafPayment(true);
    $refund = Refund::factory()->create(['transaction_id' => $payment->id, 'requested_by_id' => $payment->user_id, 'amount' => 4000, 'status' => RefundStatusEnum::success->value, 'is_simulated' => true]);
    $admin = smafAdmin();
    $moneyLines = fn (MailMessage $mail) => collect([...$mail->introLines, ...$mail->outroLines])
        ->filter(fn (string $line) => preg_match('/no (real )?money|nothing (was|is) sent to Paystack/i', $line) === 1)->values()->all();

    expect($moneyLines((new RefundSucceededNotification($refund))->toMail($payment->user)))->toBe([SimulatedPayments::MAIL_NOTICE])
        ->and($moneyLines((new RefundRequestedNotification(smafRefundRequest($payment)))->toMail($admin)))->toBe([SimulatedPayments::MAIL_NOTICE])
        ->and((new RefundSucceededNotification($refund))->toMail($payment->user)->introLines)->toContain(SimulatedPayments::REFUND_NOTICE);
});

test('a simulated organisation payout\'s email subject says "simulated" once, and its notification centre title is unchanged', function () {
    $owner = smafUser();
    $sent = new OrganizationPayoutStatusNotification(OrganizationPayout::factory()->create(['is_simulated' => true, 'status' => CounsellorPayoutStatusEnum::succeeded->value]));
    $failed = new OrganizationPayoutStatusNotification(OrganizationPayout::factory()->create(['is_simulated' => true, 'status' => CounsellorPayoutStatusEnum::failed->value]));

    expect($sent->toMail($owner)->subject)->toBe('[Simulated] Organisation payout: not sent')
        ->and($failed->toMail($owner)->subject)->toBe('[Simulated] An organisation payout failed')
        ->and(OrganizationPayoutStatusNotification::present($sent->toArray($owner))->title)->toBe('Simulated organisation payout: not sent');
});

test('the label is added once, however often it is applied', function () {
    $mail = (new MailMessage)->subject('Smaf')->line('First.');

    SimulatedPayments::labelMail(SimulatedPayments::labelMail($mail, true), true);

    expect($mail->subject)->toBe(SimulatedPayments::MAIL_SUBJECT_PREFIX.'Smaf')
        ->and($mail->introLines)->toBe([SimulatedPayments::MAIL_NOTICE, 'First.'])
        ->and(SimulatedPayments::labelMail((new MailMessage)->subject('Real'), false)->subject)->toBe('Real');
});
