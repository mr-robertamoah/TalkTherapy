<?php

use App\Actions\Organization\ComputeOrganizationRevenueShareAction;
use App\Actions\Organization\ResolveCounsellorRevenueShareTermsAction;
use App\Actions\PaymentHistory\ExportCounsellorEarningHistoryAction;
use App\Actions\Payout\GetCounsellorPayoutOverviewAction;
use App\Actions\Transaction\GenerateCounsellorEarningsAction;
use App\Actions\Transaction\ReconcileRefundedTransactionEarningsAction;
use App\Enums\CounsellorEarningStatusEnum;
use App\Enums\CounsellorGroupTherapyStateEnum;
use App\Enums\OrganizationCounsellorCompensationTypeEnum;
use App\Enums\OrganizationCounsellorStatusEnum;
use App\Enums\OrganizationEarningStatusEnum;
use App\Enums\OrganizationEarningStatusSourceEnum;
use App\Enums\TherapyPaymentTypeEnum;
use App\Enums\TransactionStatusEnum;
use App\Models\Counsellor;
use App\Models\CounsellorEarning;
use App\Models\CounsellorPayout;
use App\Models\GroupTherapy;
use App\Models\Organization;
use App\Models\OrganizationCounsellor;
use App\Models\OrganizationCounsellorCompensation;
use App\Models\OrganizationEarning;
use App\Models\OrganizationInvoice;
use App\Models\OrganizationInvoiceLine;
use App\Models\PlatformFeeWaiver;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Csv;
use Database\Seeders\OrganizationRevenueShareSplitDemoSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\View;
use Illuminate\Testing\TestResponse;

// SCRUM-542 (P8-2): a provider organisation's agreed revenue share (SCRUM-541) is split off a counsellor's earning from
// a personal payment as the earning is generated -- an organization_earnings row, and the counsellor's net reduced by
// it, so gross = fee + organisation share + net on every earning. Behind PAYMENTS_ORGANIZATION_REVENUE_SHARE_ENABLED.
// Helpers are file-local and orss_-prefixed (the suite runs --parallel).

beforeEach(function () {
    config([
        'settings.platform_fee_percentage' => 10,
        'payments.organization_revenue_share.enabled' => true,
    ]);
});

function orss_counsellor(string $name = 'Esi Counsellor'): Counsellor
{
    return Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id, 'name' => $name]);
}

function orss_provider(array $attributes = []): Organization
{
    return Organization::factory()->create([
        'name' => 'Accra Care Clinic', 'is_provider' => true, 'is_consumer' => false, 'verified_at' => now()->subMonth(),
        ...$attributes,
    ]);
}

// The counsellor's affiliation with $organization, with terms carrying $bps (null: no share) effective from $from.
function orss_terms(
    Counsellor $counsellor,
    Organization $organization,
    ?int $bps = 2000,
    string $status = 'ACTIVE',
    mixed $from = null,
): OrganizationCounsellorCompensation {
    $affiliation = OrganizationCounsellor::query()->firstOrCreate(
        ['organization_id' => $organization->id, 'counsellor_id' => $counsellor->id],
        ['status' => $status, 'source' => 'INVITED'],
    );

    return OrganizationCounsellorCompensation::factory()->create([
        'organization_counsellor_id' => $affiliation->id,
        'type' => OrganizationCounsellorCompensationTypeEnum::free->value,
        'revenue_share_bps' => $bps,
        'effective_from' => $from ?? now()->subWeek(),
    ]);
}

function orss_therapy(Counsellor $counsellor): Therapy
{
    return Therapy::factory()->create([
        'addedby_type' => User::class,
        'addedby_id' => User::factory()->adult(),
        'counsellor_id' => $counsellor->id,
        'payment_type' => TherapyPaymentTypeEnum::paid->value,
    ]);
}

function orss_group(array $counsellors, array $paymentData = ['shareEqually' => true]): GroupTherapy
{
    $group = GroupTherapy::factory()->create([
        'addedby_type' => User::class,
        'addedby_id' => User::factory()->adult(),
        'payment_type' => TherapyPaymentTypeEnum::paid->value,
        'payment_data' => ['per' => 'PER_THERAPY', 'amount' => 100, 'currency' => 'GHS', ...$paymentData],
    ]);

    foreach ($counsellors as $counsellor) {
        // SCRUM-595: joined well before any session -- one who joined after a session ended isn't paid for it.
        $group->counsellors()->attach($counsellor->id, ['state' => CounsellorGroupTherapyStateEnum::active->value, 'role' => 'NORMAL', 'created_at' => now()->subYear()]);
    }

    return $group;
}

// A successful payment for $for -- a client's own unless $attributes says otherwise.
function orss_paid($for, int $amount = 10000, array $attributes = []): Transaction
{
    $transaction = Transaction::factory()->create([
        'for_type' => $for::class, 'for_id' => $for->id, 'amount' => $amount, 'currency' => 'GHS',
        'status' => TransactionStatusEnum::success->value,
        ...$attributes,
    ]);

    GenerateCounsellorEarningsAction::new()->execute($transaction);

    return $transaction;
}

function orss_amounts(CounsellorEarning $earning): array
{
    return $earning->only('gross_amount', 'fee_amount', 'waived_fee_amount', 'organization_share_amount', 'net_amount', 'revenue_share_organization_id');
}

function orss_expect_invariant(): void
{
    $earnings = CounsellorEarning::query()->with('organizationEarning')->get();
    expect($earnings)->not->toBeEmpty();

    foreach ($earnings as $earning) {
        expect($earning->fee_amount + $earning->organization_share_amount + $earning->net_amount)->toBe($earning->gross_amount, "earning {$earning->id}")
            ->and($earning->net_amount)->toBeGreaterThanOrEqual(0)
            ->and($earning->organizationEarning?->amount ?? 0)->toBe($earning->organization_share_amount)
            ->and($earning->organizationEarning?->organization_id)->toBe($earning->revenue_share_organization_id);
    }
}

