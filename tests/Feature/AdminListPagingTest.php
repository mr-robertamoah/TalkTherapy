<?php

use App\Enums\AdministratorTypeEnum;
use App\Enums\CounsellorPayoutStatusEnum;
use App\Enums\RefundStatusEnum;
use App\Enums\RefundStatusSourceEnum;
use App\Enums\RequestTypeEnum;
use App\Models\Administrator;
use App\Models\Counsellor;
use App\Models\CounsellorEarning;
use App\Models\CounsellorPayout;
use App\Models\Organization;
use App\Models\OrganizationEarning;
use App\Models\OrganizationPayout;
use App\Models\OrganizationPayoutAccount;
use App\Models\PlatformFeeWaiver;
use App\Models\Refund;
use App\Models\Request as RequestModel;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use App\Support\AdminListFilters;
use Database\Seeders\AdminListPagingDemoSeeder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Notification;

// SCRUM-554: the shared paging and filters of admin lists (App\Support\AdminListFilters), on Payouts and Refund
// requests -- 20 a page, each list on its own page parameter, filters read from the URL (bad ones ignored) and echoed back.

beforeEach(function () {
    config(['payments.organization_revenue_share.enabled' => true]);
    Notification::fake();
});

function alpAdmin(): User
{
    return User::factory()->adult()->has(Administrator::factory()->state(['type' => AdministratorTypeEnum::super->value]))->create(['email_verified_at' => now()]);
}

function alpProps($response): array
{
    return $response->assertOk()->viewData('page')['props'];
}

function alpIds(array $list): array
{
    return collect($list['data'])->pluck('id')->all();
}

function alpCounsellor(string $firstName): Counsellor
{
    return Counsellor::factory()->create(['user_id' => User::factory()->adult()->create(['firstName' => $firstName, 'lastName' => 'Alp'])->id]);
}

function alpPayout(Counsellor $counsellor, array $state = [], $at = null): CounsellorPayout
{
    $payout = CounsellorPayout::factory()->create(['counsellor_id' => $counsellor->id, ...$state]);
    if ($at) {
        $payout->forceFill(['created_at' => $at, 'updated_at' => $at])->saveQuietly();
    }

    return $payout;
}

function alpPayment(User $payer): Transaction
{
    $therapy = Therapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $payer->id]);

    return Transaction::factory()->create(['user_id' => $payer->id, 'for_type' => Therapy::class, 'for_id' => $therapy->id, 'status' => 'SUCCESS']);
}

function alpRefundRequest(User $payer, $at = null): RequestModel
{
    $request = new RequestModel(['type' => RequestTypeEnum::refund->value, 'status' => 'PENDING', 'data' => ['reason' => 'Seeded.']]);
    $request->from()->associate($payer);
    $request->for()->associate(alpPayment($payer));
    $request->save();
    if ($at) {
        $request->forceFill(['created_at' => $at, 'updated_at' => $at])->saveQuietly();
    }

    return $request;
}

function alpFailedRefund(User $payer, $failedAt = null): Refund
{
    $refund = Refund::factory()->create(['transaction_id' => alpPayment($payer)->id, 'requested_by_id' => $payer->id, 'status' => RefundStatusEnum::failed->value]);
    $history = $refund->statusHistories()->create(['status' => RefundStatusEnum::failed->value, 'source' => RefundStatusSourceEnum::webhook->value, 'message' => 'Declined.']);
    if ($failedAt) {
        $history->forceFill(['created_at' => $failedAt])->saveQuietly();
    }

    return $refund;
}

// ---- The helper ----

