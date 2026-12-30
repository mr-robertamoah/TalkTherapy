<?php

use App\Actions\Admin\GetAdminToDoCountsAction;
use App\Actions\Organization\GetOrganizationFinancedTransactionsAction;
use App\Actions\Organization\GetOrganizationReconciliationTotalsAction;
use App\Actions\Organization\GetOrganizationRetainerInvoicesAction;
use App\Actions\Organization\GetOrganizationRevenueSummaryAction;
use App\Actions\Organization\Payout\GetOrganizationPayableBalancesAction;
use App\Actions\Organization\Payout\TriggerOrganizationPayoutAction;
use App\Actions\Organization\SettleDueOrganizationInvoicesAction;
use App\Actions\Organization\SettleOrganizationInvoiceAction;
use App\Actions\PaymentHistory\ExportCounsellorEarningHistoryAction;
use App\Actions\Payout\GetCounsellorPayoutOverviewAction;
use App\Actions\Payout\GetCounsellorPendingBalancesAction;
use App\Actions\Payout\TriggerCounsellorPayoutAction;
use App\Actions\Transaction\AlertStuckRefundsAction;
use App\Actions\Transaction\ChargeOrganizationForModelAction;
use App\Actions\Transaction\ReconcileStalePendingOrganizationChargesAction;
use App\DTOs\OrganizationDTO;
use App\DTOs\PaymentHistoryDTO;
use App\DTOs\TriggerPayoutDTO;
use App\Enums\AdministratorTypeEnum;
use App\Enums\CounsellorPayoutStatusEnum;
use App\Enums\OrganizationAdminRoleEnum;
use App\Enums\OrganizationInvoiceStatusEnum;
use App\Enums\RefundStatusEnum;
use App\Enums\RequestTypeEnum;
use App\Enums\TherapyPaymentTypeEnum;
use App\Enums\TransactionStatusEnum;
use App\Jobs\ProcessOrganizationInvoiceSettlementJob;
use App\Models\Administrator;
use App\Models\Counsellor;
use App\Models\CounsellorEarning;
use App\Models\CounsellorPayout;
use App\Models\CounsellorPayoutAccount;
use App\Models\GroupTherapy;
use App\Models\Organization;
use App\Models\OrganizationEarning;
use App\Models\OrganizationInvoice;
use App\Models\OrganizationInvoiceLine;
use App\Models\OrganizationPaymentInstrument;
use App\Models\OrganizationPayout;
use App\Models\OrganizationPayoutAccount;
use App\Models\Refund;
use App\Models\Request as RefundRequest;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use App\Services\OrganizationPayoutService;
use App\Support\SimulatedPayments;
use App\Traits\Simulatable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

// SCRUM-561 (TT-7.12): the poison-row harness. A real world of money rows, then one simulated row of every money type
// with an absurd amount (SPAR_POISON). Every real aggregate -- each one that moves money, sweeps or alerts -- must read
// exactly the same with the poison present. Then the same poison rows are marked real, and the aggregate must change:
// proof that the poison was in its reach, so a pass isn't just an aggregate that never looks at these rows.
//
// Adding an aggregate (M2-M7): one entry in sparAggregates() -- a closure over the world returning a comparable value.
// Adding a money type: give it Simulatable, a real row in sparRealWorld() if an aggregate needs one, and a poison row in
// sparPoison() (the coverage test fails until it has one).
//
// Each measurement runs inside a transaction that is rolled back, so an aggregate that acts (a payout, a settlement)
// leaves the world as it found it. Jobs are held back (Bus::fake), Paystack answers 500. Helpers are file-local and
// spar-prefixed (--parallel).

const SPAR_POISON = 99_999_999;

beforeEach(function () {
    $this->withoutVite();
    config(['payments.organization_revenue_share.enabled' => true, 'payments.organization_payout_account.usable_after_hours' => 72]);
    Bus::fake();
    Notification::fake();
    Http::fake(['*' => Http::response(['status' => false, 'message' => 'spar'], 500)]);
});

function sparUser(): User
{
    return User::factory()->adult()->create(['email_verified_at' => now()]);
}

function sparPaidTherapy(User $client, Counsellor $counsellor, array $attributes = []): Therapy
{
    return Therapy::factory()->create([
        'addedby_type' => User::class, 'addedby_id' => $client->id, 'counsellor_id' => $counsellor->id,
        'payment_type' => TherapyPaymentTypeEnum::paid->value,
        'payment_data' => ['per' => 'PER_THERAPY', 'amount' => 100, 'currency' => 'GHS'],
        ...$attributes,
    ]);
}

