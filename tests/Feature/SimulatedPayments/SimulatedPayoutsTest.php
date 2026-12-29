<?php

use App\Actions\Organization\Payout\TriggerOrganizationPayoutAction;
use App\Actions\Organization\PayoutAccount\GetPayoutAccountReviewWarningsAction;
use App\Actions\Payout\GetCounsellorPayoutOverviewAction;
use App\Actions\Payout\SendPaystackTransferAction;
use App\Actions\Payout\TriggerCounsellorPayoutAction;
use App\Actions\Transaction\GenerateCounsellorEarningsAction;
use App\DTOs\OrganizationDTO;
use App\DTOs\TriggerPayoutDTO;
use App\Enums\AdministratorTypeEnum;
use App\Enums\CounsellorEarningStatusEnum;
use App\Enums\CounsellorPayoutStatusEnum;
use App\Enums\OrganizationAdminRoleEnum;
use App\Enums\OrganizationEarningStatusEnum;
use App\Enums\OrganizationPayoutAccountStatusEnum;
use App\Enums\TherapyPaymentTypeEnum;
use App\Enums\TransactionStatusEnum;
use App\Exceptions\PaymentsSimulatedException;
use App\Exceptions\PayoutException;
use App\Jobs\ProcessCounsellorPayoutJob;
use App\Models\Administrator;
use App\Models\Counsellor;
use App\Models\CounsellorEarning;
use App\Models\CounsellorPayout;
use App\Models\CounsellorPayoutAccount;
use App\Models\Organization;
use App\Models\OrganizationEarning;
use App\Models\OrganizationPayout;
use App\Models\OrganizationPayoutAccount;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use App\Notifications\OrganizationPayoutStatusNotification;
use App\Notifications\PayoutFailedNotification;
use App\Services\Paystack\SimulatedPaystackClient;
use App\Support\Csv;
use App\Support\PaystackTransferOutcome;
use App\Support\SimulatedPayments;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;

// SCRUM-565 (SCRUM-561 M3): earnings, payout accounts and payouts while payments are simulated. A payout is real or
// simulated (by the switch), only ever claims earnings with its flag, and only goes to a destination with its flag; a
// simulated one ends SUCCEEDED as "Simulated: not sent" and its earnings PAID_OUT, with no Paystack call. Payout accounts
// are accepted with no Paystack call and flagged on every write. The earnings page and CSV label simulated rows; the CSV
// keeps them in their own section. Helpers are file-local and spo-prefixed (--parallel).

const SPO_GHS_MINIMUM = 1000;

beforeEach(function () {
    config([
        'payments.simulated' => false,
        'services.paystack.secret_key' => 'sk_test_spo', 'services.paystack.public_key' => 'pk_test_spo',
        'settings.minimum_payout_amount.GHS' => SPO_GHS_MINIMUM,
        'payments.organization_revenue_share.enabled' => true, 'payments.organization_payout_account.usable_after_hours' => 72,
    ]);
    Notification::fake();
});

function spoSwitch(bool $on): void
{
    config(['payments.simulated' => $on]);
}

function spoUser(): User
{
    return User::factory()->adult()->create(['email_verified_at' => now()]);
}

function spoCounsellor(): Counsellor
{
    return Counsellor::factory()->create(['user_id' => spoUser()->id, 'verified_at' => now()]);
}

function spoDestination(Counsellor $counsellor, bool $simulated): CounsellorPayoutAccount
{
    return CounsellorPayoutAccount::factory()->create([
        'counsellor_id' => $counsellor->id, 'currency' => 'GHS', 'is_simulated' => $simulated,
        'recipient_code' => $simulated ? SimulatedPayments::identifier('RCP_') : 'RCP_spo_real',
    ]);
}

