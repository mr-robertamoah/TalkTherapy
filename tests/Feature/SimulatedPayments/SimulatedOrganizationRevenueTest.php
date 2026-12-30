<?php

use App\Actions\Organization\GetOrganizationRevenueSummaryAction;
use App\Actions\Organization\Payout\RecordOrganizationPayoutStatusAction;
use App\DTOs\OrganizationDTO;
use App\Enums\AdministratorTypeEnum;
use App\Enums\CounsellorEarningStatusEnum;
use App\Enums\CounsellorPayoutStatusEnum;
use App\Enums\CounsellorPayoutStatusSourceEnum;
use App\Enums\OrganizationAdminRoleEnum;
use App\Enums\OrganizationEarningStatusEnum;
use App\Enums\TransactionStatusEnum;
use App\Jobs\ProcessOrganizationPayoutJob;
use App\Models\Administrator;
use App\Models\Counsellor;
use App\Models\CounsellorEarning;
use App\Models\Organization;
use App\Models\OrganizationEarning;
use App\Models\OrganizationPayout;
use App\Models\OrganizationPayoutAccount;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use App\Notifications\OrganizationPayoutFailedAdminNotification;
use App\Notifications\OrganizationPayoutStatusNotification;
use App\Support\PaystackTransferOutcome;
use App\Support\SimulatedPayments;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

// SCRUM-567 (SCRUM-561 M5): an organisation's revenue share and its payouts while payments are simulated. Balances are
// split into real and simulated (the revenue page shows the simulated ones in their own labelled section; the dashboard
// shows the one Withdraw would pay out), simulated rows are labelled in the lists, a simulated payout runs through M3's
// transfer step to "Simulated: not sent" with no Paystack call, and a failed simulated payout tells the organisation,
// labelled, and never the platform administrators. Helpers are file-local and sor-prefixed (--parallel).

beforeEach(function () {
    $this->withoutVite();
    config([
        'payments.simulated' => false,
        'services.paystack.secret_key' => 'sk_test_sor', 'services.paystack.public_key' => 'pk_test_sor',
        'settings.minimum_payout_amount.GHS' => 1000,
        'payments.organization_revenue_share.enabled' => true, 'payments.organization_payout_account.usable_after_hours' => 72,
    ]);
    Notification::fake();
    $this->travelTo(Carbon::parse('2026-12-18 12:00:00'));
});

function sorSwitch(bool $on): void
{
    config(['payments.simulated' => $on]);
}

function sorUser(): User
{
    return User::factory()->adult()->create(['email_verified_at' => now()]);
}

// A verified provider with an owner, a (non-owner) admin and an approved GHS payout account past its wait, real or
// simulated.
function sorOrganization(bool $simulatedAccount): array
{
    $organization = Organization::factory()->create(['name' => 'Sor Organisation', 'is_provider' => true, 'verified_at' => now()->subYear()]);
    $owner = sorUser();
    $admin = sorUser();
    $organization->admins()->attach($owner->id, ['role' => OrganizationAdminRoleEnum::owner->value]);
    $organization->admins()->attach($admin->id, ['role' => OrganizationAdminRoleEnum::admin->value]);
    $account = OrganizationPayoutAccount::factory()->approved(now()->subDays(10))->create([
        'organization_id' => $organization->id, 'currency' => 'GHS', 'revision' => 1, 'is_simulated' => $simulatedAccount, 'created_by_id' => $owner->id,
        'recipient_code' => $simulatedAccount ? SimulatedPayments::identifier('RCP_') : 'RCP_sor_org',
    ]);

    return [$organization, $owner, $admin, $account];
}