function sparPayment(Therapy $therapy, User $client, int $amount, bool $simulated, array $attributes = []): Transaction
{
    return Transaction::factory()->create([
        'for_type' => Therapy::class, 'for_id' => $therapy->id, 'user_id' => $client->id,
        'reference' => ($simulated ? 'sim_' : 'spar_').Str::uuid(), 'amount' => $amount, 'currency' => 'GHS',
        'status' => TransactionStatusEnum::success->value, 'is_simulated' => $simulated, ...$attributes,
    ]);
}

// A counsellor's earning from $transaction, and the organisation's revenue share of it.
function sparEarningAndShare(Transaction $transaction, Counsellor $counsellor, Organization $organization, int $net, int $share, bool $simulated): CounsellorEarning
{
    $earning = CounsellorEarning::factory()->create([
        'transaction_id' => $transaction->id, 'counsellor_id' => $counsellor->id,
        'gross_amount' => $net + $share, 'fee_amount' => 0, 'organization_share_amount' => $share, 'net_amount' => $net,
        'currency' => 'GHS', 'revenue_share_organization_id' => $organization->id, 'is_simulated' => $simulated,
    ]);
    OrganizationEarning::factory()->create([
        'organization_id' => $organization->id, 'counsellor_earning_id' => $earning->id, 'amount' => $share, 'is_simulated' => $simulated,
    ]);

    return $earning;
}

function sparInvoice(Organization $organization, int $monthsAgo, int $net, bool $simulated): OrganizationInvoice
{
    $start = now()->subMonthsNoOverflow($monthsAgo)->startOfMonth();
    $invoice = OrganizationInvoice::factory()->create([
        'organization_id' => $organization->id, 'currency' => 'GHS', 'status' => OrganizationInvoiceStatusEnum::open->value,
        'period_start' => $start->toDateString(), 'period_end' => $start->copy()->endOfMonth()->toDateString(), 'is_simulated' => $simulated,
    ]);
    OrganizationInvoiceLine::factory()->create(['organization_invoice_id' => $invoice->id, 'net_amount' => $net, 'fee_amount' => 0, 'currency' => 'GHS']);

    return $invoice;
}

/**
 * The real money a payout, settlement, sweep or alert should act on: a counsellor (with a payout destination) and a
 * provider organisation (owner, approved payout account, card) with pending real earnings and shares, a due retainer
 * invoice, a stale organisation charge and a refund stuck for days.
 *
 * @return array{counsellor: Counsellor, organization: Organization, owner: User, client: User}
 */
function sparRealWorld(): array
{
    $client = sparUser();
    $counsellor = Counsellor::factory()->create(['user_id' => sparUser()]);
    CounsellorPayoutAccount::factory()->create(['counsellor_id' => $counsellor->id, 'currency' => 'GHS']);

    $organization = Organization::factory()->create(['name' => 'Spar Organisation', 'is_provider' => true, 'verified_at' => now()->subMonth()]);
    $owner = sparUser();
    $organization->admins()->attach($owner->id, ['role' => OrganizationAdminRoleEnum::owner->value]);
    OrganizationPayoutAccount::factory()->approved(now()->subDays(5))->create(['organization_id' => $organization->id, 'currency' => 'GHS']);
    OrganizationPaymentInstrument::factory()->create(['organization_id' => $organization->id, 'currency' => 'GHS']);

    $therapy = sparPaidTherapy($client, $counsellor);
    sparEarningAndShare(sparPayment($therapy, $client, 18000, false), $counsellor, $organization, 12000, 6000, false);
    sparInvoice($organization, 1, 4500, false);

    sparPayment($therapy, $client, 7000, false, [
        'reference' => ChargeOrganizationForModelAction::REFERENCE_PREFIX.Str::uuid(), 'organization_id' => $organization->id,
        'status' => TransactionStatusEnum::pending->value, 'created_at' => now()->subHours(2),
    ]);
    Refund::factory()->create([
        'transaction_id' => sparPayment($therapy, $client, 5000, false)->id, 'amount' => 5000,
        'status' => RefundStatusEnum::pending->value, 'created_at' => now()->subDays(10),
    ]);

    return ['counsellor' => $counsellor, 'organization' => $organization, 'owner' => $owner, 'client' => $client];
}