// A successful payment (real or simulated) by a client for a therapy with $counsellor, and its pending earning --
// made directly, as checkout (M2) would make them.
function spoEarning(Counsellor $counsellor, int $net, bool $simulated, array $attributes = []): CounsellorEarning
{
    $therapy = Therapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => spoUser()->id, 'counsellor_id' => $counsellor->id]);
    $transaction = Transaction::factory()->create([
        'for_type' => Therapy::class, 'for_id' => $therapy->id,
        'reference' => $simulated ? SimulatedPayments::identifier() : 'spo_'.Str::uuid(), 'amount' => $net, 'currency' => 'GHS',
        'status' => TransactionStatusEnum::success->value, 'is_simulated' => $simulated,
    ]);

    return CounsellorEarning::factory()->create([
        'transaction_id' => $transaction->id, 'counsellor_id' => $counsellor->id, 'gross_amount' => $net, 'fee_amount' => 0,
        'net_amount' => $net, 'currency' => 'GHS', 'status' => CounsellorEarningStatusEnum::pending->value, 'is_simulated' => $simulated,
        ...$attributes,
    ]);
}

function spoTrigger(Counsellor $counsellor): CounsellorPayout
{
    return TriggerCounsellorPayoutAction::new()->execute(TriggerPayoutDTO::new()->fromArray(['user' => $counsellor->user]));
}

function spoRealTransferFake(): void
{
    Http::fake(['*/transfer' => Http::response(['status' => true, 'data' => ['status' => 'success', 'transfer_code' => 'TRF_spo', 'reason' => null]], 200)]);
}

function spoDestinationPayload(): array
{
    return ['type' => 'NUBAN', 'accountNumber' => '0123456789', 'bankCode' => '057', 'currency' => 'GHS'];
}

function spoOrganization(bool $simulatedAccount): array
{
    $organization = Organization::factory()->create(['legal_name' => 'Spo Organisation Ltd', 'is_provider' => true, 'verified_at' => now()->subMonth()]);
    $owner = spoUser();
    $organization->admins()->attach($owner->id, ['role' => OrganizationAdminRoleEnum::owner->value]);
    $account = OrganizationPayoutAccount::factory()->approved(now()->subDays(5))->create([
        'organization_id' => $organization->id, 'currency' => 'GHS', 'revision' => 1, 'is_simulated' => $simulatedAccount, 'created_by_id' => $owner->id,
        'recipient_code' => $simulatedAccount ? SimulatedPayments::identifier('RCP_') : 'RCP_spo_org',
    ]);

    return [$organization, $owner, $account];
}

function spoShare(Organization $organization, int $amount, bool $simulated): OrganizationEarning
{
    $earning = spoEarning(Counsellor::factory()->create(['user_id' => spoUser()->id]), 9000, $simulated, [
        'organization_share_amount' => $amount, 'revenue_share_organization_id' => $organization->id,
    ]);

    return OrganizationEarning::factory()->create([
        'organization_id' => $organization->id, 'counsellor_earning_id' => $earning->id, 'transaction_id' => $earning->transaction_id,
        'amount' => $amount, 'currency' => 'GHS', 'is_simulated' => $simulated,
    ]);
}

function spoCsv(TestResponse $response): array
{
    $lines = explode("\n", substr($response->streamedContent(), strlen(Csv::BOM)));

    return array_map(fn ($line) => $line === '' ? [] : str_getcsv($line, escape: ''), array_slice($lines, 0, -1));
}

// --- payout accounts --------------------------------------------------------------------------------------------------

test('while simulated, a counsellor sets up a payout destination with no Paystack call, saved as a simulated account', function () {
    Http::fake();
    spoSwitch(true);
    $counsellor = spoCounsellor();

    $this->actingAs($counsellor->user)->post(route('payout.destination.store'), spoDestinationPayload())->assertSessionHasNoErrors();

    Http::assertNothingSent();
    $account = CounsellorPayoutAccount::query()->sole();
    expect($account->is_simulated)->toBeTrue()
        ->and($account->account_name)->toBe(SimulatedPaystackClient::ACCOUNT_NAME)
        ->and($account->bank_name)->toBe(SimulatedPaystackClient::BANK_NAME)
        ->and($account->masked_account_number)->toBe('**** 6789')
        ->and($account->recipient_fingerprint)->not->toBeNull()
        ->and(SimulatedPayments::isSimulatedIdentifier($account->recipient_code))->toBeTrue();
});