test('the helper reads its own prefixed filters, ignores bad ones and echoes the rest', function () {
    $read = fn (array $query, string $prefix = 'history') => AdminListFilters::fromRequest(Request::create('/x', 'GET', $query), $prefix, statuses: ['PENDING', 'FAILED'], search: true);

    $list = $read(['history_from' => '2026-12-01', 'history_to' => '2026-12-05', 'history_name' => ' Ama ', 'history_status' => 'FAILED', 'history_search' => 'ref', 'status' => 'PENDING']);
    expect($list->filters())->toBe(['from' => '2026-12-01', 'to' => '2026-12-05', 'name' => 'Ama', 'search' => 'ref', 'status' => 'FAILED'])
        ->and($list->pageName())->toBe('history_page')
        ->and($list->status)->toBe('FAILED')
        ->and($list->option('status'))->toBe('FAILED')
        ->and($list->from->format('Y-m-d H:i:s'))->toBe('2026-12-01 00:00:00')
        ->and($list->to->format('Y-m-d H:i:s'))->toBe('2026-12-05 00:00:00')
        ->and(AdminListFilters::PER_PAGE)->toBe(20);

    // Unreadable values are ignored: an impossible day, another format, out-of-range years, a `to` before `from`, an
    // unknown status, a name too short or too long, arrays.
    expect($read(['history_from' => '2026-02-31', 'history_to' => '12/05/2026'])->filters())->toBe([])
        ->and($read(['history_from' => '1999-12-31', 'history_to' => '2101-01-01'])->filters())->toBe([])
        ->and($read(['history_from' => '2026-12-05', 'history_to' => '2026-12-01'])->filters())->toBe(['from' => '2026-12-05'])
        ->and($read(['history_status' => 'failed', 'history_name' => 'A'])->filters())->toBe([])
        ->and($read(['history_name' => str_repeat('a', 101)])->filters())->toBe([])
        ->and($read(['history_from' => ['2026-12-01'], 'history_status' => ['FAILED'], 'history_name' => ['Ama']])->filters())->toBe([]);

    // No prefix: plain names, and `page`.
    $plain = $read(['from' => '2026-12-01', 'history_from' => '2026-11-01'], '');
    expect($plain->filters())->toBe(['from' => '2026-12-01'])->and($plain->pageName())->toBe('page');
});

test('any allowlisted option is read under the prefix, echoed, and sent with its labels', function () {
    $request = Request::create('/x', 'GET', ['people_role' => 'admin', 'people_type' => 'robot', 'people_status' => 'ACTIVE']);
    $list = AdminListFilters::fromRequest($request, 'people', options: ['role' => ['admin' => 'Administrator', 'client' => 'Client'], 'type' => ['human']], statuses: ['ACTIVE']);

    expect($list->filters())->toBe(['status' => 'ACTIVE', 'role' => 'admin'])
        ->and($list->option('type'))->toBeNull();

    $prop = $list->toProp(new LengthAwarePaginator([['id' => 1]], 1, 20));
    expect((array) $prop['filters'])->toBe(['status' => 'ACTIVE', 'role' => 'admin'])
        ->and((array) $prop['options'])->toBe([
            'status' => [['value' => 'ACTIVE', 'label' => 'active']],
            'role' => [['value' => 'admin', 'label' => 'Administrator'], ['value' => 'client', 'label' => 'Client']],
            'type' => [['value' => 'human', 'label' => 'human']],
        ])
        ->and($prop['pageName'])->toBe('people_page')
        ->and($prop['data'])->toBe([['id' => 1]])
        ->and($prop['meta']['per_page'])->toBe(20);

    expect(fn () => AdminListFilters::fromRequest($request, 'people', options: ['search' => ['x']]))->toThrow(InvalidArgumentException::class);
});

// ---- Payouts ----