// One simulated row of every money type, each with SPAR_POISON where it has an amount -- on the same counsellor and
// organisation where an aggregate could pick it up. Payout destinations and cards are one per counsellor or
// organisation, so the simulated ones belong to others.
function sparPoison(array $world): void
{
    ['counsellor' => $counsellor, 'organization' => $organization, 'client' => $client] = $world;
    $therapy = sparPaidTherapy($client, $counsellor, ['payments_simulated_at' => now()->subDay()]);

    $earning = sparEarningAndShare(sparPayment($therapy, $client, SPAR_POISON, true), $counsellor, $organization, SPAR_POISON, SPAR_POISON, true);
    // SCRUM-565: FAILED, with its earning back to pending but still pointing at it -- a failed payout not yet paid again,
    // what the admin to-do list counts.
    $payout = CounsellorPayout::factory()->create([
        'counsellor_id' => $counsellor->id, 'amount' => SPAR_POISON, 'status' => CounsellorPayoutStatusEnum::failed->value, 'is_simulated' => true,
    ]);
    $earning->forceFill(['counsellor_payout_id' => $payout->id])->save();
    OrganizationPayout::factory()->create([
        'organization_id' => $organization->id, 'amount' => SPAR_POISON, 'status' => CounsellorPayoutStatusEnum::succeeded->value, 'is_simulated' => true,
    ]);
    // Another period: marking the poison real (below) mustn't collide with the real invoice's unique key.
    sparInvoice($organization, 2, SPAR_POISON, true);

    sparPayment($therapy, $client, SPAR_POISON, true, [
        'reference' => ChargeOrganizationForModelAction::REFERENCE_PREFIX.'sim_'.Str::uuid(), 'organization_id' => $organization->id,
        'status' => TransactionStatusEnum::pending->value, 'created_at' => now()->subHours(2),
    ]);
    // SCRUM-566: money the organisation's reconciliation would count if it were real -- a paid pay-per-use charge and
    // a settled retainer invoice (yet another period).
    sparPayment($therapy, $client, SPAR_POISON, true, [
        'reference' => ChargeOrganizationForModelAction::REFERENCE_PREFIX.'sim_'.Str::uuid(), 'organization_id' => $organization->id,
    ]);
    sparInvoice($organization, 4, SPAR_POISON, true)->update(['status' => OrganizationInvoiceStatusEnum::settled->value, 'amount' => SPAR_POISON]);
    Refund::factory()->create([
        'transaction_id' => sparPayment($therapy, $client, SPAR_POISON, true)->id, 'amount' => SPAR_POISON,
        'status' => RefundStatusEnum::pending->value, 'created_at' => now()->subDays(10), 'is_simulated' => true,
    ]);
    // SCRUM-568: a failed simulated refund -- what the admin to-do list would count if it were real.
    Refund::factory()->create([
        'transaction_id' => sparPayment($therapy, $client, SPAR_POISON, true)->id, 'amount' => SPAR_POISON,
        'status' => RefundStatusEnum::failed->value, 'is_simulated' => true,
    ]);
    // SCRUM-569 (M7): the rest of what the admin finance pages and the platform figures would count if it were real -- a
    // completed simulated refund, a refund request about a simulated payment (a request reads its payment's flag), a
    // succeeded simulated payout (another counsellor's: the world counsellor's own payout state stays as it was), a
    // simulated earning with a fee taken and a fee waived, a failed simulated invoice (yet another period), and a paid
    // therapy started while simulated whose payment settings were wiped (the paid-therapies audit).
    Refund::factory()->create([
        'transaction_id' => sparPayment($therapy, $client, SPAR_POISON, true)->id, 'amount' => SPAR_POISON,
        'status' => RefundStatusEnum::success->value, 'is_simulated' => true,
    ]);
    $request = new RefundRequest(['type' => RequestTypeEnum::refund->value, 'status' => 'PENDING', 'data' => ['reason' => 'Spar.']]);
    $request->from()->associate($client);
    $request->for()->associate(sparPayment($therapy, $client, SPAR_POISON, true));
    $request->save();
    $otherCounsellor = Counsellor::factory()->create(['user_id' => sparUser()]);
    CounsellorPayout::factory()->create([
        'counsellor_id' => $otherCounsellor->id, 'amount' => SPAR_POISON, 'status' => CounsellorPayoutStatusEnum::succeeded->value, 'is_simulated' => true,
    ]);
    CounsellorEarning::factory()->create([
        'transaction_id' => sparPayment($therapy, $client, SPAR_POISON, true)->id, 'counsellor_id' => $otherCounsellor->id,
        'gross_amount' => SPAR_POISON, 'fee_amount' => SPAR_POISON, 'waived_fee_amount' => SPAR_POISON, 'net_amount' => 0, 'currency' => 'GHS', 'is_simulated' => true,
    ]);
    sparInvoice($organization, 5, SPAR_POISON, true)->update(['status' => OrganizationInvoiceStatusEnum::failed->value, 'amount' => SPAR_POISON]);
    sparPaidTherapy($client, $otherCounsellor, ['payment_data' => ['per' => 'PER_THERAPY'], 'payments_simulated_at' => now()->subDay()]);
    // The "started while simulated" marker on both payables (the therapy above carries it too). No M1 aggregate reads
    // a group, but the next one that does is covered.
    GroupTherapy::factory()->create(['payments_simulated_at' => now()->subDay()]);

    CounsellorPayoutAccount::factory()->create(['counsellor_id' => Counsellor::factory()->create(['user_id' => sparUser()])->id, 'is_simulated' => true]);
    OrganizationPayoutAccount::factory()->approved(now()->subDays(5))->create(['is_simulated' => true]);
    OrganizationPaymentInstrument::factory()->create(['authorization_code' => 'sim_AUTH_'.Str::uuid(), 'is_simulated' => true]);
}

