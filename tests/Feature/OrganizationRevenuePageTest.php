<?php

use App\Actions\Admin\GetPlatformStatsAction;
use App\Actions\Organization\GetOrganizationEarningHistoryAction;
use App\Actions\Organization\GetOrganizationRevenueSummaryAction;
use App\Actions\Organization\Payout\GetOrganizationPayoutHoldAction;
use App\DTOs\OrganizationDTO;
use App\DTOs\PaymentHistoryDTO;
use App\Enums\AdministratorTypeEnum;
use App\Enums\CounsellorEarningStatusEnum;
use App\Enums\CounsellorPayoutStatusEnum;
use App\Enums\OrganizationAdminRoleEnum;
use App\Enums\RefundStatusEnum;
use App\Enums\TransactionStatusEnum;
use App\Exceptions\OrganizationException;
use App\Jobs\ProcessOrganizationPayoutJob;
use App\Models\Administrator;
use App\Models\Counsellor;
use App\Models\CounsellorEarning;
use App\Models\Organization;
use App\Models\OrganizationEarning;
use App\Models\OrganizationMember;
use App\Models\OrganizationPayout;
use App\Models\OrganizationPayoutAccount;
use App\Models\Refund;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use Database\Seeders\OrganizationRevenuePageDemoSeeder;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

// SCRUM-546 (P8-6): the organisation revenue page -- owners and admins only (the actions check), behind the revenue
// share flag; earnings as monthly totals per counsellor, payouts with failures in plain codes; the shared filters and
// 20 a page; nothing that identifies a client, payment, therapy, session or refund; and the platform stats counting
// organisation shares apart. Helpers are file-local and orev-prefixed (--parallel). The `mysql-revenue` group also runs
// on MySQL 8 in CI (the grouped, paged earnings query: date_format, ONLY_FULL_GROUP_BY).

beforeEach(function () {
    // The MySQL CI job builds no frontend, so there is no Vite manifest to render the page shell with.
    $this->withoutVite();
    config(['payments.organization_revenue_share.enabled' => true, 'payments.organization_payout_account.usable_after_hours' => 72]);
    Cache::flush();
    $this->travelTo(Carbon::parse('2026-12-18 12:00:00'));
});

function orevUser(array $attributes = []): User
{
    return User::factory()->adult()->create(['email_verified_at' => now(), ...$attributes]);
}

// A verified provider with an owner, a (non-owner) admin and an approved GHS account past its wait.
function orevOrganization(array $attributes = []): array
{
    $organization = Organization::factory()->create(['name' => 'Orev Organisation', 'is_provider' => true, 'verified_at' => now()->subYear(), ...$attributes]);
    $owner = orevUser();
    $admin = orevUser();
    $organization->admins()->attach($owner->id, ['role' => OrganizationAdminRoleEnum::owner->value]);
    $organization->admins()->attach($admin->id, ['role' => OrganizationAdminRoleEnum::admin->value]);
    OrganizationPayoutAccount::factory()->approved(now()->subDays(10))->create(['organization_id' => $organization->id, 'currency' => 'GHS']);

    return [$organization, $owner, $admin];
}

function orevCounsellor(string $name): Counsellor
{
    return Counsellor::factory()->create(['user_id' => orevUser()->id, 'name' => $name]);
}

// A share of a successful personal payment by a named client for a therapy (anonymous if asked), at $at.
function orevShare(Organization $organization, Counsellor $counsellor, string $at, array $attributes = [], bool $anonymous = false, string $earningStatus = 'PENDING'): OrganizationEarning
{
    $client = orevUser(['firstName' => 'Abena', 'lastName' => 'Orevclient', 'username' => 'orev_client_'.fake()->unique()->numerify('#####')]);
    $therapy = Therapy::factory()->create([
        'name' => 'Orev Secret Therapy Name', 'addedby_type' => User::class, 'addedby_id' => $client->id,
        'counsellor_id' => $counsellor->id, 'anonymous' => $anonymous,
    ]);
    $transaction = Transaction::factory()->create([
        'for_type' => Therapy::class, 'for_id' => $therapy->id, 'user_id' => $client->id,
        'reference' => 'orev_tx_'.fake()->unique()->numerify('######'), 'amount' => 10000, 'currency' => $attributes['currency'] ?? 'GHS',
        'status' => TransactionStatusEnum::success->value, 'created_at' => $at,
    ]);
    $earning = CounsellorEarning::factory()->create([
        'transaction_id' => $transaction->id, 'counsellor_id' => $counsellor->id,
        'gross_amount' => 10000, 'fee_amount' => 1000, 'organization_share_amount' => $attributes['amount'] ?? 1800, 'net_amount' => 9000 - ($attributes['amount'] ?? 1800),
        'currency' => $attributes['currency'] ?? 'GHS', 'revenue_share_organization_id' => $organization->id, 'status' => $earningStatus, 'created_at' => $at,
    ]);

    return OrganizationEarning::factory()->create([
        'organization_id' => $organization->id, 'counsellor_earning_id' => $earning->id, 'created_at' => $at, ...$attributes,
    ]);
}