function orss_csv(TestResponse $response): array
{
    $lines = array_filter(explode("\n", substr($response->streamedContent(), strlen(Csv::BOM))), fn ($line) => $line !== '');

    return array_values(array_map(fn ($line) => str_getcsv($line, escape: ''), $lines));
}

// --- the flag ---------------------------------------------------------------------------------------------------------

test('with the flag off nothing is split: no organisation earning, and the counsellor keeps gross minus fee', function () {
    config(['payments.organization_revenue_share.enabled' => false]);
    $counsellor = orss_counsellor();
    orss_terms($counsellor, orss_provider());

    $transaction = orss_paid(orss_therapy($counsellor));

    expect(orss_amounts($transaction->earnings()->sole()))->toBe([
        'gross_amount' => 10000, 'fee_amount' => 1000, 'waived_fee_amount' => 0, 'organization_share_amount' => 0, 'net_amount' => 9000, 'revenue_share_organization_id' => null,
    ]);
    expect(OrganizationEarning::query()->count())->toBe(0);
});

// --- personal payments ------------------------------------------------------------------------------------------------

test('a personal therapy payment with a 20% share: the organisation gets 20% of gross minus fee', function () {
    $counsellor = orss_counsellor();
    $organization = orss_provider();
    $terms = orss_terms($counsellor, $organization);

    $transaction = orss_paid(orss_therapy($counsellor));

    $earning = $transaction->earnings()->sole();
    expect(orss_amounts($earning))->toBe([
        'gross_amount' => 10000, 'fee_amount' => 1000, 'waived_fee_amount' => 0, 'organization_share_amount' => 1800, 'net_amount' => 7200, 'revenue_share_organization_id' => $organization->id,
    ]);

    $share = OrganizationEarning::query()->sole();
    expect($share->only('organization_id', 'counsellor_earning_id', 'transaction_id', 'counsellor_id', 'organization_counsellor_compensation_id', 'base_amount', 'share_bps', 'amount', 'currency', 'status'))->toBe([
        'organization_id' => $organization->id,
        'counsellor_earning_id' => $earning->id,
        'transaction_id' => $transaction->id,
        'counsellor_id' => $counsellor->id,
        'organization_counsellor_compensation_id' => $terms->id,
        'base_amount' => 9000,
        'share_bps' => 2000,
        'amount' => 1800,
        'currency' => 'GHS',
        'status' => OrganizationEarningStatusEnum::pending->value,
    ]);
    expect($share->statusHistories()->get()->map->only('status', 'source', 'actor_id')->all())->toBe([
        ['status' => OrganizationEarningStatusEnum::pending->value, 'source' => OrganizationEarningStatusSourceEnum::generation->value, 'actor_id' => null],
    ]);
    expect($earning->organizationEarning->is($share))->toBeTrue()
        ->and($organization->organizationEarnings()->sole()->is($share))->toBeTrue()
        ->and($earning->revenueShareOrganization->is($organization))->toBeTrue();
});

test('a personal session payment is split the same way', function () {
    $counsellor = orss_counsellor();
    $organization = orss_provider();
    orss_terms($counsellor, $organization, 2500);
    $session = Session::factory()->create(['for_id' => orss_therapy($counsellor)->id, 'for_type' => Therapy::class]);

    $transaction = orss_paid($session, 8000);

    expect(orss_amounts($transaction->earnings()->sole()))->toBe([
        'gross_amount' => 8000, 'fee_amount' => 800, 'waived_fee_amount' => 0, 'organization_share_amount' => 1800, 'net_amount' => 5400, 'revenue_share_organization_id' => $organization->id,
    ]);
    expect(OrganizationEarning::query()->sole()->only('base_amount', 'amount'))->toBe(['base_amount' => 7200, 'amount' => 1800]);
});

test('a group payment splits each counsellor\'s earning by their own terms -- one shares, the other doesn\'t', function () {
    $sharing = orss_counsellor('Sharing');
    $solo = orss_counsellor('Solo');
    $organization = orss_provider();
    orss_terms($sharing, $organization, 2000);
    // Affiliated with the same clinic, but on terms with no share.
    orss_terms($solo, $organization, null);

    $transaction = orss_paid(orss_group([$sharing, $solo]), 10000);

    $earnings = $transaction->earnings()->get()->keyBy('counsellor_id');
    expect(orss_amounts($earnings[$sharing->id]))->toBe([
        'gross_amount' => 5000, 'fee_amount' => 500, 'waived_fee_amount' => 0, 'organization_share_amount' => 900, 'net_amount' => 3600, 'revenue_share_organization_id' => $organization->id,
    ])->and(orss_amounts($earnings[$solo->id]))->toBe([
        'gross_amount' => 5000, 'fee_amount' => 500, 'waived_fee_amount' => 0, 'organization_share_amount' => 0, 'net_amount' => 4500, 'revenue_share_organization_id' => null,
    ]);
    expect(OrganizationEarning::query()->sole()->counsellor_earning_id)->toBe($earnings[$sharing->id]->id);
});