// The same poison rows, now marked real.
function sparMarkPoisonReal(): void
{
    foreach (sparSimulatableModels() as $model) {
        $model::query()->whereSimulated()->toBase()->update(['is_simulated' => false]);
    }

    foreach ([Therapy::class, GroupTherapy::class] as $payable) {
        $payable::query()->whereNotNull('payments_simulated_at')->toBase()->update(['payments_simulated_at' => null]);
    }
}

/** @return list<class-string> */
function sparSimulatableModels(): array
{
    return collect(glob(app_path('Models/*.php')))
        ->map(fn (string $path) => 'App\\Models\\'.basename($path, '.php'))
        ->filter(fn (string $class) => in_array(Simulatable::class, class_uses_recursive($class), true))
        ->values()
        ->all();
}

/**
 * Every real aggregate, by name: what it reads or does, as a comparable value.
 *
 * @return array<string, Closure(array): mixed>
 */
function sparAggregates(): array
{
    return [
        // Tier 1: these move real money.
        'counsellor pending balances' => fn (array $world) => GetCounsellorPendingBalancesAction::new()->execute($world['counsellor'], 'GHS'),
        'counsellor payout amount' => fn (array $world) => TriggerCounsellorPayoutAction::new()->execute(
            TriggerPayoutDTO::new()->fromArray(['user' => $world['counsellor']->user]),
        )->only(['amount', 'currency']),
        // SCRUM-565: what Withdraw would pay out (the settings page, the dashboard, the admin overview) -- with the switch
        // off, the real balance only.
        'counsellor payout overview' => fn (array $world) => collect(GetCounsellorPayoutOverviewAction::new()->execute($world['counsellor'], withPendingBalances: true))
            ->only(['availableAmount', 'pendingBalances', 'heldForRefund', 'currency', 'simulated'])->all(),
        'organisation payable balances' => fn (array $world) => GetOrganizationPayableBalancesAction::new()->execute([$world['organization']->id])->all(),
        // SCRUM-567: what the organisation dashboard's Withdraw would pay out -- with the switch off, the real balance only.
        'organisation dashboard payout balance' => fn (array $world) => collect(OrganizationPayoutService::new()->getDashboardSection(
            OrganizationDTO::new()->fromArray(['user' => $world['owner'], 'organization' => $world['organization']]),
        ))->only(['available', 'otherBalances', 'currency', 'simulated', 'canStart'])->all(),
        'organisation payout amount' => fn (array $world) => TriggerOrganizationPayoutAction::new()->execute(
            OrganizationDTO::new()->fromArray(['user' => $world['owner'], 'organization' => $world['organization']]),
        )->only(['amount', 'currency']),
        // SCRUM-566: the sweep settles simulated invoices too (with no Paystack call) -- what must never change is the
        // real money it would collect.
        'retainer invoices settled' => function () {
            SettleDueOrganizationInvoicesAction::new()->execute();

            return Transaction::query()->whereReal()->where('for_type', OrganizationInvoice::class)->orderBy('for_id')->get(['for_id', 'amount'])->toArray();
        },
        // Tier 3: reports. SCRUM-565: the earnings CSV's real section (everything before its simulated one) -- what a
        // counsellor's spreadsheet adds up.
        'counsellor earnings CSV, real section' => function (array $world) {
            $rows = [];

            foreach (ExportCounsellorEarningHistoryAction::new()->execute(PaymentHistoryDTO::new()->fromArray(['user' => $world['counsellor']->user, 'counsellor' => $world['counsellor']])) as $row) {
                if ($row === []) {
                    break;
                }

                $rows[] = $row;
            }

            return $rows;
        },
        // SCRUM-567: the organisation revenue page's real balances (its simulated ones are a separate, labelled section).
        'organisation revenue summary, real balances' => fn (array $world) => GetOrganizationRevenueSummaryAction::new()->execute(
            OrganizationDTO::new()->fromArray(['user' => $world['owner'], 'organization' => $world['organization']]),
        )['balances'],
        // Tier 2: sweeps and alerts. SCRUM-565: the admin to-do list's failed payouts still waiting to be paid again.
        // Its counts are cached for a minute -- flushed, so each measurement counts afresh.
        'admin to-do failed payouts' => function () {
            Cache::flush();

            return collect(GetAdminToDoCountsAction::new()->execute(
                User::factory()->adult()->has(Administrator::factory()->state(['type' => AdministratorTypeEnum::super->value]))->create(),
            ))->firstWhere('key', 'failedPayouts')['count'];
        },
        // SCRUM-568: and the failed refunds waiting on a person.
        'admin to-do failed refunds' => function () {
            Cache::flush();

            return collect(GetAdminToDoCountsAction::new()->execute(
                User::factory()->adult()->has(Administrator::factory()->state(['type' => AdministratorTypeEnum::super->value]))->create(),
            ))->firstWhere('key', 'failedRefunds')['count'];
        },
        // SCRUM-569 (M7): and the organisations with a billing problem.
        'admin to-do organisation billing' => function () {
            Cache::flush();

            return collect(GetAdminToDoCountsAction::new()->execute(sparAdmin()))->firstWhere('key', 'organizationBilling')['count'];
        },
        'stale organisation charges reconciled' => fn () => ReconcileStalePendingOrganizationChargesAction::new()->execute(),
        'stuck refunds checked' => fn () => AlertStuckRefundsAction::new()->execute(),
        // Tier 3 (SCRUM-566): the organisation's reconciliation -- its real totals and real lists.
        'organisation reconciliation totals' => function (array $world) {
            [$dto, $real] = sparReconciliation($world);

            return GetOrganizationReconciliationTotalsAction::new()->execute(
                GetOrganizationFinancedTransactionsAction::new()->query($dto, $real),
                GetOrganizationRetainerInvoicesAction::new()->query($dto, $real),
            );
        },
        'organisation reconciliation real rows' => function (array $world) {
            [$dto, $real] = sparReconciliation($world);

            return [
                GetOrganizationFinancedTransactionsAction::new()->query($dto, $real)->pluck('transactions.id')->sort()->values()->all(),
                GetOrganizationRetainerInvoicesAction::new()->query($dto, $real)->pluck('organization_invoices.id')->sort()->values()->all(),
            ];
        },
        // Tier 3 (SCRUM-569, M7): the admin finance pages' real figures and lists, as the pages send them, and the paid-
        // therapies audit's exit code (what a report or a script acts on).
        'admin overview platform money' => function () {
            Cache::flush();
            $all = sparPageProps(route('administrator'))['stats']['periods']['all']['current'];

            return [$all['money'], $all['commissionWaived']];
        },
        'admin payouts page, real lists' => fn () => [
            sparIds(sparPageProps(route('administrator.payouts'))['payoutHistory']['data']),
            collect(sparPageProps(route('administrator.payouts', ['tab' => 'organisations']))['payableOrganizations']['data'])
                ->map(fn (array $row) => [$row['id'], $row['available'], $row['otherBalances']])->all(),
            sparIds(sparPageProps(route('administrator.payouts', ['tab' => 'organisations']))['organizationPayouts']['data']),
        ],
        'admin refund requests page, real lists' => function () {
            $props = sparPageProps(route('administrator.refund_requests'));

            return [sparIds($props['refundRequests']['data']), sparIds($props['failedRefunds']['data'])];
        },
        'admin organisation billing page, real list' => fn () => collect(sparPageProps(route('administrator.organization_billing'))['organizations']['data'])
            ->map(fn (array $row) => [$row['id'], $row['latestFailedInvoice']['id'] ?? null])->all(),
        'paid-therapies audit exit code' => fn () => Artisan::call('payments:audit-paid-therapies'),
    ];
}