// The page's own props as JSON (not the layout's shared ones).
function orevPageProps($response): string
{
    return json_encode(Arr::only($response->viewData('page')['props'], ['organization', 'kind', 'rows', 'filters', 'statuses', 'counsellors', 'summary']));
}

// A fresh session each time: switching between seeded users (each with their own password hash) in one session would
// be logged out by the session's password check.
function orevPage($test, User $user, Organization $organization, array $query = [])
{
    return $test->flushSession()->actingAs($user)->get(route('organizations.revenue', ['organizationId' => $organization->id, ...$query]));
}

// ---- Who ----

test('an owner and an admin both see the page; it is linked from the dashboard\'s Payouts section', function () {
    [$organization, $owner, $admin] = orevOrganization();
    orevShare($organization, orevCounsellor('Dr. Orev One'), '2026-12-02 10:00:00');

    foreach ([$owner, $admin] as $user) {
        orevPage($this, $user, $organization)
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertInertia(fn ($page) => $page
                ->component('Organization/Revenue')
                ->where('organization', ['id' => $organization->id, 'name' => 'Orev Organisation'])
                ->where('kind', 'earnings')
                ->has('rows.data', 1)
                ->where('counsellors.0.name', 'Dr. Orev One'));
    }

    expect(file_get_contents(resource_path('js/Pages/Organization/Partials/PayoutsSection.vue')))->toContain("route('organizations.revenue'");
});

test('a member, an affiliated counsellor, another organisation\'s owner, a stranger and a missing organisation are all refused', function () {
    [$organization] = orevOrganization();
    $counsellor = orevCounsellor('Dr. Orev Affiliated');
    orevShare($organization, $counsellor, '2026-12-02 10:00:00');

    $member = orevUser();
    OrganizationMember::query()->create(['organization_id' => $organization->id, 'user_id' => $member->id, 'status' => 'ACTIVE', 'source' => 'INVITED']);
    [, $otherOwner] = orevOrganization(['name' => 'Orev Other']);

    foreach ([$member, $counsellor->user, $otherOwner, orevUser()] as $user) {
        orevPage($this, $user, $organization)->assertRedirect(route('home'))->assertSessionHasErrors('alert');
        orevPage($this, $user, $organization, ['kind' => 'payouts'])->assertRedirect(route('home'));
    }

    $this->actingAs($otherOwner)->get(route('organizations.revenue', ['organizationId' => 999999]))->assertRedirect(route('home'));
});

// Security review (L3): access follows the roster now -- an admin removed from the organisation is refused at once.
test('an admin removed from the organisation is refused', function () {
    [$organization, , $admin] = orevOrganization();
    orevShare($organization, orevCounsellor('Dr. Orev Removed'), '2026-12-02 10:00:00');

    orevPage($this, $admin, $organization)->assertOk();

    $organization->admins()->detach($admin->id);

    orevPage($this, $admin, $organization)->assertRedirect(route('home'))->assertSessionHasErrors('alert');
    orevPage($this, $admin, $organization, ['kind' => 'payouts'])->assertRedirect(route('home'));
});

test('a guest is sent to log in, and the page is a 404 while the revenue share is switched off', function () {
    [$organization, $owner] = orevOrganization();

    $this->get(route('organizations.revenue', ['organizationId' => $organization->id]))->assertRedirect(route('login'));

    config(['payments.organization_revenue_share.enabled' => false]);
    orevPage($this, $owner, $organization)->assertNotFound();
});