test('a real destination set up again while simulated becomes simulated', function () {
    Http::fake();
    spoSwitch(true);
    $counsellor = spoCounsellor();
    spoDestination($counsellor, simulated: false);

    $this->actingAs($counsellor->user)->post(route('payout.destination.store'), spoDestinationPayload())->assertSessionHasNoErrors();

    Http::assertNothingSent();
    $account = CounsellorPayoutAccount::query()->sole();
    expect($account->is_simulated)->toBeTrue()
        ->and(SimulatedPayments::isSimulatedIdentifier($account->recipient_code))->toBeTrue();
});

test('a simulated destination set up again once the switch is off is real again, through Paystack', function () {
    Http::fake([
        '*/bank/resolve*' => Http::response(['status' => true, 'data' => ['account_number' => '0123456789', 'account_name' => 'Spo Real Name']], 200),
        '*/transferrecipient' => Http::response(['status' => true, 'data' => ['recipient_code' => 'RCP_spo_new', 'details' => ['bank_name' => 'Spo Bank']]], 200),
    ]);
    $counsellor = spoCounsellor();
    spoDestination($counsellor, simulated: true);

    $this->actingAs($counsellor->user)->post(route('payout.destination.store'), spoDestinationPayload())->assertSessionHasNoErrors();

    Http::assertSentCount(2);
    expect(CounsellorPayoutAccount::query()->sole())
        ->is_simulated->toBeFalse()
        ->recipient_code->toBe('RCP_spo_new')
        ->account_name->toBe('Spo Real Name');
});

test('an organisation payout account is accepted while simulated with no Paystack call, and flagged on every write', function () {
    Http::fake([
        '*/bank/resolve*' => Http::response(['status' => true, 'data' => ['account_number' => '0123456789', 'account_name' => 'Spo Organisation Ltd']], 200),
        '*/transferrecipient' => Http::response(['status' => true, 'data' => ['recipient_code' => 'RCP_spo_org_new']], 200),
    ]);
    spoSwitch(true);
    [$organization, $owner] = spoOrganization(simulatedAccount: false);

    $this->actingAs($owner)->post(route('organizations.payout_account.store', ['organizationId' => $organization->id]), [
        ...spoDestinationPayload(), 'taxIdentificationNumber' => 'C0011223344',
    ])->assertSessionHasNoErrors();

    Http::assertNothingSent();
    $account = OrganizationPayoutAccount::query()->sole();
    expect($account->is_simulated)->toBeTrue()
        ->and($account->status)->toBe(OrganizationPayoutAccountStatusEnum::pendingReview->value)
        ->and($account->account_name)->toBe(SimulatedPaystackClient::ACCOUNT_NAME)
        ->and(SimulatedPayments::isSimulatedIdentifier($account->recipient_code))->toBeTrue();

    // And back to real once the switch is off.
    spoSwitch(false);

    $this->actingAs($owner)->post(route('organizations.payout_account.store', ['organizationId' => $organization->id]), [
        ...spoDestinationPayload(), 'taxIdentificationNumber' => 'C0011223344',
    ])->assertSessionHasNoErrors();

    Http::assertSentCount(2);
    expect($account->fresh())->is_simulated->toBeFalse()->recipient_code->toBe('RCP_spo_org_new');
});

test('a simulated organisation payout account is usable once approved; a real one still waits', function (bool $simulated) {
    [$organization] = spoOrganization(simulatedAccount: $simulated);
    $account = OrganizationPayoutAccount::query()->sole();
    $account->forceFill(['status' => OrganizationPayoutAccountStatusEnum::pendingReview->value, 'usable_from' => null, 'reviewed_at' => null, 'reviewed_by_id' => null])->save();
    $admin = User::factory()->adult()->has(Administrator::factory()->state(['type' => AdministratorTypeEnum::super->value]))->create(['email_verified_at' => now()]);

    $this->actingAs($admin)->post(route('admin.organization_payout_accounts.review', ['accountId' => $account->id]), [
        'decision' => 'approve', 'revision' => $account->revision,
    ])->assertSessionHasNoErrors();

    expect($account->fresh()->isApproved())->toBeTrue()
        ->and($account->fresh()->isUsableForPayouts())->toBe($simulated);
})->with(['simulated' => true, 'real' => false]);

// --- counsellor payouts -----------------------------------------------------------------------------------------------