test('a group whose two counsellors share with two different organisations pays each its own counsellor\'s share', function () {
    $first = orss_counsellor('First');
    $second = orss_counsellor('Second');
    $clinicA = orss_provider(['name' => 'Clinic A']);
    $clinicB = orss_provider(['name' => 'Clinic B']);
    orss_terms($first, $clinicA, 1000);
    orss_terms($second, $clinicB, 5000);

    // SCRUM-594: an old 80% setting no longer shrinks the counsellors' part -- the whole payment is theirs.
    orss_paid(orss_group([$first, $second], ['shareEqually' => false, 'sharePercentage' => 80]), 10000);

    // 5000 each; fee 500; base 4500.
    expect(OrganizationEarning::query()->orderBy('amount')->get()->map->only('organization_id', 'counsellor_id', 'amount')->all())->toBe([
        ['organization_id' => $clinicA->id, 'counsellor_id' => $first->id, 'amount' => 450],
        ['organization_id' => $clinicB->id, 'counsellor_id' => $second->id, 'amount' => 2250],
    ]);
    orss_expect_invariant();
});

// --- fee waivers (proposal section 6, option A) -------------------------------------------------------------------------

test('when the fee is waived the counsellor keeps the whole waived amount; the share is on the un-waived net', function () {
    $waiver = PlatformFeeWaiver::factory()->create();
    $counsellor = orss_counsellor();
    $organization = orss_provider();
    orss_terms($counsellor, $organization);

    $transaction = orss_paid(orss_therapy($counsellor));

    // Without the waiver: fee 1000, share 1800, net 7200. With it: no fee, the same share, and the 1000 is the
    // counsellor's -- net 8200.
    $earning = $transaction->earnings()->sole();
    expect(orss_amounts($earning))->toBe([
        'gross_amount' => 10000, 'fee_amount' => 0, 'waived_fee_amount' => 1000, 'organization_share_amount' => 1800, 'net_amount' => 8200, 'revenue_share_organization_id' => $organization->id,
    ])->and($earning->platform_fee_waiver_id)->toBe($waiver->id);
    expect(OrganizationEarning::query()->sole()->only('base_amount', 'amount'))->toBe(['base_amount' => 9000, 'amount' => 1800]);
});

test('a counsellor\'s own waiver in a group: only they keep their waived fee, each share is on the un-waived net', function () {
    $waived = orss_counsellor('Waived');
    $charged = orss_counsellor('Charged');
    $organization = orss_provider();
    orss_terms($waived, $organization, 2000);
    orss_terms($charged, $organization, 2000);
    PlatformFeeWaiver::factory()->forCounsellor($waived)->create();

    $transaction = orss_paid(orss_group([$waived, $charged]), 10000);

    $earnings = $transaction->earnings()->get()->keyBy('counsellor_id');
    expect(orss_amounts($earnings[$waived->id]))->toMatchArray(['fee_amount' => 0, 'waived_fee_amount' => 500, 'organization_share_amount' => 900, 'net_amount' => 4100])
        ->and(orss_amounts($earnings[$charged->id]))->toMatchArray(['fee_amount' => 500, 'waived_fee_amount' => 0, 'organization_share_amount' => 900, 'net_amount' => 3600]);
    orss_expect_invariant();
});

// --- the computation ------------------------------------------------------------------------------------------------

test('the share is rounded down to the pesewa, and the part of a pesewa stays with the counsellor', function () {
    $compute = ComputeOrganizationRevenueShareAction::new();

    expect($compute->execute(10001, 1000, 0, 1250))->toBe(['baseAmount' => 9001, 'amount' => 1125, 'netAmount' => 7876])
        ->and($compute->execute(10, 1, 0, 3333))->toBe(['baseAmount' => 9, 'amount' => 2, 'netAmount' => 7])
        ->and($compute->execute(10, 1, 0, 1))->toBe(['baseAmount' => 9, 'amount' => 0, 'netAmount' => 9]);
});

test('the share never takes more than was collected', function () {
    $compute = ComputeOrganizationRevenueShareAction::new();

    // 100%: the organisation takes everything after the fee...
    expect($compute->execute(10000, 1000, 0, 10000))->toBe(['baseAmount' => 9000, 'amount' => 9000, 'netAmount' => 0])
        // ...but never a waived fee, which stays the counsellor's.
        ->and($compute->execute(10000, 0, 1000, 10000))->toBe(['baseAmount' => 9000, 'amount' => 9000, 'netAmount' => 1000])
        // A fee as large as (or, impossibly, larger than) the gross leaves nothing to share.
        ->and($compute->execute(1000, 1000, 0, 5000))->toBe(['baseAmount' => 0, 'amount' => 0, 'netAmount' => 0])
        ->and($compute->execute(1000, 1500, 0, 5000))->toBe(['baseAmount' => 0, 'amount' => 0, 'netAmount' => 0])
        ->and($compute->execute(0, 0, 0, 2000))->toBe(['baseAmount' => 0, 'amount' => 0, 'netAmount' => 0]);
});

test('out-of-range basis points, negative amounts and overflow are refused', function (array $arguments) {
    expect(fn () => ComputeOrganizationRevenueShareAction::new()->execute(...$arguments))->toThrow(InvalidArgumentException::class);
})->with([
    'over 100%' => [[10000, 1000, 0, 10001]],
    'negative bps' => [[10000, 1000, 0, -1]],
    'negative gross' => [[-1, 0, 0, 2000]],
    'negative fee' => [[10000, -1, 0, 2000]],
    'negative waived fee' => [[10000, 0, -1, 2000]],
    'overflow' => [[PHP_INT_MAX, 0, 0, 2000]],
]);

test('a share that rounds to nothing writes no organisation earning', function () {
    $counsellor = orss_counsellor();
    orss_terms($counsellor, orss_provider(), 1);

    $transaction = orss_paid(orss_therapy($counsellor), 100);

    expect(orss_amounts($transaction->earnings()->sole()))->toMatchArray(['fee_amount' => 10, 'organization_share_amount' => 0, 'net_amount' => 90, 'revenue_share_organization_id' => null]);
    expect(OrganizationEarning::query()->count())->toBe(0);
});