test('payout history is 20 a page on its own page parameter, and the old cap and props are gone', function () {
    $counsellor = alpCounsellor('Pagey');
    foreach (range(1, 21) as $day) {
        alpPayout($counsellor, [], now()->subDays($day));
    }
    $admin = alpAdmin();

    $first = alpProps($this->actingAs($admin)->get(route('administrator.payouts')));
    expect($first['payoutHistory']['data'])->toHaveCount(20)
        ->and($first['payoutHistory']['meta']['total'])->toBe(21)
        ->and($first['payoutHistory']['meta']['last_page'])->toBe(2)
        ->and(collect(((array) $first['payoutHistory']['options'])['status'])->pluck('value')->all())->toBe(CounsellorPayoutStatusEnum::values())
        ->and($first)->not->toHaveKeys(['search', 'payoutStatuses', 'feeWaiverStatuses']);

    $second = alpProps($this->actingAs($admin)->get(route('administrator.payouts', ['history_page' => 2])));
    expect($second['payoutHistory']['data'])->toHaveCount(1)
        ->and($second['payoutHistory']['meta']['current_page'])->toBe(2)
        ->and($second['payoutHistory']['pageName'])->toBe('history_page')
        ->and(alpProps($this->actingAs($admin)->get(route('administrator.payouts', ['tab' => 'waivers'])))['feeWaivers']['pageName'])->toBe('waivers_page')
        // Another list's page parameter doesn't move this one.
        ->and(alpProps($this->actingAs($admin)->get(route('administrator.payouts', ['org_payouts_page' => 2])))['payoutHistory']['meta']['current_page'])->toBe(1);

    // The links keep the rest of the URL (other lists' pages and filters).
    $withOthers = alpProps($this->actingAs($admin)->get(route('administrator.payouts', ['org_payouts_status' => 'FAILED'])));
    expect($withOthers['payoutHistory']['meta']['links'][2]['url'])->toContain('org_payouts_status=FAILED')->toContain('history_page=2');
});

test('payout history filters by status, dates and search (the counsellor name filter), and echoes them back', function () {
    $ama = alpCounsellor('Amalpine');
    $kofi = alpCounsellor('Kofalpine');
    $amaFailed = alpPayout($ama, ['status' => CounsellorPayoutStatusEnum::failed->value, 'reference' => 'payout_alp_findme'], now()->setDate(2026, 12, 3));
    $amaOld = alpPayout($ama, ['status' => CounsellorPayoutStatusEnum::succeeded->value], now()->setDate(2026, 11, 3));
    $kofiFailed = alpPayout($kofi, ['status' => CounsellorPayoutStatusEnum::failed->value], now()->setDate(2026, 12, 4));
    $admin = alpAdmin();
    $history = fn (array $query) => alpProps($this->actingAs($admin)->get(route('administrator.payouts', $query)))['payoutHistory'];

    expect(alpIds($history(['history_status' => 'FAILED'])))->toEqualCanonicalizing([$amaFailed->id, $kofiFailed->id])
        ->and(alpIds($history(['history_search' => 'Amalpine'])))->toEqualCanonicalizing([$amaFailed->id, $amaOld->id])
        // The search is the name filter: no separate one.
        ->and($history(['history_name' => 'Amalpine'])['data'])->toHaveCount(3)
        ->and(alpIds($history(['history_from' => '2026-12-01', 'history_to' => '2026-12-03'])))->toBe([$amaFailed->id])
        // The `to` day is inclusive to its end.
        ->and(alpIds($history(['history_from' => '2026-12-04', 'history_to' => '2026-12-04'])))->toBe([$kofiFailed->id])
        ->and(alpIds($history(['history_search' => 'alp_findme'])))->toBe([$amaFailed->id]);

    $both = $history(['history_status' => 'FAILED', 'history_search' => 'Amalpine', 'history_from' => '2026-12-01']);
    expect(alpIds($both))->toBe([$amaFailed->id])
        ->and((array) $both['filters'])->toBe(['from' => '2026-12-01', 'search' => 'Amalpine', 'status' => 'FAILED']);

    // Bad values are ignored -- the whole list, never an error.
    $bad = $history(['history_status' => 'NOPE', 'history_from' => 'yesterday', 'history_to' => '2026-13-01', 'history_page' => 'x']);
    expect($bad['data'])->toHaveCount(3)->and((array) $bad['filters'])->toBe([]);

    // A search too long is refused, as on every admin page.
    $this->actingAs($admin)->from(route('administrator.payouts'))->get(route('administrator.payouts', ['history_search' => str_repeat('a', 101)]))
        ->assertRedirect(route('administrator.payouts'))->assertSessionHasErrors('history_search');
});