test('while simulated, a payout claims only simulated earnings, is never sent to Paystack, and ends "Simulated: not sent"', function () {
    Http::fake();
    spoSwitch(true);
    $counsellor = spoCounsellor();
    spoDestination($counsellor, simulated: true);
    $simulated = spoEarning($counsellor, 5000, simulated: true);
    $real = spoEarning($counsellor, 7000, simulated: false);

    $payout = spoTrigger($counsellor)->fresh();

    Http::assertNothingSent();
    expect($payout->is_simulated)->toBeTrue()
        ->and($payout->amount)->toBe(5000)
        ->and($payout->status)->toBe(CounsellorPayoutStatusEnum::succeeded->value)
        ->and($payout->send_attempted_at)->toBeNull()
        ->and($payout->transfer_code)->toBeNull()
        ->and(SimulatedPayments::isSimulatedIdentifier($payout->reference))->toBeTrue()
        ->and(str_starts_with($payout->reference, TriggerCounsellorPayoutAction::REFERENCE_PREFIX))->toBeTrue()
        ->and($payout->statusHistories()->latest('id')->first()->message)->toBe(PaystackTransferOutcome::SIMULATED_NOT_SENT)
        ->and($simulated->fresh())->status->toBe(CounsellorEarningStatusEnum::paidOut->value)->is_simulated->toBeTrue()->counsellor_payout_id->toBe($payout->id)
        ->and($real->fresh())->status->toBe(CounsellorEarningStatusEnum::pending->value)->counsellor_payout_id->toBeNull();
});

test('while simulated, nothing is paid to a real destination', function () {
    Http::fake();
    Bus::fake();
    spoSwitch(true);
    $counsellor = spoCounsellor();
    spoDestination($counsellor, simulated: false);
    spoEarning($counsellor, 5000, simulated: true);
    spoEarning($counsellor, 7000, simulated: false);

    expect(fn () => spoTrigger($counsellor))->toThrow(PayoutException::class, TriggerCounsellorPayoutAction::REAL_DESTINATION_WHILE_SIMULATED);

    expect(CounsellorPayout::query()->count())->toBe(0)
        ->and(CounsellorEarning::query()->where('status', CounsellorEarningStatusEnum::pending->value)->count())->toBe(2);
    Bus::assertNothingDispatched();
    Http::assertNothingSent();
});

test('with the switch off, a simulated destination is refused: no real money goes to it', function () {
    Http::fake();
    Bus::fake();
    $counsellor = spoCounsellor();
    spoDestination($counsellor, simulated: true);
    spoEarning($counsellor, 7000, simulated: false);

    expect(fn () => spoTrigger($counsellor))->toThrow(PayoutException::class, TriggerCounsellorPayoutAction::SIMULATED_DESTINATION);

    expect(CounsellorPayout::query()->count())->toBe(0);
    Bus::assertNothingDispatched();
});

test('with the switch off, a real payout is unchanged and leaves simulated earnings alone', function () {
    spoRealTransferFake();
    $counsellor = spoCounsellor();
    spoDestination($counsellor, simulated: false);
    $real = spoEarning($counsellor, 7000, simulated: false);
    $simulated = spoEarning($counsellor, 5000, simulated: true);

    $payout = spoTrigger($counsellor)->fresh();

    Http::assertSentCount(1);
    Http::assertSent(fn ($request) => $request['recipient'] === 'RCP_spo_real' && $request['amount'] === 7000);
    expect($payout->is_simulated)->toBeFalse()
        ->and($payout->amount)->toBe(7000)
        ->and($payout->status)->toBe(CounsellorPayoutStatusEnum::succeeded->value)
        ->and(SimulatedPayments::isSimulatedIdentifier($payout->reference))->toBeFalse()
        ->and($real->fresh()->status)->toBe(CounsellorEarningStatusEnum::paidOut->value)
        ->and($simulated->fresh())->status->toBe(CounsellorEarningStatusEnum::pending->value)->counsellor_payout_id->toBeNull();
});