test('terms out of range never strand a successful payment: the counsellor keeps the earning whole', function () {
    $counsellor = orss_counsellor();
    $terms = orss_terms($counsellor, orss_provider());
    // Not possible through the negotiation (0..10000 is validated there).
    $terms->forceFill(['revenue_share_bps' => 20000])->saveQuietly();

    $transaction = orss_paid(orss_therapy($counsellor));

    expect(orss_amounts($transaction->earnings()->sole()))->toMatchArray(['organization_share_amount' => 0, 'net_amount' => 9000, 'revenue_share_organization_id' => null]);
    expect(OrganizationEarning::query()->count())->toBe(0);
});

// --- idempotency --------------------------------------------------------------------------------------------------------

test('generating twice (a retry or webhook replay) writes one earning and one organisation earning', function () {
    $counsellor = orss_counsellor();
    orss_terms($counsellor, orss_provider());
    $transaction = orss_paid(orss_therapy($counsellor));

    GenerateCounsellorEarningsAction::new()->execute($transaction);
    GenerateCounsellorEarningsAction::new()->execute($transaction->fresh());

    expect(CounsellorEarning::query()->count())->toBe(1)
        ->and(OrganizationEarning::query()->count())->toBe(1)
        ->and(OrganizationEarning::query()->sole()->statusHistories()->count())->toBe(1);
});

test('the database refuses a second organisation earning for the same counsellor earning', function () {
    $counsellor = orss_counsellor();
    orss_terms($counsellor, orss_provider());
    orss_paid(orss_therapy($counsellor));
    $share = OrganizationEarning::query()->sole();

    expect(fn () => OrganizationEarning::query()->create($share->only(
        'organization_id', 'counsellor_earning_id', 'transaction_id', 'counsellor_id', 'organization_counsellor_compensation_id',
        'base_amount', 'share_bps', 'amount', 'currency', 'status',
    )))->toThrow(QueryException::class);
});

// --- no share when the organisation is the payer --------------------------------------------------------------------

test('an organisation card charge takes no share, even from a counsellor who shares with a clinic', function () {
    $counsellor = orss_counsellor();
    orss_terms($counsellor, orss_provider());
    $payer = Organization::factory()->create(['is_consumer' => true, 'verified_at' => now()]);

    $transaction = orss_paid(orss_therapy($counsellor), 10000, [
        'organization_id' => $payer->id,
        'breakdown' => ['lines' => [['counsellor_id' => $counsellor->id, 'net_amount' => 9000, 'fee_amount' => 1000]]],
    ]);

    expect(orss_amounts($transaction->earnings()->sole()))->toMatchArray(['organization_share_amount' => 0, 'net_amount' => 9000, 'revenue_share_organization_id' => null]);
    expect(OrganizationEarning::query()->count())->toBe(0);
});

test('an old organisation charge without a breakdown (recomputed from its terms) takes no share', function () {
    $counsellor = orss_counsellor();
    orss_terms($counsellor, orss_provider());
    $payer = Organization::factory()->create(['is_consumer' => true, 'verified_at' => now()]);
    $affiliation = OrganizationCounsellor::factory()->create(['organization_id' => $payer->id, 'counsellor_id' => $counsellor->id, 'status' => OrganizationCounsellorStatusEnum::active->value]);
    OrganizationCounsellorCompensation::factory()->create(['organization_counsellor_id' => $affiliation->id, 'type' => OrganizationCounsellorCompensationTypeEnum::fixed->value, 'amount' => 8000]);

    $transaction = orss_paid(orss_therapy($counsellor), 9000, ['organization_id' => $payer->id]);

    expect(orss_amounts($transaction->earnings()->sole()))->toMatchArray(['gross_amount' => 9000, 'organization_share_amount' => 0, 'net_amount' => 8000]);
    expect(OrganizationEarning::query()->count())->toBe(0);
});

test('a retainer settlement takes no share', function () {
    $counsellor = orss_counsellor();
    orss_terms($counsellor, orss_provider());
    $invoice = OrganizationInvoice::factory()->create(['amount' => 5000]);
    OrganizationInvoiceLine::factory()->create(['organization_invoice_id' => $invoice->id, 'counsellor_id' => $counsellor->id, 'net_amount' => 4500, 'fee_amount' => 500]);

    $transaction = orss_paid($invoice, 5000);

    expect(orss_amounts($transaction->earnings()->sole()))->toMatchArray(['organization_share_amount' => 0, 'net_amount' => 4500, 'revenue_share_organization_id' => null]);
    expect(OrganizationEarning::query()->count())->toBe(0);
});

test('a payment-method check (for an organisation) makes no earning and no share', function () {
    $counsellor = orss_counsellor();
    $organization = orss_provider();
    orss_terms($counsellor, $organization);

    orss_paid($organization, 100, ['organization_id' => $organization->id]);

    expect(CounsellorEarning::query()->count())->toBe(0)
        ->and(OrganizationEarning::query()->count())->toBe(0);
});

// --- no share when the terms don't apply ----------------------------------------------------------------------------