function sparAdmin(): User
{
    return User::factory()->adult()->has(Administrator::factory()->state(['type' => AdministratorTypeEnum::super->value]))->create();
}

// An admin page's props, as a super administrator gets them.
function sparPageProps(string $url): array
{
    return test()->actingAs(sparAdmin())->get($url)->assertOk()->viewData('page')['props'];
}

function sparIds(array $rows): array
{
    return collect($rows)->pluck('id')->sort()->values()->all();
}

/** @return array{0: OrganizationDTO, 1: PaymentHistoryDTO} the owner's view of the organisation, real rows only */
function sparReconciliation(array $world): array
{
    return [
        OrganizationDTO::new()->fromArray(['user' => $world['owner'], 'organization' => $world['organization']]),
        PaymentHistoryDTO::new()->fromArray(['simulated' => false]),
    ];
}

// Inside a transaction that is rolled back: an aggregate that acts leaves no trace for the next measurement.
function sparMeasure(string $aggregate, array $world): mixed
{
    DB::beginTransaction();

    try {
        return sparAggregates()[$aggregate]($world);
    } finally {
        DB::rollBack();
    }
}

test('a real aggregate never counts a simulated row', function (string $aggregate) {
    $world = sparRealWorld();
    $real = sparMeasure($aggregate, $world);

    sparPoison($world);

    expect(sparMeasure($aggregate, $world))->toEqual($real);

    // The same rows, real: now the aggregate must see them -- the poison was in its reach.
    sparMarkPoisonReal();

    expect(sparMeasure($aggregate, $world))->not->toEqual($real);
})->with(array_keys(sparAggregates()));