test('the admin check is inside the actions: the history, its counsellors and the summary refuse a non-admin', function () {
    [$organization] = orevOrganization();
    $member = orevUser();
    $dto = OrganizationDTO::new()->fromArray(['user' => $member, 'organization' => $organization]);

    expect(fn () => GetOrganizationEarningHistoryAction::new()->execute($dto, PaymentHistoryDTO::new()))->toThrow(OrganizationException::class)
        ->and(fn () => GetOrganizationEarningHistoryAction::new()->execute($dto, PaymentHistoryDTO::new()->fromArray(['kind' => 'payouts'])))->toThrow(OrganizationException::class)
        ->and(fn () => GetOrganizationEarningHistoryAction::new()->counsellors($dto))->toThrow(OrganizationException::class)
        ->and(fn () => GetOrganizationRevenueSummaryAction::new()->execute($dto))->toThrow(OrganizationException::class);
});

// ---- Never identifying ----

test('an anonymous therapy\'s share exposes nothing that identifies the client, the payment, the therapy or the refund', function () {
    [$organization, $owner] = orevOrganization();
    $share = orevShare($organization, orevCounsellor('Dr. Orev Anon'), '2026-12-02 10:00:00', anonymous: true);
    $reversed = orevShare($organization, orevCounsellor('Dr. Orev Anon Two'), '2026-12-03 10:00:00', ['status' => 'REVERSED'], anonymous: true, earningStatus: 'REVERSED');
    Refund::factory()->create(['transaction_id' => $reversed->transaction_id, 'amount' => 10000, 'status' => RefundStatusEnum::success->value, 'reason' => 'Orev very private refund reason']);
    $payout = OrganizationPayout::factory()->create(['organization_id' => $organization->id, 'status' => CounsellorPayoutStatusEnum::succeeded->value, 'created_at' => '2026-12-05 10:00:00']);
    $share->update(['organization_payout_id' => $payout->id]);

    $forbidden = [
        $share->transaction->reference, $reversed->transaction->reference, 'Orevclient', 'Abena', 'orev_client_',
        'Orev Secret Therapy Name', 'Orev very private refund reason', 'transaction', 'therapy', 'session', 'subjectLabel',
        'reference":"orev_tx', 'recipient', 'initiated',
    ];

    $earnings = orevPage($this, $owner, $organization)->assertOk();
    $earnings->assertInertia(function ($page) {
        $page->has('rows.data', 2);
        foreach ($page->toArray()['props']['rows']['data'] as $row) {
            // SCRUM-567: isSimulated -- whether the shares were simulated (a testing server); it says nothing about anyone.
            expect(array_keys($row))->toBe(['month', 'counsellor', 'currency', 'status', 'shareBps', 'isSimulated', 'shares', 'baseTotal', 'amountTotal'])
                ->and(array_keys($row['counsellor']))->toBe(['id', 'name']);
        }
    });

    $payouts = orevPage($this, $owner, $organization, ['kind' => 'payouts'])->assertOk();
    $payouts->assertInertia(fn ($page) => $page
        ->has('rows.data', 1)
        // SCRUM-561: isSimulated -- whether the payout was simulated (a testing server); it says nothing about anyone.
        ->where('rows.data.0', fn ($row) => array_keys($row->all()) === ['id', 'reference', 'amount', 'currency', 'isSimulated', 'status', 'failure', 'createdAt', 'updatedAt']));

    foreach ([$earnings, $payouts] as $response) {
        $props = orevPageProps($response);
        foreach ($forbidden as $text) {
            expect(str_contains($props, $text))->toBeFalse("the page carries {$text}");
        }
    }
});

// ---- Earnings ----