// A pending share of a successful payment (real or simulated) to $counsellor, made directly as checkout would.
function sorShare(Organization $organization, int $amount, bool $simulated, ?Counsellor $counsellor = null, array $attributes = []): OrganizationEarning
{
    $counsellor ??= Counsellor::factory()->create(['user_id' => sorUser()->id, 'name' => 'Dr. Sor']);
    $therapy = Therapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => sorUser()->id, 'counsellor_id' => $counsellor->id]);
    $transaction = Transaction::factory()->create([
        'for_type' => Therapy::class, 'for_id' => $therapy->id,
        'reference' => $simulated ? SimulatedPayments::identifier() : 'sor_'.Str::uuid(), 'amount' => 10000, 'currency' => 'GHS',
        'status' => TransactionStatusEnum::success->value, 'is_simulated' => $simulated,
    ]);
    $earning = CounsellorEarning::factory()->create([
        'transaction_id' => $transaction->id, 'counsellor_id' => $counsellor->id, 'gross_amount' => 10000, 'fee_amount' => 0,
        'organization_share_amount' => $amount, 'net_amount' => 10000 - $amount, 'currency' => 'GHS',
        'revenue_share_organization_id' => $organization->id, 'status' => CounsellorEarningStatusEnum::pending->value, 'is_simulated' => $simulated,
    ]);

    return OrganizationEarning::factory()->create([
        'organization_id' => $organization->id, 'counsellor_earning_id' => $earning->id, 'transaction_id' => $transaction->id,
        'counsellor_id' => $counsellor->id, 'amount' => $amount, 'base_amount' => 10000, 'share_bps' => 2000, 'currency' => 'GHS',
        'status' => OrganizationEarningStatusEnum::pending->value, 'is_simulated' => $simulated, ...$attributes,
    ]);
}

function sorSummary(Organization $organization, User $user): array
{
    return GetOrganizationRevenueSummaryAction::new()->execute(OrganizationDTO::new()->fromArray(['user' => $user, 'organization' => $organization]));
}

function sorBalance(int $available, int $paidOut = 0): array
{
    return ['currency' => 'GHS', 'available' => $available, 'waiting' => 0, 'inPayout' => 0, 'paidOut' => $paidOut, 'reversed' => 0];
}

// --- the revenue page -------------------------------------------------------------------------------------------------

test('the revenue summary keeps real and simulated balances apart', function (bool $switchOn) {
    sorSwitch($switchOn);
    [$organization, $owner] = sorOrganization(simulatedAccount: $switchOn);
    sorShare($organization, 2000, simulated: false);
    sorShare($organization, 3000, simulated: true);
    sorShare($organization, 500, simulated: true, attributes: ['status' => OrganizationEarningStatusEnum::paidOut->value]);

    $summary = sorSummary($organization, $owner);

    expect($summary['balances'])->toBe([sorBalance(2000)])
        ->and($summary['simulatedBalances'])->toBe([sorBalance(3000, paidOut: 500)])
        ->and($summary['simulatedPayable'])->toBe($switchOn)
        ->and($summary['accountKindMismatch'])->toBeFalse();
})->with(['switch on' => true, 'switch off' => false]);

test('the revenue summary says when the payout account is the other kind, as the dashboard does', function (bool $switchOn) {
    sorSwitch($switchOn);
    [$organization, $owner] = sorOrganization(simulatedAccount: ! $switchOn);
    sorShare($organization, 3000, simulated: true);

    expect(sorSummary($organization, $owner)['accountKindMismatch'])->toBeTrue();
})->with(['switch on, real account' => true, 'switch off, simulated account' => false]);

test('with no simulated shares the summary has no simulated section', function () {
    [$organization, $owner] = sorOrganization(simulatedAccount: false);
    sorShare($organization, 2000, simulated: false);

    expect(sorSummary($organization, $owner)['simulatedBalances'])->toBe([]);
});