test('the poison covers every money type', function () {
    sparPoison(sparRealWorld());

    foreach (sparSimulatableModels() as $model) {
        expect($model::query()->whereSimulated()->exists())->toBeTrue("{$model} has no simulated poison row");
    }

    foreach ([Therapy::class, GroupTherapy::class] as $payable) {
        expect($payable::query()->whereNotNull('payments_simulated_at')->exists())->toBeTrue("{$payable} has no simulated poison row");
    }
});

// The settlement action itself, not only the sweep: a simulated invoice is settled with no Paystack call (SCRUM-566:
// "nothing to pay"), and a simulated card never pays a real one.
test('a simulated invoice is settled without Paystack', function () {
    $world = sparRealWorld();
    $invoice = sparInvoice($world['organization'], 3, 4500, true);

    $transaction = SettleOrganizationInvoiceAction::new()->execute($invoice);

    expect($transaction->is_simulated)->toBeTrue()
        ->and(SimulatedPayments::isSimulatedIdentifier($transaction->reference))->toBeTrue();

    (new ProcessOrganizationInvoiceSettlementJob($transaction->id))->handle();

    expect($invoice->fresh()->status)->toBe(OrganizationInvoiceStatusEnum::settled->value)
        ->and($world['organization']->fresh()->isBillingSuspended())->toBeFalse();
    Http::assertNothingSent();
});

test('a real invoice is never charged to a simulated card', function () {
    $world = sparRealWorld();
    Log::spy();
    $world['organization']->paymentInstrument()->update(['is_simulated' => true]);
    $invoice = OrganizationInvoice::query()->where('organization_id', $world['organization']->id)->sole();

    // SCRUM-566: claimed, then failed by the job for want of a real card (the invoice fails, billing is suspended) --
    // never charged, and never left open forever.
    $transaction = SettleOrganizationInvoiceAction::new()->execute($invoice);
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message) => str_contains($message, 'only payment instrument is a simulated one'));

    (new ProcessOrganizationInvoiceSettlementJob($transaction->id))->handle();

    expect($transaction->fresh()->status)->toBe(TransactionStatusEnum::failed->value)
        ->and($invoice->fresh()->status)->toBe(OrganizationInvoiceStatusEnum::failed->value);
    Http::assertNothingSent();
});