test('organisation payouts are paged and filtered by status, organisation name and dates', function () {
    $named = Organization::factory()->create(['name' => 'Alpine Paging Clinic']);
    $other = Organization::factory()->create(['name' => 'Other Clinic']);
    $failed = OrganizationPayout::factory()->create(['organization_id' => $named->id, 'status' => CounsellorPayoutStatusEnum::failed->value]);
    $failed->forceFill(['created_at' => now()->setDate(2026, 12, 2)])->saveQuietly();
    OrganizationPayout::factory()->count(20)->create(['organization_id' => $other->id, 'status' => CounsellorPayoutStatusEnum::succeeded->value]);
    $admin = alpAdmin();
    $payouts = fn (array $query = []) => alpProps($this->actingAs($admin)->get(route('administrator.payouts', ['tab' => 'organisations', ...$query])))['organizationPayouts'];

    expect($payouts()['data'])->toHaveCount(20)
        ->and($payouts()['meta']['total'])->toBe(21)
        ->and($payouts(['org_payouts_page' => 2])['data'])->toHaveCount(1)
        ->and(alpIds($payouts(['org_payouts_status' => 'FAILED'])))->toBe([$failed->id])
        ->and(alpIds($payouts(['org_payouts_name' => 'Alpine Paging'])))->toBe([$failed->id])
        ->and(alpIds($payouts(['org_payouts_from' => '2026-12-02', 'org_payouts_to' => '2026-12-02'])))->toBe([$failed->id])
        ->and((array) $payouts(['org_payouts_status' => 'FAILED'])['filters'])->toBe(['status' => 'FAILED']);
});

test('organisations to pay out are paged by id, filtered by name, and each page reads its own balances', function () {
    $payer = User::factory()->adult()->create();
    $counsellor = alpCounsellor('Sharer');
    $organizations = Organization::factory()->count(21)->create(['verified_at' => now(), 'is_provider' => true])
        ->each(fn (Organization $organization) => OrganizationEarning::factory()->create([
            'organization_id' => $organization->id,
            'counsellor_earning_id' => CounsellorEarning::factory()->create(['transaction_id' => alpPayment($payer)->id, 'counsellor_id' => $counsellor->id])->id,
            'amount' => 1800,
        ]));
    $organizations->last()->forceFill(['name' => 'Alpine Last Clinic'])->save();
    // Nothing payable: never listed.
    Organization::factory()->create(['name' => 'Alpine Empty Clinic']);
    $admin = alpAdmin();
    $list = fn (array $query = []) => alpProps($this->actingAs($admin)->get(route('administrator.payouts', ['tab' => 'organisations', ...$query])))['payableOrganizations'];

    $first = $list();
    expect($first['data'])->toHaveCount(20)
        ->and($first['meta']['total'])->toBe(21)
        ->and($first['data'][0]['id'])->toBe($organizations->first()->id)
        ->and($first['data'][0])->toHaveKeys(['name', 'isDeleted', 'currency', 'available', 'otherBalances', 'minimum', 'hold', 'holdMessage', 'canStart'])
        ->and($first['data'][0]['otherBalances'])->toBe([['currency' => 'GHS', 'amount' => 1800]]);

    $second = $list(['payable_page' => 2]);
    expect(alpIds($second))->toBe([$organizations->last()->id])
        ->and(alpIds($list(['payable_name' => 'Alpine'])))->toBe([$organizations->last()->id])
        ->and((array) $list(['payable_name' => 'Alpine'])['filters'])->toBe(['name' => 'Alpine']);
});