test('earnings are monthly totals per counsellor, currency, status and share, newest month first', function () {
    [$organization, $owner] = orevOrganization();
    $ama = orevCounsellor('Dr. Orev Ama');
    $kofi = orevCounsellor('Dr. Orev Kofi');
    orevShare($organization, $ama, '2026-12-02 10:00:00', ['amount' => 1800, 'base_amount' => 9000]);
    orevShare($organization, $ama, '2026-12-09 10:00:00', ['amount' => 1000, 'base_amount' => 5000]);
    orevShare($organization, $ama, '2026-12-10 10:00:00', ['amount' => 500, 'base_amount' => 5000, 'share_bps' => 1000]);
    orevShare($organization, $ama, '2026-11-30 23:59:59', ['amount' => 700, 'base_amount' => 3500, 'status' => 'PAID_OUT']);
    orevShare($organization, $kofi, '2026-12-03 10:00:00', ['amount' => 300, 'currency' => 'USD']);
    // Another organisation's share of the same counsellor never shows.
    [$other] = orevOrganization(['name' => 'Orev Other']);
    orevShare($other, $ama, '2026-12-04 10:00:00', ['amount' => 8888]);

    orevPage($this, $owner, $organization)->assertInertia(fn ($page) => $page
        ->has('rows.data', 4)
        ->where('rows.data.0', ['month' => '2026-12', 'counsellor' => ['id' => $ama->id, 'name' => 'Dr. Orev Ama'], 'currency' => 'GHS', 'status' => 'PENDING', 'shareBps' => 1000, 'isSimulated' => false, 'shares' => 1, 'baseTotal' => 5000, 'amountTotal' => 500])
        ->where('rows.data.1', ['month' => '2026-12', 'counsellor' => ['id' => $ama->id, 'name' => 'Dr. Orev Ama'], 'currency' => 'GHS', 'status' => 'PENDING', 'shareBps' => 2000, 'isSimulated' => false, 'shares' => 2, 'baseTotal' => 14000, 'amountTotal' => 2800])
        ->where('rows.data.2.counsellor.id', $kofi->id)
        ->where('rows.data.2.currency', 'USD')
        ->where('rows.data.3.month', '2026-11')
        ->where('rows.data.3.status', 'PAID_OUT')
        ->where('statuses', ['PENDING', 'PROCESSING', 'PAID_OUT', 'REVERSED'])
        ->where('counsellors', [['id' => $ama->id, 'name' => 'Dr. Orev Ama'], ['id' => $kofi->id, 'name' => 'Dr. Orev Kofi']]));
})->group('mysql-revenue');

// Review fix (blocker): the earnings list is monthly totals, so it filters by whole months -- a one-day range would
// otherwise single out a payment.
test('earnings filter by whole months, status and counsellor, and page 20 rows at a time with the filters kept', function () {
    [$organization, $owner] = orevOrganization();
    $ama = orevCounsellor('Dr. Orev Ama');
    $kofi = orevCounsellor('Dr. Orev Kofi');
    orevShare($organization, $ama, '2026-11-30 23:59:59');
    orevShare($organization, $ama, '2026-12-01 00:00:00');
    orevShare($organization, $ama, '2026-12-10 23:59:59', ['status' => 'PAID_OUT']);
    orevShare($organization, $ama, '2026-12-11 00:00:00');
    orevShare($organization, $kofi, '2026-12-05 10:00:00');

    orevPage($this, $owner, $organization, ['from' => '2026-12', 'to' => '2026-12'])->assertInertia(fn ($page) => $page
        ->has('rows.data', 3)
        ->where('filters', ['from' => '2026-12', 'to' => '2026-12']));
    orevPage($this, $owner, $organization, ['from' => '2026-11', 'to' => '2026-11'])->assertInertia(fn ($page) => $page->has('rows.data', 1)->where('rows.data.0.month', '2026-11'));
    orevPage($this, $owner, $organization, ['status' => 'PAID_OUT'])->assertInertia(fn ($page) => $page->has('rows.data', 1)->where('rows.data.0.status', 'PAID_OUT'));
    orevPage($this, $owner, $organization, ['counsellor' => $kofi->id])->assertInertia(fn ($page) => $page
        ->has('rows.data', 1)->where('rows.data.0.counsellor.id', $kofi->id)->where('filters.counsellor', (string) $kofi->id));

    // 22 more months of one counsellor's shares (25 rows with November's and December's three): 20 on page one, 5 on
    // page two; the links keep the filter, and don't name the list (earnings is the default).
    foreach (range(2, 23) as $monthsAgo) {
        orevShare($organization, $ama, now()->subMonthsNoOverflow($monthsAgo)->startOfMonth()->addDays(3)->toDateTimeString());
    }

    orevPage($this, $owner, $organization, ['counsellor' => $ama->id])->assertInertia(fn ($page) => $page
        ->has('rows.data', 20)
        ->where('rows.meta.last_page', 2)
        ->where('rows.meta.per_page', 20)
        ->where('rows.links.next', fn ($url) => str_contains($url, 'counsellor='.$ama->id) && str_contains($url, 'page=2') && ! str_contains($url, 'kind=')));
    orevPage($this, $owner, $organization, ['counsellor' => $ama->id, 'page' => 2])->assertInertia(fn ($page) => $page
        ->has('rows.data', 5)->where('rows.data.4.month', '2025-01'));
    // Past the end: no rows, but the total says there are some (the page offers a way back to page 1).
    orevPage($this, $owner, $organization, ['counsellor' => $ama->id, 'page' => 9])->assertInertia(fn ($page) => $page
        ->has('rows.data', 0)->where('rows.meta.total', 25));
})->group('mysql-revenue');