test('no share when the affiliation or the organisation does not qualify', function (Closure $setUp) {
    $counsellor = orss_counsellor();
    $setUp($counsellor);

    $transaction = orss_paid(orss_therapy($counsellor));

    expect(orss_amounts($transaction->earnings()->sole()))->toMatchArray(['organization_share_amount' => 0, 'net_amount' => 9000, 'revenue_share_organization_id' => null]);
    expect(OrganizationEarning::query()->count())->toBe(0);
})->with([
    'the affiliation ended' => [fn (Counsellor $counsellor) => orss_terms($counsellor, orss_provider(), status: OrganizationCounsellorStatusEnum::ended->value)],
    'the affiliation is pending' => [fn (Counsellor $counsellor) => orss_terms($counsellor, orss_provider(), status: OrganizationCounsellorStatusEnum::pending->value)],
    'the organisation is not verified' => [fn (Counsellor $counsellor) => orss_terms($counsellor, orss_provider(['verified_at' => null]))],
    'the organisation is not a provider' => [fn (Counsellor $counsellor) => orss_terms($counsellor, orss_provider(['is_provider' => false, 'is_consumer' => true]))],
    'the organisation was deleted' => [function (Counsellor $counsellor) {
        $organization = orss_provider();
        orss_terms($counsellor, $organization);
        $organization->delete();
    }],
    'the terms carry no share' => [fn (Counsellor $counsellor) => orss_terms($counsellor, orss_provider(), null)],
    'the terms are a 0% share' => [fn (Counsellor $counsellor) => orss_terms($counsellor, orss_provider(), 0)],
    'the terms take effect after the payment started' => [fn (Counsellor $counsellor) => orss_terms($counsellor, orss_provider(), from: now()->addMinute())],
    'newer terms in effect dropped the share' => [function (Counsellor $counsellor) {
        $organization = orss_provider();
        orss_terms($counsellor, $organization, 2000, from: now()->subMonth());
        orss_terms($counsellor, $organization, null, from: now()->subDay());
    }],
    'another counsellor shares, not this one' => [fn () => orss_terms(orss_counsellor('Other'), orss_provider())],
]);

test('the terms in effect when checkout started apply, not terms agreed since', function () {
    $counsellor = orss_counsellor();
    $organization = orss_provider();
    $old = orss_terms($counsellor, $organization, 1000, from: now()->subMonth());
    $therapy = orss_therapy($counsellor);
    $transaction = Transaction::factory()->create([
        'for_type' => Therapy::class, 'for_id' => $therapy->id, 'amount' => 10000, 'currency' => 'GHS',
        'status' => TransactionStatusEnum::success->value, 'created_at' => now()->subHour(),
    ]);
    // Agreed after the client started paying.
    orss_terms($counsellor, $organization, 3000, from: now()->subMinutes(10));

    GenerateCounsellorEarningsAction::new()->execute($transaction);

    expect(OrganizationEarning::query()->sole()->only('organization_counsellor_compensation_id', 'share_bps', 'amount'))
        ->toBe(['organization_counsellor_compensation_id' => $old->id, 'share_bps' => 1000, 'amount' => 900]);
});

test('if two clinics\' terms were ever in effect at once, the most recently effective one is taken, and logged', function () {
    Log::spy();
    $counsellor = orss_counsellor();
    orss_terms($counsellor, orss_provider(['name' => 'Older']), 1000, from: now()->subMonth());
    $newer = orss_terms($counsellor, orss_provider(['name' => 'Newer']), 3000, from: now()->subWeek());

    expect(ResolveCounsellorRevenueShareTermsAction::new()->execute($counsellor, now())->is($newer))->toBeTrue();
    Log::shouldHaveReceived('warning')->withArgs(fn ($message) => str_contains($message, 'More than one organisation'))->once();
});

// --- never more than is agreed now (security review) ----------------------------------------------------------------

// A 20% share agreed a month ago, the affiliation ended, checkout started an hour ago, and the counsellor re-affiliated
// since on $newBps (null: no share) -- the payment succeeds now.
function orss_reaffiliated_payment(Counsellor $counsellor, Organization $organization, ?int $newBps): Transaction
{
    $old = orss_terms($counsellor, $organization, 2000, from: now()->subMonth());
    $affiliation = $old->organizationCounsellor;
    $affiliation->end(User::factory()->adult()->create(), 'Left the clinic.');
    $transaction = Transaction::factory()->create([
        'for_type' => Therapy::class, 'for_id' => orss_therapy($counsellor)->id, 'amount' => 10000, 'currency' => 'GHS',
        'status' => TransactionStatusEnum::success->value, 'created_at' => now()->subHour(),
    ]);
    $affiliation->reaffiliate('INVITED');
    orss_terms($counsellor, $organization, $newBps, from: now()->subMinutes(5));
    $affiliation->activate();

    GenerateCounsellorEarningsAction::new()->execute($transaction);

    return $transaction;
}

test('a share agreed before the affiliation ended is not taken once new terms without one are in force', function () {
    $counsellor = orss_counsellor();

    $transaction = orss_reaffiliated_payment($counsellor, orss_provider(), null);

    expect(orss_amounts($transaction->earnings()->sole()))->toMatchArray(['organization_share_amount' => 0, 'net_amount' => 9000, 'revenue_share_organization_id' => null]);
    expect(OrganizationEarning::query()->count())->toBe(0);
});

test('re-affiliated on a smaller share, the smaller share is taken, recorded with the terms row it comes from', function () {
    $counsellor = orss_counsellor();
    $organization = orss_provider();

    $transaction = orss_reaffiliated_payment($counsellor, $organization, 1000);

    $current = OrganizationCounsellorCompensation::query()->where('revenue_share_bps', 1000)->sole();
    expect(orss_amounts($transaction->earnings()->sole()))->toMatchArray(['organization_share_amount' => 900, 'net_amount' => 8100, 'revenue_share_organization_id' => $organization->id])
        ->and(OrganizationEarning::query()->sole()->only('organization_counsellor_compensation_id', 'share_bps', 'amount'))
        ->toBe(['organization_counsellor_compensation_id' => $current->id, 'share_bps' => 1000, 'amount' => 900]);
});