test('a payout whose destination changed between real and simulated while it waited is not sent', function (bool $payoutSimulated) {
    Http::fake();
    Bus::fake();
    spoSwitch($payoutSimulated);
    $counsellor = spoCounsellor();
    $account = spoDestination($counsellor, simulated: $payoutSimulated);
    $earning = spoEarning($counsellor, 5000, simulated: $payoutSimulated);
    $payout = spoTrigger($counsellor);

    // Set up again, the other kind, before the job runs.
    $account->forceFill(['is_simulated' => ! $payoutSimulated, 'recipient_code' => $payoutSimulated ? 'RCP_spo_real' : SimulatedPayments::identifier('RCP_')])->save();
    spoSwitch(false);
    (new ProcessCounsellorPayoutJob($payout->id))->handle();

    Http::assertNothingSent();
    expect($payout->fresh())->status->toBe(CounsellorPayoutStatusEnum::failed->value)
        ->and($payout->statusHistories()->latest('id')->first()->message)->toBe(ProcessCounsellorPayoutJob::NOT_SENT_DESTINATION_CHANGED)
        ->and($earning->fresh()->status)->toBe(CounsellorEarningStatusEnum::pending->value);
})->with(['a real payout' => false, 'a simulated payout' => true]);

test('a simulated payout queued before the switch went off is still never sent', function () {
    Http::fake();
    Bus::fake();
    spoSwitch(true);
    $counsellor = spoCounsellor();
    spoDestination($counsellor, simulated: true);
    spoEarning($counsellor, 5000, simulated: true);
    $payout = spoTrigger($counsellor);

    spoSwitch(false);
    (new ProcessCounsellorPayoutJob($payout->id))->handle();

    Http::assertNothingSent();
    expect($payout->fresh()->status)->toBe(CounsellorPayoutStatusEnum::succeeded->value);
});

test('the transfer step returns "Simulated: not sent" for any simulated payout, with no Paystack call and no send marker', function () {
    Http::fake();
    $payout = OrganizationPayout::factory()->create(['is_simulated' => true, 'reference' => SimulatedPayments::identifier(OrganizationPayout::REFERENCE_PREFIX)]);

    $outcome = SendPaystackTransferAction::new()->execute($payout, SimulatedPayments::identifier('RCP_'), 'spo');

    Http::assertNothingSent();
    expect($outcome->status)->toBe(CounsellorPayoutStatusEnum::succeeded->value)
        ->and($outcome->message)->toBe(PaystackTransferOutcome::SIMULATED_NOT_SENT)
        ->and($payout->fresh()->send_attempted_at)->toBeNull();
});

// --- organisation payouts (the shared path) ---------------------------------------------------------------------------

test('while simulated, an organisation payout claims only simulated shares and is never sent', function () {
    Http::fake();
    spoSwitch(true);
    [$organization, $owner] = spoOrganization(simulatedAccount: true);
    $simulated = spoShare($organization, 6000, simulated: true);
    $real = spoShare($organization, 8000, simulated: false);

    $payout = TriggerOrganizationPayoutAction::new()->execute(OrganizationDTO::new()->fromArray(['user' => $owner, 'organization' => $organization]))->fresh();

    Http::assertNothingSent();
    expect($payout->is_simulated)->toBeTrue()
        ->and($payout->amount)->toBe(6000)
        ->and($payout->status)->toBe(CounsellorPayoutStatusEnum::succeeded->value)
        ->and(SimulatedPayments::isSimulatedIdentifier($payout->reference))->toBeTrue()
        ->and(SimulatedPayments::isSimulatedIdentifier($payout->recipient_code))->toBeTrue()
        ->and($simulated->fresh()->status)->toBe(OrganizationEarningStatusEnum::paidOut->value)
        ->and($real->fresh()->status)->toBe(OrganizationEarningStatusEnum::pending->value);

    Notification::assertSentTo($owner, OrganizationPayoutStatusNotification::class, function ($notification) use ($owner) {
        $entry = OrganizationPayoutStatusNotification::present($notification->toArray($owner));

        return $entry->title === 'Simulated organisation payout: not sent' && str_contains($entry->message, 'No real money moved');
    });
});