test('commission-free periods are paged and filtered by their status', function () {
    $upcoming = PlatformFeeWaiver::factory()->upcoming()->create();
    $active = PlatformFeeWaiver::factory()->create(['starts_at' => now()->subDay(), 'ends_at' => null]);
    $ended = PlatformFeeWaiver::factory()->create(['starts_at' => now()->subYears(3), 'ends_at' => now()->subYears(3)->addDay()]);
    $cancelled = PlatformFeeWaiver::factory()->create(['starts_at' => now()->subYears(2), 'ends_at' => now()->subYears(2)->addDay()]);
    $cancelled->forceFill(['ended_by_id' => alpAdmin()->id])->save();
    foreach (range(1, 17) as $year) {
        PlatformFeeWaiver::factory()->create(['starts_at' => now()->subYears(3 + $year), 'ends_at' => now()->subYears(3 + $year)->addDay()]);
    }
    $admin = alpAdmin();
    $waivers = fn (array $query = []) => alpProps($this->actingAs($admin)->get(route('administrator.payouts', ['tab' => 'waivers', ...$query])))['feeWaivers'];

    expect($waivers()['data'])->toHaveCount(20)
        ->and($waivers()['meta']['total'])->toBe(21)
        ->and($waivers(['waivers_page' => 2])['data'])->toHaveCount(1)
        ->and(alpIds($waivers(['waivers_status' => 'upcoming'])))->toBe([$upcoming->id])
        ->and(alpIds($waivers(['waivers_status' => 'active'])))->toBe([$active->id])
        ->and(alpIds($waivers(['waivers_status' => 'cancelled'])))->toBe([$cancelled->id])
        ->and($waivers(['waivers_status' => 'ended'])['meta']['total'])->toBe(18)
        ->and(alpIds($waivers(['waivers_status' => 'ended']))[0])->toBe($ended->id);

    // The SQL filter agrees with each period's own status().
    foreach (PlatformFeeWaiver::query()->get() as $waiver) {
        expect(PlatformFeeWaiver::query()->inStatus($waiver->status())->whereKey($waiver->id)->exists())->toBeTrue();
    }
});

// ---- Refund requests ----