test('a day sent for earnings is snapped to its month: from = to = one day returns the whole month', function () {
    [$organization, $owner] = orevOrganization();
    $ama = orevCounsellor('Dr. Orev Ama');
    orevShare($organization, $ama, '2026-12-01 09:00:00', ['amount' => 100]);
    orevShare($organization, $ama, '2026-12-09 09:00:00', ['amount' => 200]);
    orevShare($organization, $ama, '2026-12-17 09:00:00', ['amount' => 400]);
    orevShare($organization, $ama, '2026-11-09 09:00:00', ['amount' => 800]);

    orevPage($this, $owner, $organization, ['from' => '2026-12-09', 'to' => '2026-12-09', 'counsellor' => $ama->id])->assertOk()->assertInertia(fn ($page) => $page
        ->where('filters', ['from' => '2026-12', 'to' => '2026-12', 'counsellor' => (string) $ama->id])
        ->has('rows.data', 1)
        ->where('rows.data.0.shares', 3)
        ->where('rows.data.0.amountTotal', 700));

    // Payouts keep days.
    OrganizationPayout::factory()->create(['organization_id' => $organization->id, 'created_at' => '2026-12-09 10:00:00']);
    OrganizationPayout::factory()->create(['organization_id' => $organization->id, 'created_at' => '2026-12-10 10:00:00']);
    orevPage($this, $owner, $organization, ['kind' => 'payouts', 'from' => '2026-12-09', 'to' => '2026-12-09'])->assertInertia(fn ($page) => $page
        ->where('filters', ['from' => '2026-12-09', 'to' => '2026-12-09'])
        ->has('rows.data', 1)
        ->where('rows.links.first', fn ($url) => str_contains($url, 'kind=payouts')));
});