test('an organisation payout and its account are both real or both simulated', function (bool $switchOn, string $message) {
    Http::fake();
    Bus::fake();
    spoSwitch($switchOn);
    [$organization, $owner] = spoOrganization(simulatedAccount: ! $switchOn);
    spoShare($organization, 6000, simulated: $switchOn);

    expect(fn () => TriggerOrganizationPayoutAction::new()->execute(OrganizationDTO::new()->fromArray(['user' => $owner, 'organization' => $organization])))
        ->toThrow(PayoutException::class, $message);

    expect(OrganizationPayout::query()->count())->toBe(0);
    Bus::assertNothingDispatched();
})->with([
    'simulated, real account' => [true, TriggerOrganizationPayoutAction::REAL_ACCOUNT_WHILE_SIMULATED],
    'real, simulated account' => [false, TriggerOrganizationPayoutAction::SIMULATED_ACCOUNT],
]);

// --- earnings ---------------------------------------------------------------------------------------------------------

test('what a simulated payment earns is simulated, with its fee taken as on a real one', function (bool $simulated) {
    $counsellor = spoCounsellor();
    $therapy = Therapy::factory()->create([
        'addedby_type' => User::class, 'addedby_id' => spoUser()->id, 'counsellor_id' => $counsellor->id,
        'payment_type' => TherapyPaymentTypeEnum::paid->value,
    ]);
    $transaction = Transaction::factory()->create([
        'for_type' => Therapy::class, 'for_id' => $therapy->id, 'status' => TransactionStatusEnum::success->value,
        'amount' => 10000, 'currency' => 'GHS', 'is_simulated' => $simulated,
    ]);

    GenerateCounsellorEarningsAction::new()->execute($transaction);

    $earning = $transaction->earnings()->sole();
    expect($earning->is_simulated)->toBe($simulated)
        ->and($earning->gross_amount)->toBe(10000)
        ->and($earning->fee_amount + $earning->net_amount)->toBe(10000);
})->with(['simulated' => true, 'real' => false]);

test('while simulated, the payouts overview shows the simulated balance only, marked simulated', function () {
    spoSwitch(true);
    $counsellor = spoCounsellor();
    spoDestination($counsellor, simulated: true);
    spoEarning($counsellor, 5000, simulated: true);
    spoEarning($counsellor, 7000, simulated: false);

    $overview = GetCounsellorPayoutOverviewAction::new()->execute($counsellor, withPendingBalances: true);

    expect($overview['simulated'])->toBeTrue()
        ->and($overview['availableAmount'])->toBe(5000)
        ->and($overview['pendingBalances'])->toBe([['currency' => 'GHS', 'amount' => 5000, 'earnings' => 1, 'withdrawable' => true]]);

    spoSwitch(false);
    $overview = GetCounsellorPayoutOverviewAction::new()->execute($counsellor);

    expect($overview['simulated'])->toBeFalse()->and($overview['availableAmount'])->toBe(7000);
});