test('waiting refund requests are 20 a page and page 2 renders (it was fetched as JSON from the page route)', function () {
    $payer = User::factory()->adult()->create();
    foreach (range(1, 21) as $day) {
        alpRefundRequest($payer, now()->subDays($day));
    }
    $admin = alpAdmin();

    $second = $this->actingAs($admin)->get(route('administrator.refund_requests', ['page' => 2]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('Admin/RefundRequests')
            ->has('refundRequests.data', 1)
            ->where('refundRequests.meta.current_page', 2)
            ->where('refundRequests.meta.total', 21));

    expect(alpProps($this->actingAs($admin)->get(route('administrator.refund_requests')))['refundRequests']['data'])->toHaveCount(20);
});

test('waiting refund requests filter by the day asked, and the page-wide search narrows them with it', function () {
    $named = User::factory()->adult()->create(['firstName' => 'Refundalp', 'lastName' => 'Client']);
    $other = User::factory()->adult()->create(['firstName' => 'Somebody']);
    $match = alpRefundRequest($named, now()->setDate(2026, 12, 10));
    $namedOlder = alpRefundRequest($named, now()->setDate(2026, 11, 20));
    $older = alpRefundRequest($other, now()->setDate(2026, 11, 10));
    $admin = alpAdmin();
    $list = fn (array $query) => alpProps($this->actingAs($admin)->get(route('administrator.refund_requests', $query)))['refundRequests'];

    expect(alpIds($list(['from' => '2026-12-01'])))->toBe([$match->id])
        ->and(alpIds($list(['to' => '2026-11-15'])))->toBe([$older->id])
        // The search is the name filter; with a date range, both apply.
        ->and(alpIds($list(['search' => 'Refundalp', 'to' => '2026-11-30'])))->toBe([$namedOlder->id])
        ->and(alpIds($list(['search' => 'Refundalp', 'from' => '2026-12-01', 'to' => '2026-12-10'])))->toBe([$match->id])
        // No separate name filter; a bad date is ignored.
        ->and($list(['name' => 'Refundalp'])['data'])->toHaveCount(3)
        ->and((array) $list(['to' => 'bad', 'from' => '2026-12-01'])['filters'])->toBe(['from' => '2026-12-01']);
});

test('failed refunds are paged on failed_page and filtered by the day they failed, apart from the waiting list', function () {
    $named = User::factory()->adult()->create(['firstName' => 'Failalp', 'lastName' => 'Client']);
    $payer = User::factory()->adult()->create(['firstName' => 'Somebody']);
    $match = alpFailedRefund($named, now()->setDate(2026, 12, 8));
    foreach (range(1, 20) as $i) {
        alpFailedRefund($payer, now()->setDate(2026, 10, 1));
    }
    // A failed refund with no failure recorded: its last update is the day it failed (as its row shows).
    $unrecorded = Refund::factory()->create(['transaction_id' => alpPayment($payer)->id, 'requested_by_id' => $payer->id, 'status' => RefundStatusEnum::failed->value]);
    $unrecorded->forceFill(['updated_at' => now()->setDate(2026, 9, 1)])->saveQuietly();
    $pending = alpRefundRequest($payer);
    $admin = alpAdmin();
    $props = fn (array $query = []) => alpProps($this->actingAs($admin)->get(route('administrator.refund_requests', $query)));

    expect($props()['failedRefunds']['data'])->toHaveCount(20)
        ->and($props()['failedRefunds']['meta']['total'])->toBe(22)
        ->and($props())->not->toHaveKey('failedRefundsTotal')
        ->and($props(['failed_page' => 2])['failedRefunds']['data'])->toHaveCount(2)
        // Its page doesn't move the waiting list, nor theirs it.
        ->and(alpIds($props(['failed_page' => 2])['refundRequests']))->toBe([$pending->id])
        ->and($props(['page' => 2])['failedRefunds']['meta']['current_page'])->toBe(1)
        ->and(alpIds($props(['failed_from' => '2026-12-01', 'failed_to' => '2026-12-31'])['failedRefunds']))->toBe([$match->id])
        ->and(alpIds($props(['failed_to' => '2026-09-30'])['failedRefunds']))->toBe([$unrecorded->id])
        // The page-wide search with this list's dates.
        ->and(alpIds($props(['search' => 'Failalp', 'failed_from' => '2026-12-01'])['failedRefunds']))->toBe([$match->id])
        ->and($props(['search' => 'Failalp', 'failed_to' => '2026-11-30'])['failedRefunds']['data'])->toBe([])
        // The waiting list's own filters don't reach the failed list.
        ->and($props(['from' => '2030-01-01'])['failedRefunds']['meta']['total'])->toBe(22)
        ->and((array) $props(['failed_from' => '2026-12-01'])['failedRefunds']['filters'])->toBe(['from' => '2026-12-01']);
});

test('the organisation payout accounts list is 20 a page on accounts_page, apart from the other lists', function () {
    OrganizationPayoutAccount::factory()->count(21)->create();
    $admin = alpAdmin();
    $accounts = fn (array $query = []) => alpProps($this->actingAs($admin)->get(route('administrator.payouts', ['tab' => 'accounts', ...$query])))['organizationPayoutAccounts'];

    expect($accounts()['data'])->toHaveCount(20)
        ->and($accounts()['meta']['per_page'])->toBe(20)
        ->and($accounts(['accounts_page' => 2])['data'])->toHaveCount(1)
        ->and($accounts(['history_page' => 2])['meta']['current_page'])->toBe(1);
});

test('a partial reload computes and sends only the list asked for', function () {
    $admin = alpAdmin();
    $version = $this->actingAs($admin)->get(route('administrator.payouts'))->viewData('page')['version'];

    $response = $this->actingAs($admin)->get(route('administrator.payouts', ['history_page' => 2, 'waivers_status' => 'active']), [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => $version,
        'X-Inertia-Partial-Component' => 'Admin/Payouts',
        'X-Inertia-Partial-Data' => 'payoutHistory',
    ])->assertOk();

    expect($response->json('props'))->toHaveKey('payoutHistory')
        ->not->toHaveKeys(['feeWaivers', 'organizationPayoutAccounts', 'payableOrganizations', 'organizationPayouts'])
        ->and($response->json('props.payoutHistory.meta.current_page'))->toBe(2)
        // The URL keeps every list's parameters.
        ->and($response->json('url'))->toContain('history_page=2')->toContain('waivers_status=active');
});

// ---- Tabs ----

test('the payouts page is in tabs, and only the active tab\'s lists are computed', function () {
    OrganizationPayoutAccount::factory()->count(3)->create();
    $admin = alpAdmin();
    $props = fn (array $query = []) => alpProps($this->actingAs($admin)->get(route('administrator.payouts', $query)));
    $lists = ['payoutHistory', 'organizationPayoutAccounts', 'payableOrganizations', 'organizationPayouts', 'feeWaivers'];
    $computed = fn (array $page) => collect($lists)->reject(fn ($name) => is_null($page[$name]))->values()->all();

    $default = $props();
    expect($default['tab'])->toBe('counsellors')
        ->and($computed($default))->toBe(['payoutHistory'])
        ->and(collect($default['tabs'])->pluck('key')->all())->toBe(['counsellors', 'organisations', 'accounts', 'waivers'])
        ->and(collect($default['tabs'])->pluck('label')->all())->toBe(['Counsellor payouts', 'Organisation payouts', 'Payout accounts', 'Commission-free periods'])
        // The badge: how many accounts wait for review, on every tab.
        ->and(collect($default['tabs'])->firstWhere('key', 'accounts')['count'])->toBe(3)
        ->and(collect($default['tabs'])->firstWhere('key', 'waivers'))->not->toHaveKey('count')
        // Page-level props stay.
        ->and($default['canManageFeeWaivers'])->toBeTrue();

    expect($computed($props(['tab' => 'organisations'])))->toBe(['payableOrganizations', 'organizationPayouts'])
        ->and($computed($props(['tab' => 'accounts'])))->toBe(['organizationPayoutAccounts'])
        ->and($computed($props(['tab' => 'waivers'])))->toBe(['feeWaivers'])
        // Unknown (or not a string): the default.
        ->and($props(['tab' => 'nope'])['tab'])->toBe('counsellors')
        ->and($props(['tab' => ['waivers']])['tab'])->toBe('counsellors')
        // Each list keeps its own parameters across tabs.
        ->and($props(['tab' => 'waivers', 'waivers_status' => 'active', 'history_page' => 2])['feeWaivers']['filters'])->toEqual((object) ['status' => 'active']);
});

test('with the revenue share off, the organisation tabs aren\'t offered and asking for one shows the default', function () {
    config(['payments.organization_revenue_share.enabled' => false]);
    $admin = alpAdmin();
    $props = fn (array $query = []) => alpProps($this->actingAs($admin)->get(route('administrator.payouts', $query)));

    expect(collect($props()['tabs'])->pluck('key')->all())->toBe(['counsellors', 'waivers'])
        ->and($props(['tab' => 'accounts'])['tab'])->toBe('counsellors')
        ->and($props(['tab' => 'organisations'])['payoutHistory'])->not->toBeNull()
        ->and($props(['tab' => 'waivers'])['tab'])->toBe('waivers');
});

test('switching tabs is a partial reload of the tab\'s lists and the tabs', function () {
    $admin = alpAdmin();
    $version = $this->actingAs($admin)->get(route('administrator.payouts'))->viewData('page')['version'];

    $response = $this->actingAs($admin)->get(route('administrator.payouts', ['tab' => 'waivers', 'history_page' => 2]), [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => $version,
        'X-Inertia-Partial-Component' => 'Admin/Payouts',
        'X-Inertia-Partial-Data' => 'feeWaivers,tab,tabs',
    ])->assertOk();

    expect(array_keys($response->json('props')))->toEqualCanonicalizing(['feeWaivers', 'tab', 'tabs', 'errors'])
        ->and($response->json('props.tab'))->toBe('waivers')
        ->and($response->json('url'))->toContain('history_page=2');
});

// ---- The demo data ----

test('the demo seeder gives every list on both pages a second page, once', function () {
    $this->seed(AdminListPagingDemoSeeder::class);
    $this->seed(AdminListPagingDemoSeeder::class);
    $admin = alpAdmin();

    $tab = fn (string $tab) => alpProps($this->actingAs($admin)->get(route('administrator.payouts', ['tab' => $tab])));
    $refunds = alpProps($this->actingAs($admin)->get(route('administrator.refund_requests')));

    foreach ([
        $tab('counsellors')['payoutHistory'], $tab('waivers')['feeWaivers'], $tab('accounts')['organizationPayoutAccounts'],
        $tab('organisations')['payableOrganizations'], $tab('organisations')['organizationPayouts'],
        $refunds['refundRequests'], $refunds['failedRefunds'],
    ] as $list) {
        expect($list['meta']['last_page'])->toBe(2)->and($list['data'])->toHaveCount(20);
    }
    expect(User::query()->where('username', AdminListPagingDemoSeeder::OWNER)->count())->toBe(1);
});