test('the revenue page labels simulated earnings and payouts, never adding a simulated share to a real total', function () {
    [$organization, , $admin] = sorOrganization(simulatedAccount: true);
    $counsellor = Counsellor::factory()->create(['user_id' => sorUser()->id, 'name' => 'Dr. Sor Same']);
    // The same month, counsellor, currency, status and share: one row each, not one row adding both.
    sorShare($organization, 2000, simulated: false, counsellor: $counsellor);
    sorShare($organization, 3000, simulated: true, counsellor: $counsellor);
    OrganizationPayout::factory()->create(['organization_id' => $organization->id, 'status' => CounsellorPayoutStatusEnum::succeeded->value, 'is_simulated' => true]);

    $this->actingAs($admin)->get(route('organizations.revenue', ['organizationId' => $organization->id]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Organization/Revenue')
            ->has('rows.data', 2)
            ->where('rows.data.0.isSimulated', false)
            ->where('rows.data.0.amountTotal', 2000)
            ->where('rows.data.1.isSimulated', true)
            ->where('rows.data.1.amountTotal', 3000)
            ->where('summary.balances', [sorBalance(2000)])
            ->where('summary.simulatedBalances', [sorBalance(3000)]));

});

test('the revenue page lists a real and a simulated payout, each labelled for what it is', function () {
    [$organization, , $admin] = sorOrganization(simulatedAccount: true);
    OrganizationPayout::factory()->create(['organization_id' => $organization->id, 'status' => CounsellorPayoutStatusEnum::succeeded->value, 'is_simulated' => false, 'created_at' => now()->subDays(2)]);
    OrganizationPayout::factory()->create(['organization_id' => $organization->id, 'status' => CounsellorPayoutStatusEnum::succeeded->value, 'is_simulated' => true, 'created_at' => now()->subDay()]);

    $this->actingAs($admin)->get(route('organizations.revenue', ['organizationId' => $organization->id, 'kind' => 'payouts']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('rows.data', 2)
            ->where('rows.data.0.isSimulated', true)
            ->where('rows.data.1.isSimulated', false));
});

// --- the dashboard's Payouts section ----------------------------------------------------------------------------------

test('the dashboard shows the balance Withdraw would pay out: simulated while the switch is on, real otherwise', function (bool $switchOn, int $available) {
    sorSwitch($switchOn);
    [$organization, $owner] = sorOrganization(simulatedAccount: $switchOn);
    sorShare($organization, 2000, simulated: false);
    sorShare($organization, 3000, simulated: true);

    $this->actingAs($owner)->get(route('organizations.dashboard', ['organizationId' => $organization->id]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('payouts.simulated', $switchOn)
            ->where('payouts.available', $available)
            ->where('payouts.accountMessage', null)
            ->where('payouts.canWithdraw', true));
})->with(['switch on' => [true, 3000], 'switch off' => [false, 2000]]);

test('the dashboard turns Withdraw off, and says why, when the payout account is of the other kind', function (bool $switchOn, string $key) {
    sorSwitch($switchOn);
    [$organization, $owner] = sorOrganization(simulatedAccount: ! $switchOn);
    sorShare($organization, 3000, simulated: $switchOn);

    $this->actingAs($owner)->get(route('organizations.dashboard', ['organizationId' => $organization->id]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('payouts.accountMessage', __($key))
            ->where('payouts.canWithdraw', false));
})->with([
    'simulated, real account' => [true, 'organizations.payouts.account_real_while_simulated'],
    'real, simulated account' => [false, 'organizations.payouts.account_simulated'],
]);

// --- payouts ----------------------------------------------------------------------------------------------------------

test('while simulated, an owner withdraws: M3\'s transfer step ends it "Simulated: not sent", with no Paystack call', function () {
    Http::fake();
    sorSwitch(true);
    [$organization, $owner, $admin] = sorOrganization(simulatedAccount: true);
    $simulated = sorShare($organization, 3000, simulated: true);
    $real = sorShare($organization, 2000, simulated: false);

    $this->actingAs($owner)->post(route('organizations.payouts.store', ['organizationId' => $organization->id]), ['simulated' => SimulatedPayments::isOn()])->assertSessionHasNoErrors();

    Http::assertNothingSent();
    $payout = OrganizationPayout::query()->sole();
    expect($payout->is_simulated)->toBeTrue()
        ->and($payout->amount)->toBe(3000)
        ->and($payout->status)->toBe(CounsellorPayoutStatusEnum::succeeded->value)
        ->and($payout->send_attempted_at)->toBeNull()
        ->and(SimulatedPayments::isSimulatedIdentifier($payout->reference))->toBeTrue()
        ->and($payout->statusHistories()->pluck('message')->all())->toContain(PaystackTransferOutcome::simulated()->message)
        ->and($simulated->fresh()->status)->toBe(OrganizationEarningStatusEnum::paidOut->value)
        ->and($real->fresh()->status)->toBe(OrganizationEarningStatusEnum::pending->value);

    // Every owner and admin is told, labelled; the real balance is untouched.
    foreach ([$owner, $admin] as $user) {
        Notification::assertSentTo($user, OrganizationPayoutStatusNotification::class, fn ($notification) => OrganizationPayoutStatusNotification::present($notification->toArray($user))->title === 'Simulated organisation payout: not sent');
    }

    expect(sorSummary($organization, $owner))
        ->balances->toBe([sorBalance(2000)])
        ->simulatedBalances->toBe([sorBalance(0, paidOut: 3000)]);
});

test('a failed simulated organisation payout tells the organisation, labelled, and never the administrators', function () {
    Http::fake();
    Bus::fake();
    $platformAdmin = User::factory()->adult()->has(Administrator::factory()->state(['type' => AdministratorTypeEnum::super->value]))->create(['email_verified_at' => now()]);
    sorSwitch(true);
    [$organization, $owner, , $account] = sorOrganization(simulatedAccount: true);
    $share = sorShare($organization, 3000, simulated: true);

    $this->actingAs($owner)->post(route('organizations.payouts.store', ['organizationId' => $organization->id]), ['simulated' => SimulatedPayments::isOn()])->assertSessionHasNoErrors();
    $payout = OrganizationPayout::query()->sole();
    // The account is set up again as real while the payout waits: the job refuses to send it.
    $account->forceFill(['is_simulated' => false, 'recipient_code' => 'RCP_sor_real'])->save();

    (new ProcessOrganizationPayoutJob($payout->id))->handle();

    Http::assertNothingSent();
    expect($payout->fresh()->status)->toBe(CounsellorPayoutStatusEnum::failed->value)
        ->and($share->fresh()->status)->toBe(OrganizationEarningStatusEnum::pending->value);
    Notification::assertSentTo($owner, OrganizationPayoutStatusNotification::class, fn ($notification) => OrganizationPayoutStatusNotification::present($notification->toArray($owner))->title === 'A simulated organisation payout failed');
    Notification::assertNotSentTo($platformAdmin, OrganizationPayoutFailedAdminNotification::class);
});

test('a failed real organisation payout still emails the administrators', function () {
    Http::fake();
    Bus::fake();
    $platformAdmin = User::factory()->adult()->has(Administrator::factory()->state(['type' => AdministratorTypeEnum::super->value]))->create(['email_verified_at' => now()]);
    [$organization, $owner, , $account] = sorOrganization(simulatedAccount: false);
    sorShare($organization, 3000, simulated: false);

    $this->actingAs($owner)->post(route('organizations.payouts.store', ['organizationId' => $organization->id]), ['simulated' => SimulatedPayments::isOn()])->assertSessionHasNoErrors();
    $payout = OrganizationPayout::query()->sole();
    $account->forceFill(['revision' => 2])->save();

    (new ProcessOrganizationPayoutJob($payout->id))->handle();

    expect($payout->fresh()->status)->toBe(CounsellorPayoutStatusEnum::failed->value);
    Notification::assertSentTo($platformAdmin, OrganizationPayoutFailedAdminNotification::class);
});

// Security review: the admin fan-out reads the payout's own flag, never the switch -- a real payout that fails while
// payments are simulated is still real money, and still emailed.
test('a real organisation payout that fails while payments are simulated still emails the administrators', function () {
    Http::fake();
    Bus::fake();
    $platformAdmin = User::factory()->adult()->has(Administrator::factory()->state(['type' => AdministratorTypeEnum::super->value]))->create(['email_verified_at' => now()]);
    [$organization, $owner] = sorOrganization(simulatedAccount: false);
    sorShare($organization, 3000, simulated: false);

    $this->actingAs($owner)->post(route('organizations.payouts.store', ['organizationId' => $organization->id]), ['simulated' => SimulatedPayments::isOn()])->assertSessionHasNoErrors();
    $payout = OrganizationPayout::query()->sole();
    expect($payout->is_simulated)->toBeFalse();

    sorSwitch(true);
    RecordOrganizationPayoutStatusAction::new()->execute($payout, CounsellorPayoutStatusEnum::failed->value, CounsellorPayoutStatusSourceEnum::initiate->value, 'Sor transfer refused');

    Http::assertNothingSent();
    expect($payout->fresh()->status)->toBe(CounsellorPayoutStatusEnum::failed->value);
    Notification::assertSentTo($platformAdmin, OrganizationPayoutFailedAdminNotification::class);
});