test('the earnings page keeps simulated balances apart and marks simulated rows', function () {
    $counsellor = spoCounsellor();
    spoDestination($counsellor, simulated: false);
    spoEarning($counsellor, 5000, simulated: true);
    spoEarning($counsellor, 7000, simulated: false);

    $this->actingAs($counsellor->user)->get(route('counsellor.earnings', ['counsellorId' => $counsellor->id]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Counsellor/Earnings')
            ->where('pendingBalances', [['currency' => 'GHS', 'amount' => 7000, 'earnings' => 1, 'withdrawable' => true]])
            // With the switch off, no payout ever takes a simulated balance.
            ->where('simulatedPendingBalances', [['currency' => 'GHS', 'amount' => 5000, 'earnings' => 1, 'withdrawable' => false]])
            ->where('rows.data', fn ($rows) => collect($rows)->pluck('isSimulated')->sort()->values()->all() === [false, true]));
});

test('the earnings CSV lists real rows first, then simulated ones in their own labelled section', function () {
    $counsellor = spoCounsellor();
    spoDestination($counsellor, simulated: false);
    spoEarning($counsellor, 7000, simulated: false);
    spoEarning($counsellor, 5000, simulated: true, attributes: ['status' => CounsellorEarningStatusEnum::paidOut->value]);
    CounsellorPayout::factory()->create(['counsellor_id' => $counsellor->id, 'amount' => 5000, 'currency' => 'GHS', 'status' => CounsellorPayoutStatusEnum::succeeded->value, 'is_simulated' => true, 'reference' => SimulatedPayments::identifier('payout_')]);
    CounsellorPayout::factory()->create(['counsellor_id' => $counsellor->id, 'amount' => 3000, 'currency' => 'GHS', 'status' => CounsellorPayoutStatusEnum::succeeded->value, 'reference' => 'payout_spo_real']);

    $earnings = spoCsv($this->actingAs($counsellor->user)->get(route('counsellor.earnings.export', ['counsellorId' => $counsellor->id]))->assertOk());

    expect($earnings)->toHaveCount(6)
        ->and($earnings[1][9])->toBe('70.00')
        ->and($earnings[2])->toBe([])
        ->and($earnings[3])->toBe([__('earnings.simulated.csv_section')])
        ->and($earnings[4])->toBe($earnings[0])
        ->and($earnings[5][9])->toBe('50.00')
        ->and($earnings[5][10])->toBe(__('earnings.simulated.paid_out'));

    $payouts = spoCsv($this->actingAs($counsellor->user)->get(route('counsellor.earnings.export', ['counsellorId' => $counsellor->id, 'kind' => 'payouts']))->assertOk());

    expect($payouts)->toHaveCount(6)
        ->and($payouts[1][3])->toBe('30.00')
        ->and($payouts[1][4])->toBe(__('earnings.payout_status.SUCCEEDED'))
        ->and($payouts[3])->toBe([__('earnings.simulated.csv_section')])
        ->and($payouts[5][3])->toBe('50.00')
        ->and($payouts[5][4])->toBe(PaystackTransferOutcome::SIMULATED_NOT_SENT);
});

test('with no simulated rows the earnings CSV is unchanged: one header, no simulated section', function () {
    $counsellor = spoCounsellor();
    spoEarning($counsellor, 7000, simulated: false);

    $rows = spoCsv($this->actingAs($counsellor->user)->get(route('counsellor.earnings.export', ['counsellorId' => $counsellor->id]))->assertOk());

    expect($rows)->toHaveCount(2)->and($rows[1][9])->toBe('70.00');
});

test('the recipient fingerprint backfill never asks Paystack about a simulated account', function () {
    Http::fake();
    spoDestination(spoCounsellor(), simulated: true);
    spoOrganization(simulatedAccount: true);

    $this->artisan('payouts:backfill-recipient-fingerprints', ['--refresh' => true])->assertSuccessful();

    Http::assertNothingSent();
});

// --- review follow-ups ------------------------------------------------------------------------------------------------

function spoPlatformAdmin(): User
{
    return User::factory()->adult()->has(Administrator::factory()->state(['type' => AdministratorTypeEnum::super->value]))->create(['email_verified_at' => now()]);
}

test('a real payout claimed before the switch went on, whose destination was then set up again as simulated, fails with no Paystack call', function () {
    Http::fake();
    Bus::fake();
    $counsellor = spoCounsellor();
    spoDestination($counsellor, simulated: false);
    $earning = spoEarning($counsellor, 5000, simulated: false);
    $payout = spoTrigger($counsellor);

    spoSwitch(true);
    $this->actingAs($counsellor->user)->post(route('payout.destination.store'), spoDestinationPayload())->assertSessionHasNoErrors();
    (new ProcessCounsellorPayoutJob($payout->id))->handle();

    Http::assertNothingSent();
    expect($payout->fresh())->status->toBe(CounsellorPayoutStatusEnum::failed->value)->send_attempted_at->toBeNull()
        ->and($earning->fresh()->status)->toBe(CounsellorEarningStatusEnum::pending->value);
});

test('a real payout reaching the transfer step while payments are simulated is held plainly: refused before the send marker', function () {
    spoRealTransferFake();
    Bus::fake();
    $counsellor = spoCounsellor();
    spoDestination($counsellor, simulated: false);
    spoEarning($counsellor, 5000, simulated: false);
    $payout = spoTrigger($counsellor);

    spoSwitch(true);

    expect(fn () => (new ProcessCounsellorPayoutJob($payout->id))->handle())->toThrow(PaymentsSimulatedException::class);

    Http::assertNothingSent();
    expect($payout->fresh())->status->toBe(CounsellorPayoutStatusEnum::pending->value)->send_attempted_at->toBeNull();

    // Once the switch is off it is sent as normal.
    spoSwitch(false);
    (new ProcessCounsellorPayoutJob($payout->id))->handle();

    expect($payout->fresh()->status)->toBe(CounsellorPayoutStatusEnum::succeeded->value);
});

test('a failed simulated payout tells the counsellor, labelled, and never the administrators', function () {
    Http::fake();
    Bus::fake();
    $admin = spoPlatformAdmin();
    spoSwitch(true);
    $counsellor = spoCounsellor();
    $account = spoDestination($counsellor, simulated: true);
    spoEarning($counsellor, 5000, simulated: true);
    $payout = spoTrigger($counsellor);
    $account->forceFill(['is_simulated' => false, 'recipient_code' => 'RCP_spo_real'])->save();

    (new ProcessCounsellorPayoutJob($payout->id))->handle();

    Notification::assertSentTo($counsellor, PayoutFailedNotification::class, function (PayoutFailedNotification $notification) use ($counsellor) {
        $mail = $notification->toMail($counsellor);

        return $notification->toArray($counsellor) === ['simulated' => true]
            // SCRUM-569 (M7): the one shared label for every simulated email.
            && $mail->subject === SimulatedPayments::MAIL_SUBJECT_PREFIX.'A Counsellor Payout Failed'
            && $mail->introLines[0] === SimulatedPayments::MAIL_NOTICE;
    });
    Notification::assertNotSentTo($admin, PayoutFailedNotification::class);
});

test('simulated payout accounts never count as sharing a recipient in the payout account review', function () {
    [$organization] = spoOrganization(simulatedAccount: false);
    $account = OrganizationPayoutAccount::query()->sole();
    $account->forceFill(['recipient_fingerprint' => 'spo-fingerprint'])->save();
    [$other] = spoOrganization(simulatedAccount: true);
    OrganizationPayoutAccount::query()->where('organization_id', $other->id)->update(['recipient_fingerprint' => 'spo-fingerprint']);
    spoDestination(spoCounsellor(), simulated: true)->forceFill(['recipient_fingerprint' => 'spo-fingerprint'])->save();

    $warnings = fn () => GetPayoutAccountReviewWarningsAction::new()->execute(OrganizationPayoutAccount::query()->whereKey($account->id)->with('organization')->get())[$account->id]['sharedWith'];

    expect($warnings())->toBe(['organizations' => 0, 'counsellors' => 0]);

    // A real one still does.
    spoDestination(spoCounsellor(), simulated: false)->forceFill(['recipient_fingerprint' => 'spo-fingerprint'])->save();

    expect($warnings())->toBe(['organizations' => 0, 'counsellors' => 1]);
});

test('a real organisation account added again after a simulated one waits the full time after approval', function () {
    Http::fake([
        '*/bank/resolve*' => Http::response(['status' => true, 'data' => ['account_number' => '0123456789', 'account_name' => 'Spo Organisation Ltd']], 200),
        '*/transferrecipient' => Http::response(['status' => true, 'data' => ['recipient_code' => 'RCP_spo_org_real']], 200),
    ]);
    [$organization, $owner, $account] = spoOrganization(simulatedAccount: true);

    $this->actingAs($owner)->post(route('organizations.payout_account.store', ['organizationId' => $organization->id]), [
        ...spoDestinationPayload(), 'taxIdentificationNumber' => 'C0011223344',
    ])->assertSessionHasNoErrors();
    $account->refresh();
    expect($account->is_simulated)->toBeFalse()->and($account->usable_from)->toBeNull();

    $this->actingAs(spoPlatformAdmin())->post(route('admin.organization_payout_accounts.review', ['accountId' => $account->id]), [
        'decision' => 'approve', 'revision' => $account->revision,
    ])->assertSessionHasNoErrors();

    $account->refresh();
    expect($account->isApproved())->toBeTrue()
        ->and($account->isUsableForPayouts())->toBeFalse()
        ->and($account->usable_from->diffInHours(now(), true))->toBeGreaterThanOrEqual(71.0);
});