test('a share raised after checkout started still takes the lower share in effect then', function () {
    $counsellor = orss_counsellor();
    $organization = orss_provider();
    $old = orss_terms($counsellor, $organization, 1500, from: now()->subMonth());
    $therapy = orss_therapy($counsellor);
    $transaction = Transaction::factory()->create([
        'for_type' => Therapy::class, 'for_id' => $therapy->id, 'amount' => 10000, 'currency' => 'GHS',
        'status' => TransactionStatusEnum::success->value, 'created_at' => now()->subHour(),
    ]);
    orss_terms($counsellor, $organization, 2500, from: now()->subMinutes(5));

    GenerateCounsellorEarningsAction::new()->execute($transaction);

    expect(OrganizationEarning::query()->sole()->only('organization_counsellor_compensation_id', 'share_bps'))
        ->toBe(['organization_counsellor_compensation_id' => $old->id, 'share_bps' => 1500]);
});

// --- more paths ---------------------------------------------------------------------------------------------------------

test('a session of a group splits each counsellor\'s earning by their own terms', function () {
    $sharing = orss_counsellor('Sharing');
    $solo = orss_counsellor('Solo');
    $organization = orss_provider();
    orss_terms($sharing, $organization, 2000);
    $session = Session::factory()->create(['for_id' => orss_group([$sharing, $solo])->id, 'for_type' => GroupTherapy::class]);

    $transaction = orss_paid($session, 10000);

    $earnings = $transaction->earnings()->get()->keyBy('counsellor_id');
    expect(orss_amounts($earnings[$sharing->id]))->toMatchArray(['gross_amount' => 5000, 'organization_share_amount' => 900, 'net_amount' => 3600, 'revenue_share_organization_id' => $organization->id])
        ->and(orss_amounts($earnings[$solo->id]))->toMatchArray(['gross_amount' => 5000, 'organization_share_amount' => 0, 'net_amount' => 4500, 'revenue_share_organization_id' => null]);
    orss_expect_invariant();
});

test('with the flag off the terms are never even looked up', function () {
    config(['payments.organization_revenue_share.enabled' => false]);
    $counsellor = orss_counsellor();
    orss_terms($counsellor, orss_provider());
    $therapy = orss_therapy($counsellor);
    $transaction = Transaction::factory()->create([
        'for_type' => Therapy::class, 'for_id' => $therapy->id, 'amount' => 10000, 'currency' => 'GHS',
        'status' => TransactionStatusEnum::success->value,
    ]);
    $queries = [];
    DB::listen(function ($query) use (&$queries) {
        $queries[] = $query->sql;
    });

    GenerateCounsellorEarningsAction::new()->execute($transaction);

    expect($queries)->not->toBeEmpty()
        ->and(collect($queries)->filter(fn (string $sql) => str_contains($sql, 'organization_counsellor'))->all())->toBe([]);
});

test('an organisation\'s share can\'t be erased by deleting its earning or its payment', function () {
    $counsellor = orss_counsellor();
    orss_terms($counsellor, orss_provider());
    $transaction = orss_paid(orss_therapy($counsellor));

    expect(fn () => $transaction->earnings()->sole()->delete())->toThrow(QueryException::class)
        ->and(fn () => $transaction->delete())->toThrow(QueryException::class)
        ->and(OrganizationEarning::query()->count())->toBe(1);
});

test('the client\'s PDF receipt never mentions the organisation\'s share or the clinic', function () {
    $counsellor = orss_counsellor();
    orss_terms($counsellor, orss_provider(['name' => 'Accra Care Clinic']));
    $client = User::factory()->adult()->create();
    $therapy = orss_therapy($counsellor);
    $therapy->update(['addedby_id' => $client->id]);
    $transaction = orss_paid($therapy, 10000, ['user_id' => $client->id]);
    expect(OrganizationEarning::query()->count())->toBe(1);
    $data = null;
    View::composer('pdf.receipt', function ($view) use (&$data) {
        $data = $view->getData();
    });

    $this->actingAs($client)->get(route('payments.receipt', $transaction->id))->assertOk();

    $html = view('pdf.receipt', collect($data)->except(['__env', 'app', 'errors'])->all())->render();
    expect($html)->toContain('100.00')
        ->not->toContain('Accra Care Clinic')
        ->not->toContain('18.00')
        ->not->toContain('72.00')
        ->not->toContain('share');
});

// --- the invariant ------------------------------------------------------------------------------------------------------