test('a JSON body saying earnings with day dates in the query is still read as earnings by whole months', function () {
    [$organization, $owner] = orevOrganization();
    $ama = orevCounsellor('Dr. Orev Ama');
    orevShare($organization, $ama, '2026-12-01 09:00:00', ['amount' => 100]);
    orevShare($organization, $ama, '2026-12-09 09:00:00', ['amount' => 200]);

    // Security re-check: the kind, the date snapping and the rules all read input(), so a body can't split them.
    $this->actingAs($owner)
        ->call('GET', route('organizations.revenue', ['organizationId' => $organization->id, 'kind' => 'payouts', 'from' => '2026-12-09', 'to' => '2026-12-09']), [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode(['kind' => 'earnings']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('kind', 'earnings')
            ->where('filters.from', '2026-12')
            ->where('rows.data.0.shares', 2));
});

test('a bad filter goes back to the page with the error, never to the rows', function () {
    [$organization, $owner] = orevOrganization();

    foreach ([['from' => '2026-13-01'], ['from' => '2026-13'], ['from' => '1999-12'], ['to' => 'tomorrow'], ['status' => 'SUCCEEDED'], ['counsellor' => 'abc'], ['kind' => 'refunds'], ['from' => '2026-12', 'to' => '2026-11'], ['from' => '2026-12-10', 'to' => '2026-11-30']] as $query) {
        orevPage($this, $owner, $organization, $query)->assertRedirect(route('organizations.revenue', ['organizationId' => $organization->id]));
    }

    // A payouts status on the payouts list is fine; an earnings-only one isn't.
    orevPage($this, $owner, $organization, ['kind' => 'payouts', 'status' => 'SUCCEEDED'])->assertOk();
    orevPage($this, $owner, $organization, ['kind' => 'payouts', 'status' => 'PAID_OUT'])
        ->assertRedirect(route('organizations.revenue', ['organizationId' => $organization->id, 'kind' => 'payouts']));
    // Payouts take days, not months, and `to` not before `from`.
    foreach ([['from' => '2026-12'], ['from' => '2026-12-10', 'to' => '2026-12-09']] as $query) {
        orevPage($this, $owner, $organization, ['kind' => 'payouts', ...$query])
            ->assertRedirect(route('organizations.revenue', ['organizationId' => $organization->id, 'kind' => 'payouts']));
    }
});

// ---- Payouts and the summary ----

test('payouts list newest first with each failure as a plain code, never Paystack\'s text, filtered by status and dates', function () {
    [$organization, $owner] = orevOrganization();
    $payout = fn (string $status, string $at, ?string $reason = null) => OrganizationPayout::factory()->create([
        'organization_id' => $organization->id, 'status' => $status, 'failure_reason' => $reason, 'amount' => 5000, 'created_at' => $at,
    ]);
    $payout('SUCCEEDED', '2026-12-01 09:00:00');
    $payout('FAILED', '2026-12-02 09:00:00', 'Orev Paystack: account 0241234567 is invalid');
    $payout('FAILED', '2026-12-03 09:00:00', GetOrganizationPayoutHoldAction::failureReason(GetOrganizationPayoutHoldAction::BILLING_SUSPENDED));
    $payout('FAILED', '2026-12-04 09:00:00', ProcessOrganizationPayoutJob::NOT_SENT_REFUNDED);
    OrganizationPayout::factory()->create(['status' => 'FAILED', 'failure_reason' => 'Other organisation']);

    $response = orevPage($this, $owner, $organization, ['kind' => 'payouts'])->assertInertia(fn ($page) => $page
        ->where('kind', 'payouts')
        ->has('rows.data', 4)
        ->where('rows.data.0.failure', 'refunded')
        ->where('rows.data.1.failure', 'billing_suspended')
        ->where('rows.data.2.failure', 'transfer_failed')
        ->where('rows.data.3.failure', null)
        ->where('rows.data.3.status', 'SUCCEEDED')
        ->where('statuses', CounsellorPayoutStatusEnum::values()));
    expect(orevPageProps($response))->not->toContain('0241234567');

    orevPage($this, $owner, $organization, ['kind' => 'payouts', 'status' => 'SUCCEEDED'])->assertInertia(fn ($page) => $page->has('rows.data', 1));
    orevPage($this, $owner, $organization, ['kind' => 'payouts', 'from' => '2026-12-02', 'to' => '2026-12-03'])->assertInertia(fn ($page) => $page->has('rows.data', 2));
});

test('the summary says where the money is, per currency, and why payouts are held', function () {
    [$organization, $owner] = orevOrganization(['billing_suspended_at' => now()->subDay()]);
    $counsellor = orevCounsellor('Dr. Orev Sum');
    orevShare($organization, $counsellor, '2026-12-01 10:00:00', ['amount' => 1000]);
    $refunding = orevShare($organization, $counsellor, '2026-12-01 10:00:00', ['amount' => 200]);
    Refund::factory()->create(['transaction_id' => $refunding->transaction_id, 'amount' => 10000, 'status' => RefundStatusEnum::pending->value]);
    orevShare($organization, $counsellor, '2026-12-01 10:00:00', ['amount' => 300, 'status' => 'PROCESSING'], earningStatus: CounsellorEarningStatusEnum::processing->value);
    orevShare($organization, $counsellor, '2026-12-01 10:00:00', ['amount' => 400, 'status' => 'PAID_OUT']);
    orevShare($organization, $counsellor, '2026-12-01 10:00:00', ['amount' => 500, 'status' => 'REVERSED'], earningStatus: 'REVERSED');
    orevShare($organization, $counsellor, '2026-12-01 10:00:00', ['amount' => 60, 'currency' => 'USD']);

    orevPage($this, $owner, $organization)->assertInertia(fn ($page) => $page
        ->where('summary.payoutCurrency', 'GHS')
        ->where('summary.hold', GetOrganizationPayoutHoldAction::BILLING_SUSPENDED)
        ->where('summary.holdMessage', __('organizations.payouts.holds.billing_suspended'))
        ->where('summary.balances', [
            ['currency' => 'GHS', 'available' => 1000, 'waiting' => 200, 'inPayout' => 300, 'paidOut' => 400, 'reversed' => 500],
            ['currency' => 'USD', 'available' => 60, 'waiting' => 0, 'inPayout' => 0, 'paidOut' => 0, 'reversed' => 0],
        ]));
});

// ---- Platform stats (AC5) ----

test('the platform stats count organisation shares and organisation payouts apart from the platform\'s fees and counsellor payouts', function () {
    [$organization] = orevOrganization();
    $counsellor = orevCounsellor('Dr. Orev Stats');
    orevShare($organization, $counsellor, '2026-12-16 10:00:00', ['amount' => 1800]);
    orevShare($organization, $counsellor, '2026-12-16 10:00:00', ['amount' => 700, 'status' => 'PAID_OUT']);
    orevShare($organization, $counsellor, '2026-12-16 10:00:00', ['amount' => 5000, 'status' => 'REVERSED'], earningStatus: 'REVERSED');
    orevShare($organization, $counsellor, '2026-12-16 10:00:00', ['amount' => 90, 'currency' => 'USD']);
    OrganizationPayout::factory()->create(['organization_id' => $organization->id, 'status' => 'SUCCEEDED', 'amount' => 700, 'created_at' => '2026-12-16 11:00:00']);
    OrganizationPayout::factory()->create(['organization_id' => $organization->id, 'status' => 'FAILED', 'amount' => 9999, 'created_at' => '2026-12-16 11:00:00']);

    $admin = User::factory()->adult()->has(Administrator::factory()->state(['type' => AdministratorTypeEnum::normal->value]))->create();
    $money = GetPlatformStatsAction::new()->execute($admin)['periods']['week']['current']['money'];

    // Each counsellor earning here took a GHS 10.00 (USD 10.00) fee: the shares are not in platformFees, and the
    // organisation payout is not in payoutsPaid.
    expect($money['organizationShares'])->toBe(['GHS' => 2500, 'USD' => 90])
        ->and($money['organizationPayoutsPaid'])->toBe(['GHS' => 700])
        ->and($money['platformFees'])->toBe(['GHS' => 2000, 'USD' => 1000])
        ->and($money['payoutsPaid'])->toBe([]);
});

// ---- Demo seed ----

test('the demo seed: two pages of monthly earnings with an anonymous therapy\'s shares, paid and failed payouts, nothing identifying', function () {
    $this->seed(OrganizationRevenuePageDemoSeeder::class);
    $this->seed(OrganizationRevenuePageDemoSeeder::class);

    $owner = User::query()->where('username', OrganizationRevenuePageDemoSeeder::OWNER)->sole();
    $admin = User::query()->where('username', OrganizationRevenuePageDemoSeeder::ADMIN)->sole();
    $organization = Organization::query()->where('name', OrganizationRevenuePageDemoSeeder::ORGANIZATION)->sole();

    expect(Therapy::query()->where('name', OrganizationRevenuePageDemoSeeder::ANONYMOUS_THERAPY)->sole()->anonymous)->toBeTruthy()
        ->and($organization->organizationEarnings()->count())->toBe(14 * 2 + 8 + 1)
        ->and($organization->organizationPayouts()->where('status', 'SUCCEEDED')->count())->toBe(12)
        ->and($organization->organizationPayouts()->where('status', 'FAILED')->count())->toBe(2);

    $first = orevPage($this, $owner, $organization)->assertInertia(fn ($page) => $page->has('rows.data', 20)->where('rows.meta.total', 23)->where('summary.hold', null));
    orevPage($this, $admin, $organization, ['page' => 2])->assertInertia(fn ($page) => $page->has('rows.data', 3));
    $payouts = orevPage($this, $admin, $organization, ['kind' => 'payouts'])->assertInertia(fn ($page) => $page
        ->has('rows.data', 14)
        ->where('rows.data.0.failure', 'transfer_failed'));

    foreach ([$first, $payouts] as $response) {
        $props = orevPageProps($response);
        foreach ([OrganizationRevenuePageDemoSeeder::ANONYMOUS_THERAPY, OrganizationRevenuePageDemoSeeder::REFUND_REASON, 'orgrevenue_demo_', 'Private Client', 'Seeded Paystack reason'] as $text) {
            expect(str_contains($props, $text))->toBeFalse("the page carries {$text}");
        }
    }
});