test('gross = fee + organisation share + net on every earning, whatever made it', function () {
    $sharing = orss_counsellor('Sharing');
    $other = orss_counsellor('Other');
    $clinic = orss_provider();
    orss_terms($sharing, $clinic, 2000);
    orss_terms($other, orss_provider(['name' => 'Second Clinic']), 3333);
    $payer = Organization::factory()->create(['is_consumer' => true, 'verified_at' => now()]);
    $therapy = orss_therapy($sharing);

    // Personal: a therapy, a session, an odd amount, groups split equally and by percentage (with a remainder), and
    // one paid during a fee-free period.
    orss_paid($therapy, 10000);
    orss_paid(Session::factory()->create(['for_id' => $therapy->id, 'for_type' => Therapy::class]), 7777);
    orss_paid(orss_therapy($other), 333);
    orss_paid(orss_group([$sharing, $other]), 10001);
    $third = orss_counsellor('Third');
    orss_paid(orss_group([$sharing, $other, $third], ['shareEqually' => false, 'sharePercentage' => 70]), 9999);
    $waiver = PlatformFeeWaiver::factory()->create();
    orss_paid(orss_therapy($other), 12345);
    $waiver->forceFill(['ends_at' => now()->subSecond()])->save();

    // The organisation pays: a card charge, an old charge without a breakdown, and a retainer settlement.
    orss_paid(orss_therapy($sharing), 10000, [
        'organization_id' => $payer->id,
        'breakdown' => ['lines' => [['counsellor_id' => $sharing->id, 'net_amount' => 9000, 'fee_amount' => 1000]]],
    ]);
    $affiliation = OrganizationCounsellor::factory()->create(['organization_id' => $payer->id, 'counsellor_id' => $other->id, 'status' => OrganizationCounsellorStatusEnum::active->value]);
    OrganizationCounsellorCompensation::factory()->create(['organization_counsellor_id' => $affiliation->id, 'type' => OrganizationCounsellorCompensationTypeEnum::fixed->value, 'amount' => 6000]);
    orss_paid(orss_therapy($other), 7000, ['organization_id' => $payer->id]);
    $invoice = OrganizationInvoice::factory()->create(['amount' => 5000]);
    OrganizationInvoiceLine::factory()->create(['organization_invoice_id' => $invoice->id, 'counsellor_id' => $sharing->id, 'net_amount' => 4500, 'fee_amount' => 500]);
    orss_paid($invoice, 5000);

    orss_expect_invariant();

    // Every personal earning (6 payments, 9 earnings) carries its counsellor's share -- but the third counsellor's, who
    // has no terms; none paid by an organisation does.
    $personal = CounsellorEarning::query()->whereHas('transaction', fn ($query) => $query->whereNull('organization_id')->where('for_type', '!=', OrganizationInvoice::class))->get();
    expect($personal)->toHaveCount(9)
        ->and($personal->where('counsellor_id', '!=', $third->id)->every(fn (CounsellorEarning $earning) => $earning->organization_share_amount > 0))->toBeTrue()
        ->and($personal->where('counsellor_id', $third->id)->sole()->organization_share_amount)->toBe(0)
        ->and(CounsellorEarning::query()->whereNotIn('id', $personal->pluck('id'))->count())->toBe(3)
        ->and(CounsellorEarning::query()->whereNotIn('id', $personal->pluck('id'))->where('organization_share_amount', '>', 0)->exists())->toBeFalse()
        ->and(OrganizationEarning::query()->count())->toBe(8);
});

// --- refunds (SCRUM-543 / P8-3 reverses the organisation's share too: RefundReversesOrganizationEarningsTest) -------

test('a refund reverses the counsellor earning and the organisation earning', function () {
    $counsellor = orss_counsellor();
    orss_terms($counsellor, orss_provider());
    $transaction = orss_paid(orss_therapy($counsellor));

    ReconcileRefundedTransactionEarningsAction::new()->execute($transaction);

    expect($transaction->earnings()->sole()->status)->toBe(CounsellorEarningStatusEnum::reversed->value)
        ->and(OrganizationEarning::query()->sole()->status)->toBe(OrganizationEarningStatusEnum::reversed->value);
    orss_expect_invariant();
});

// --- what the counsellor sees -------------------------------------------------------------------------------------------

test('the earnings page, a payout\'s earnings and the CSV show the organisation\'s share and its name', function () {
    $counsellor = orss_counsellor();
    orss_terms($counsellor, orss_provider(['name' => 'Accra Care Clinic']));
    $shared = orss_paid(orss_therapy($counsellor))->earnings()->sole();
    $shared->forceFill(['created_at' => '2026-03-02 10:00:00'])->save();
    config(['payments.organization_revenue_share.enabled' => false]);
    $unshared = orss_paid(orss_therapy($counsellor))->earnings()->sole();
    $unshared->forceFill(['created_at' => '2026-03-01 10:00:00'])->save();
    $payout = CounsellorPayout::factory()->create(['counsellor_id' => $counsellor->id, 'initiated_by_id' => $counsellor->user_id]);
    $shared->update(['counsellor_payout_id' => $payout->id]);
    $this->actingAs($counsellor->user);

    $rows = collect($this->get(route('counsellor.earnings', ['counsellorId' => $counsellor->id]))->assertOk()->viewData('page')['props']['rows']['data'])->keyBy('id');
    expect($rows[$shared->id])->toMatchArray(['grossAmount' => 10000, 'feeAmount' => 1000, 'organizationShareAmount' => 1800, 'organizationName' => 'Accra Care Clinic', 'amount' => 7200])
        ->and($rows[$unshared->id])->toMatchArray(['organizationShareAmount' => 0, 'organizationName' => null, 'amount' => 9000]);

    $this->getJson(route('counsellor.payouts.earnings', ['counsellorId' => $counsellor->id, 'payoutId' => $payout->id]))
        ->assertOk()
        ->assertJsonPath('data.0.organizationShareAmount', 1800)
        ->assertJsonPath('data.0.organizationName', 'Accra Care Clinic');

    $csv = orss_csv($this->get(route('counsellor.earnings.export', ['counsellorId' => $counsellor->id]))->assertOk());
    $columns = array_flip(ExportCounsellorEarningHistoryAction::EARNING_COLUMNS);
    expect($csv[0][$columns['organisation_share']])->toBe('Organisation share')
        ->and($csv[0][$columns['organisation']])->toBe('Shared with')
        ->and([$csv[1][$columns['gross']], $csv[1][$columns['fee']], $csv[1][$columns['organisation_share']], $csv[1][$columns['organisation']], $csv[1][$columns['net']]])
        ->toBe(['100.00', '10.00', '18.00', 'Accra Care Clinic', '72.00'])
        ->and([$csv[2][$columns['organisation_share']], $csv[2][$columns['organisation']], $csv[2][$columns['net']]])->toBe(['', '', '90.00']);
});

test('a share taken by an organisation deleted since still names it', function () {
    $counsellor = orss_counsellor();
    $organization = orss_provider(['name' => 'Closed Clinic']);
    orss_terms($counsellor, $organization);
    orss_paid(orss_therapy($counsellor));
    $organization->delete();

    $row = $this->actingAs($counsellor->user)->get(route('counsellor.earnings', ['counsellorId' => $counsellor->id]))->viewData('page')['props']['rows']['data'][0];

    expect($row)->toMatchArray(['organizationShareAmount' => 1800, 'organizationName' => 'Closed Clinic']);
});

test('a clinic name that looks like a formula is written to the CSV as text', function () {
    $counsellor = orss_counsellor();
    orss_terms($counsellor, orss_provider(['name' => '=HYPERLINK("x")']));
    orss_paid(orss_therapy($counsellor));

    $csv = orss_csv($this->actingAs($counsellor->user)->get(route('counsellor.earnings.export', ['counsellorId' => $counsellor->id])));

    expect($csv[1][array_flip(ExportCounsellorEarningHistoryAction::EARNING_COLUMNS)['organisation']])->toBe('\'=HYPERLINK("x")');
});

test('the Payouts section\'s pending list shows each earning\'s share', function () {
    $counsellor = orss_counsellor();
    orss_terms($counsellor, orss_provider(['name' => 'Accra Care Clinic']));
    orss_paid(orss_therapy($counsellor));

    $overview = GetCounsellorPayoutOverviewAction::new()->execute($counsellor);
    $pending = $overview['pendingEarnings']->resolve();

    expect($pending[0])->toMatchArray(['grossAmount' => 10000, 'feeAmount' => 1000, 'organizationShareAmount' => 1800, 'organizationName' => 'Accra Care Clinic', 'netAmount' => 7200])
        ->and($overview['availableAmount'])->toBe(7200);
});

test('another counsellor, or the clinic\'s owner, can\'t see a counsellor\'s earnings', function () {
    $counsellor = orss_counsellor();
    $organization = orss_provider();
    $owner = User::factory()->adult()->create();
    $organization->admins()->attach($owner->id, ['role' => 'OWNER']);
    orss_terms($counsellor, $organization);
    orss_paid(orss_therapy($counsellor));

    foreach ([orss_counsellor('Other')->user, $owner] as $viewer) {
        foreach (['counsellor.earnings', 'counsellor.earnings.export'] as $name) {
            $this->actingAs($viewer)->get(route($name, ['counsellorId' => $counsellor->id]))->assertForbidden();
        }
    }
});

test('the client\'s own payment row never mentions the organisation\'s share', function () {
    $counsellor = orss_counsellor();
    orss_terms($counsellor, orss_provider(['name' => 'Accra Care Clinic']));
    $transaction = orss_paid(orss_therapy($counsellor));
    $client = User::query()->findOrFail(Therapy::query()->sole()->addedby_id);
    $transaction->update(['user_id' => $client->id]);

    $response = $this->actingAs($client)->get(route('payments'))->assertOk();

    $payment = $response->viewData('page')['props']['payments']['data'][0];
    expect($payment['amount'])->toBe(10000)
        ->and(json_encode($payment))->not->toContain('Accra Care Clinic')->not->toContain('organizationShare');
});

// --- seeded data ----------------------------------------------------------------------------------------------------

test('the demo seeder splits its payments whatever the flag says, and runs again without duplicates', function () {
    config(['payments.organization_revenue_share.enabled' => false]);

    $this->seed(OrganizationRevenueShareSplitDemoSeeder::class);
    $this->seed(OrganizationRevenueShareSplitDemoSeeder::class);

    expect(config('payments.organization_revenue_share.enabled'))->toBeFalse();
    $counsellor = User::query()->where('username', 'revshare_split_demo_counsellor')->sole()->counsellor;
    $clinic = Organization::query()->where('name', OrganizationRevenueShareSplitDemoSeeder::CLINIC)->sole();

    expect($counsellor->earnings()->orderBy('id')->get()->map(fn (CounsellorEarning $earning) => [...orss_amounts($earning), 'status' => $earning->status])->all())->toBe([
        ['gross_amount' => 15000, 'fee_amount' => 1500, 'waived_fee_amount' => 0, 'organization_share_amount' => 2700, 'net_amount' => 10800, 'revenue_share_organization_id' => $clinic->id, 'status' => CounsellorEarningStatusEnum::pending->value],
        ['gross_amount' => 8000, 'fee_amount' => 800, 'waived_fee_amount' => 0, 'organization_share_amount' => 1440, 'net_amount' => 5760, 'revenue_share_organization_id' => $clinic->id, 'status' => CounsellorEarningStatusEnum::pending->value],
        ['gross_amount' => 10000, 'fee_amount' => 1000, 'waived_fee_amount' => 0, 'organization_share_amount' => 1800, 'net_amount' => 7200, 'revenue_share_organization_id' => $clinic->id, 'status' => CounsellorEarningStatusEnum::reversed->value],
    ]);
    expect($clinic->organizationEarnings()->orderBy('id')->get()->map->only('amount', 'status')->all())->toBe([
        ['amount' => 2700, 'status' => OrganizationEarningStatusEnum::pending->value],
        ['amount' => 1440, 'status' => OrganizationEarningStatusEnum::pending->value],
        // The refunded payment's share is reversed with the counsellor's earning (SCRUM-543).
        ['amount' => 1800, 'status' => OrganizationEarningStatusEnum::reversed->value],
    ]);
    orss_expect_invariant();
});
