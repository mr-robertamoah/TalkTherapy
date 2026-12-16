<?php

use App\Actions\PaymentHistory\ExportCounsellorEarningHistoryAction;
use App\Actions\Payout\GetCounsellorPayoutOverviewAction;
use App\DTOs\PaymentHistoryDTO;
use App\Enums\CounsellorEarningStatusEnum;
use App\Enums\CounsellorPayoutStatusEnum;
use App\Enums\SuspensionScopeEnum;
use App\Models\Administrator;
use App\Models\Counsellor;
use App\Models\CounsellorEarning;
use App\Models\CounsellorPayout;
use App\Models\CounsellorPayoutAccount;
use App\Models\Organization;
use App\Models\OrganizationInvoice;
use App\Models\OrganizationInvoiceLine;
use App\Models\PlatformFeeWaiver;
use App\Models\Report;
use App\Models\Session;
use App\Models\Suspension;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Csv;
use Database\Seeders\CounsellorEarningHistoryDemoSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;

// SCRUM-532: a counsellor's full earnings and payouts history (/counsellor/{id}/earnings), a payout's own earnings and
// the CSV of either. Helpers are file-local, ceh_-prefixed (tests run --parallel).

const CEH_THERAPY_NAME = 'Therapy about my secret addiction';
const CEH_SESSION_NAME = 'Session about my divorce papers';

function ceh_counsellor(string $name = 'Ama Counsellor'): Counsellor
{
    return Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id, 'name' => $name]);
}

// An anonymous client's therapy with this counsellor, whose name the client typed.
function ceh_therapy(Counsellor $counsellor, ?User $client = null): Therapy
{
    $client ??= User::query()->where('username', 'ceh_secret_client')->first()
        ?? User::factory()->adult()->create(['username' => 'ceh_secret_client', 'firstName' => 'Kofi', 'lastName' => 'Secretname']);

    return Therapy::factory()->create([
        'addedby_type' => User::class,
        'addedby_id' => $client->id,
        'counsellor_id' => $counsellor->id,
        'name' => CEH_THERAPY_NAME,
        'anonymous' => true,
    ]);
}

function ceh_earning(Counsellor $counsellor, array $overrides = [], ?Therapy $therapy = null, array $transaction = []): CounsellorEarning
{
    $therapy ??= ceh_therapy($counsellor);
    $payment = Transaction::factory()->create([
        'for_type' => Therapy::class,
        'for_id' => $therapy->id,
        'user_id' => $therapy->addedby_id,
        'amount' => $overrides['gross_amount'] ?? 10000,
        'currency' => $overrides['currency'] ?? 'GHS',
        ...$transaction,
    ]);

    return CounsellorEarning::factory()->create([
        'transaction_id' => $payment->id,
        'counsellor_id' => $counsellor->id,
        'gross_amount' => 10000,
        'fee_amount' => 1000,
        'net_amount' => 9000,
        'currency' => 'GHS',
        'status' => CounsellorEarningStatusEnum::pending->value,
        ...$overrides,
    ]);
}

function ceh_payout(Counsellor $counsellor, array $overrides = []): CounsellorPayout
{
    return CounsellorPayout::factory()->create([
        'counsellor_id' => $counsellor->id,
        'initiated_by_id' => $counsellor->user_id,
        'status' => CounsellorPayoutStatusEnum::succeeded->value,
        ...$overrides,
    ]);
}

function ceh_url(Counsellor|int $counsellor, array $query = [], string $name = 'counsellor.earnings'): string
{
    return route($name, ['counsellorId' => $counsellor instanceof Counsellor ? $counsellor->id : $counsellor, ...$query]);
}

function ceh_props(TestResponse $response): array
{
    return $response->viewData('page')['props'];
}

// An earning's label: its therapy by number and start date (PaymentSubjectLabel::forCounsellorEarning).
function ceh_label(CounsellorEarning $earning): string
{
    $therapy = $earning->transaction->for;

    return 'Therapy #'.$therapy->id.', started '.$therapy->created_at->format('j M Y');
}

// The CSV's lines (after the byte order mark it must start with) as arrays of cells.
function ceh_csv(TestResponse $response): array
{
    $content = $response->streamedContent();
    expect(str_starts_with($content, Csv::BOM))->toBeTrue();
    $lines = array_filter(explode("\n", substr($content, strlen(Csv::BOM))), fn ($line) => $line !== '');

    return array_values(array_map(fn ($line) => str_getcsv($line, escape: ''), $lines));
}

// --- access ----------------------------------------------------------------------------------------------------------

test('a guest is sent to sign in', function (string $name) {
    $counsellor = ceh_counsellor();
    $params = $name === 'counsellor.payouts.earnings' ? ['payoutId' => ceh_payout($counsellor)->id] : [];

    $this->get(ceh_url($counsellor, $params, $name))->assertRedirect(route('login'));
})->with(['counsellor.earnings', 'counsellor.earnings.export', 'counsellor.payouts.earnings']);

test('nobody but the counsellor reaches their history or its CSV: another user, another counsellor, an administrator', function (Closure $viewer, string $name) {
    $counsellor = ceh_counsellor();
    ceh_earning($counsellor);
    $params = $name === 'counsellor.payouts.earnings' ? ['payoutId' => ceh_payout($counsellor)->id] : [];

    $this->actingAs($viewer())->get(ceh_url($counsellor, $params, $name))->assertForbidden();
})->with([
    'another user' => [fn () => User::factory()->adult()->create()],
    'another counsellor' => [fn () => ceh_counsellor('Other')->user],
    'an administrator' => [fn () => User::factory()->adult()->has(Administrator::factory())->create()],
])->with(['counsellor.earnings', 'counsellor.earnings.export', 'counsellor.payouts.earnings']);

test('a counsellor that does not exist is not found, and the address takes only numbers', function () {
    $this->actingAs(User::factory()->adult()->create())->get(ceh_url(999999))->assertNotFound();
    $this->actingAs(User::factory()->adult()->create())->get(ceh_url(999999, [], 'counsellor.earnings.export'))->assertNotFound();
    $this->actingAs(ceh_counsellor()->user)->get('/counsellor/abc/earnings')->assertNotFound();
});

test('a bad filter from a stranger is refused before it is validated, so it tells them nothing', function () {
    $counsellor = ceh_counsellor();

    $this->actingAs(User::factory()->adult()->create())->get(ceh_url($counsellor, ['from' => 'nonsense']))->assertForbidden();
});

test('only GET answers', function () {
    $counsellor = ceh_counsellor();

    $this->actingAs($counsellor->user)->post(ceh_url($counsellor))->assertMethodNotAllowed();
    $this->actingAs($counsellor->user)->post(ceh_url($counsellor, [], 'counsellor.earnings.export'))->assertMethodNotAllowed();
});

// --- the earnings list -----------------------------------------------------------------------------------------------

test('every earning status is listed, reversed included, newest first', function () {
    $counsellor = ceh_counsellor();
    $ids = [];
    foreach (CounsellorEarningStatusEnum::values() as $index => $status) {
        $ids[$status] = ceh_earning($counsellor, ['status' => $status, 'created_at' => now()->subDays(10 - $index)])->id;
    }
    ceh_earning(ceh_counsellor('Other'));

    $response = $this->actingAs($counsellor->user)->get(ceh_url($counsellor))->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('Counsellor/Earnings')->where('kind', 'earnings'));
    $rows = ceh_props($response)['rows']['data'];

    expect(collect($rows)->pluck('status')->all())->toBe(array_reverse(CounsellorEarningStatusEnum::values()));
    expect(collect($rows)->pluck('id')->all())->toBe(array_reverse(array_values($ids)));
});

test('the earnings list is paged, and paging keeps the dates', function () {
    $counsellor = ceh_counsellor();
    $therapy = ceh_therapy($counsellor);
    for ($i = 0; $i < 12; $i++) {
        ceh_earning($counsellor, ['created_at' => now()->subDays($i + 1)], $therapy);
    }
    $from = now()->subMonth()->toDateString();

    $first = ceh_props($this->actingAs($counsellor->user)->get(ceh_url($counsellor, ['from' => $from])));
    $second = ceh_props($this->actingAs($counsellor->user)->get(ceh_url($counsellor, ['from' => $from, 'page' => 2])));

    expect($first['rows']['data'])->toHaveCount(10);
    expect($first['rows']['meta']['last_page'])->toBe(2);
    expect($first['rows']['links']['next'])->toContain('from='.$from);
    expect($second['rows']['data'])->toHaveCount(2);
    expect(array_intersect(collect($first['rows']['data'])->pluck('id')->all(), collect($second['rows']['data'])->pluck('id')->all()))->toBe([]);
});

test('each earning shows its date, a safe label, gross, fee, waived fee, net and who paid', function () {
    $counsellor = ceh_counsellor();
    $waiver = (new PlatformFeeWaiver(['starts_at' => now()->subMonth(), 'ends_at' => now()->subDay(), 'reason' => 'test']))->forceFill(['counsellor_id' => $counsellor->id]);
    $waiver->save();
    $organization = Organization::factory()->create(['is_consumer' => true, 'verified_at' => now()]);
    $client = ceh_earning($counsellor, ['created_at' => now()->subDays(3)]);
    $waived = ceh_earning($counsellor, [
        'fee_amount' => 0, 'net_amount' => 10000, 'waived_fee_amount' => 1000, 'platform_fee_waiver_id' => $waiver->id, 'created_at' => now()->subDays(2),
    ]);
    $byOrganization = ceh_earning($counsellor, ['created_at' => now()->subDay()], transaction: ['organization_id' => $organization->id]);
    $session = Session::factory()->create(['name' => CEH_SESSION_NAME, 'start_time' => '2026-02-03 10:00:00']);
    $line = OrganizationInvoiceLine::factory()->create(['session_id' => $session->id, 'counsellor_id' => $counsellor->id]);
    $retainer = CounsellorEarning::factory()->create([
        'transaction_id' => Transaction::factory()->create(['for_type' => OrganizationInvoice::class, 'for_id' => $line->organization_invoice_id])->id,
        'counsellor_id' => $counsellor->id, 'organization_invoice_line_id' => $line->id,
    ]);

    $rows = collect(ceh_props($this->actingAs($counsellor->user)->get(ceh_url($counsellor)))['rows']['data'])->keyBy('id');

    expect($rows[$client->id])->toMatchArray([
        'subjectLabel' => ceh_label($client), 'grossAmount' => 10000, 'feeAmount' => 1000, 'amount' => 9000,
        'commissionFree' => false, 'waivedFeeAmount' => 0, 'paidByOrganization' => false, 'currency' => 'GHS',
    ]);
    expect($rows[$client->id]['createdAt'])->not->toBeNull();
    expect($rows[$waived->id])->toMatchArray(['commissionFree' => true, 'waivedFeeAmount' => 1000, 'feeAmount' => 0, 'amount' => 10000]);
    expect($rows[$byOrganization->id]['paidByOrganization'])->toBeTrue();
    expect($rows[$retainer->id])->toMatchArray(['paidByOrganization' => true, 'subjectLabel' => 'Session on 3 Feb 2026']);
});

test('an anonymous client stays anonymous, and no therapy or session name is sent, on the page or in the CSV', function () {
    $counsellor = ceh_counsellor();
    $earning = ceh_earning($counsellor);
    $payout = ceh_payout($counsellor);
    $earning->update(['counsellor_payout_id' => $payout->id]);
    $session = Session::factory()->create(['name' => CEH_SESSION_NAME]);
    $line = OrganizationInvoiceLine::factory()->create(['session_id' => $session->id, 'counsellor_id' => $counsellor->id]);
    CounsellorEarning::factory()->create([
        'transaction_id' => Transaction::factory()->create(['for_type' => OrganizationInvoice::class, 'for_id' => $line->organization_invoice_id])->id,
        'counsellor_id' => $counsellor->id, 'organization_invoice_line_id' => $line->id,
    ]);
    $this->actingAs($counsellor->user);

    $outputs = [
        json_encode(ceh_props($this->get(ceh_url($counsellor)))),
        json_encode(ceh_props($this->get(ceh_url($counsellor, ['kind' => 'payouts'])))),
        $this->getJson(ceh_url($counsellor, ['payoutId' => $payout->id], 'counsellor.payouts.earnings'))->getContent(),
        $this->get(ceh_url($counsellor, [], 'counsellor.earnings.export'))->streamedContent(),
    ];

    foreach ($outputs as $output) {
        expect($output)->not->toContain('ceh_secret_client')->not->toContain('Kofi')->not->toContain('Secretname')
            ->not->toContain(CEH_THERAPY_NAME)->not->toContain(CEH_SESSION_NAME);
    }
});

// --- payouts ---------------------------------------------------------------------------------------------------------

test('the full payout history is listed and paged, each with how many earnings it claims', function () {
    $counsellor = ceh_counsellor();
    $payouts = collect(range(1, 12))->map(fn ($i) => ceh_payout($counsellor, ['created_at' => now()->subDays($i)]));
    ceh_earning($counsellor, ['counsellor_payout_id' => $payouts[0]->id, 'status' => CounsellorEarningStatusEnum::paidOut->value]);
    ceh_earning($counsellor, ['counsellor_payout_id' => $payouts[0]->id, 'status' => CounsellorEarningStatusEnum::paidOut->value]);
    ceh_payout(ceh_counsellor('Other'));

    $first = ceh_props($this->actingAs($counsellor->user)->get(ceh_url($counsellor, ['kind' => 'payouts'])));
    $second = ceh_props($this->actingAs($counsellor->user)->get(ceh_url($counsellor, ['kind' => 'payouts', 'page' => 2])));

    expect($first['kind'])->toBe('payouts');
    expect($first['columns'])->toBe(ExportCounsellorEarningHistoryAction::PAYOUT_COLUMNS);
    expect($first['rows']['data'])->toHaveCount(10);
    expect($first['rows']['data'][0])->toMatchArray(['id' => $payouts[0]->id, 'kind' => 'payout', 'earningsCount' => 2]);
    expect($first['rows']['links']['next'])->toContain('kind=payouts');
    expect(collect($second['rows']['data'])->pluck('id')->all())->toBe([$payouts[10]->id, $payouts[11]->id]);
});

test('a payout expands to exactly the earnings it claims', function () {
    $counsellor = ceh_counsellor();
    $payout = ceh_payout($counsellor);
    $mine = [
        ceh_earning($counsellor, ['counsellor_payout_id' => $payout->id, 'status' => CounsellorEarningStatusEnum::paidOut->value]),
        ceh_earning($counsellor, ['counsellor_payout_id' => $payout->id, 'status' => CounsellorEarningStatusEnum::paidOut->value]),
    ];
    ceh_earning($counsellor, ['counsellor_payout_id' => ceh_payout($counsellor)->id]);
    ceh_earning($counsellor);

    $response = $this->actingAs($counsellor->user)->getJson(ceh_url($counsellor, ['payoutId' => $payout->id], 'counsellor.payouts.earnings'))->assertOk();

    expect($response->headers->get('Cache-Control'))->toContain('no-store')->toContain('private');

    expect(collect($response->json('data'))->pluck('id')->sort()->values()->all())->toBe(collect($mine)->pluck('id')->sort()->values()->all());
    expect($response->json('data.0.kind'))->toBe('earning');
    expect($response->json('meta.total'))->toBe(2);
});

test('another counsellor\'s payout does not expand: the same 404 as one that does not exist', function () {
    $counsellor = ceh_counsellor();
    $other = ceh_counsellor('Other');
    $theirs = ceh_payout($other);
    ceh_earning($other, ['counsellor_payout_id' => $theirs->id]);

    $this->actingAs($counsellor->user)->getJson(ceh_url($counsellor, ['payoutId' => $theirs->id], 'counsellor.payouts.earnings'))->assertNotFound();
    $this->actingAs($counsellor->user)->getJson(ceh_url($counsellor, ['payoutId' => 999999], 'counsellor.payouts.earnings'))->assertNotFound();
});

// --- pending balances ------------------------------------------------------------------------------------------------

test('the pending balance is shown for every currency, on the page and in the settings payouts section', function () {
    $counsellor = ceh_counsellor();
    CounsellorPayoutAccount::factory()->create(['counsellor_id' => $counsellor->id, 'currency' => 'GHS']);
    ceh_earning($counsellor, ['net_amount' => 9000]);
    ceh_earning($counsellor, ['net_amount' => 4500]);
    ceh_earning($counsellor, ['net_amount' => 2000, 'currency' => 'USD']);
    ceh_earning($counsellor, ['net_amount' => 7000, 'status' => CounsellorEarningStatusEnum::paidOut->value]);
    ceh_earning($counsellor, ['net_amount' => 5000, 'status' => CounsellorEarningStatusEnum::reversed->value, 'currency' => 'NGN']);
    ceh_earning(ceh_counsellor('Other'), ['net_amount' => 100000, 'currency' => 'EUR']);

    $expected = [
        ['currency' => 'GHS', 'amount' => 13500, 'earnings' => 2, 'withdrawable' => true],
        ['currency' => 'USD', 'amount' => 2000, 'earnings' => 1, 'withdrawable' => false],
    ];

    expect(ceh_props($this->actingAs($counsellor->user)->get(ceh_url($counsellor)))['pendingBalances'])->toBe($expected);
    $settings = ceh_props($this->actingAs($counsellor->user)->get(route('counsellor.settings', ['counsellorId' => $counsellor->id])));
    expect($settings['payoutOverview']['pendingBalances'])->toBe($expected);
    expect($settings['payoutOverview']['availableAmount'])->toBe(13500);
});

test('without a payout destination, the available balance is one currency\'s, never a sum across currencies', function () {
    $counsellor = ceh_counsellor();
    ceh_earning($counsellor, ['net_amount' => 9000, 'currency' => 'GHS', 'created_at' => now()->subDays(2)]);
    ceh_earning($counsellor, ['net_amount' => 2000, 'currency' => 'USD', 'created_at' => now()->subDay()]);

    $overview = ceh_props($this->actingAs($counsellor->user)->get(route('counsellor.settings', ['counsellorId' => $counsellor->id])))['payoutOverview'];

    expect($overview['currency'])->toBe('USD');
    expect($overview['availableAmount'])->toBe(2000);
    expect($overview['pendingEarnings'])->not->toBeEmpty();
    expect(collect($overview['pendingEarnings'])->pluck('currency')->unique()->all())->toBe([$overview['currency']]);
    expect(collect($overview['pendingBalances'])->pluck('withdrawable')->unique()->all())->toBe([false]);
});

// SCRUM-544: the earnings page labels a balance withdrawable or not only once a payout destination exists.
test('the earnings page says whether a payout destination exists', function () {
    $counsellor = ceh_counsellor();
    ceh_earning($counsellor, ['net_amount' => 9000, 'currency' => 'GHS']);

    expect(ceh_props($this->actingAs($counsellor->user)->get(ceh_url($counsellor)))['hasPayoutDestination'])->toBeFalse();

    CounsellorPayoutAccount::factory()->create(['counsellor_id' => $counsellor->id, 'currency' => 'GHS']);

    expect(ceh_props($this->actingAs($counsellor->user)->get(ceh_url($counsellor)))['hasPayoutDestination'])->toBeTrue();
});

// --- the date filter -------------------------------------------------------------------------------------------------

test('the date filter narrows earnings and payouts to the days chosen, inclusive', function () {
    $counsellor = ceh_counsellor();
    $inside = ceh_earning($counsellor, ['created_at' => '2026-03-10 23:59:00']);
    ceh_earning($counsellor, ['created_at' => '2026-02-28 12:00:00']);
    ceh_earning($counsellor, ['created_at' => '2026-03-11 00:00:01']);
    $payout = ceh_payout($counsellor, ['created_at' => '2026-03-01 00:00:00']);
    ceh_payout($counsellor, ['created_at' => '2026-04-01 00:00:00']);
    $query = ['from' => '2026-03-01', 'to' => '2026-03-10'];

    $earnings = ceh_props($this->actingAs($counsellor->user)->get(ceh_url($counsellor, $query)));
    $payouts = ceh_props($this->actingAs($counsellor->user)->get(ceh_url($counsellor, [...$query, 'kind' => 'payouts'])));

    expect(collect($earnings['rows']['data'])->pluck('id')->all())->toBe([$inside->id]);
    expect((array) $earnings['filters'])->toBe($query);
    expect(collect($payouts['rows']['data'])->pluck('id')->all())->toBe([$payout->id]);
});

test('a bad filter is refused and sends the visit back to the page without it', function (array $query, string $field) {
    $counsellor = ceh_counsellor();

    $this->actingAs($counsellor->user)->get(ceh_url($counsellor, $query))
        ->assertRedirect(ceh_url($counsellor, ($query['kind'] ?? null) === 'payouts' ? ['kind' => 'payouts'] : []))
        ->assertSessionHasErrors($field);
})->with([
    'a date that is not a date' => [['from' => 'yesterday'], 'from'],
    'a day that does not exist' => [['to' => '2026-02-30'], 'to'],
    'to before from' => [['from' => '2026-03-10', 'to' => '2026-03-01', 'kind' => 'payouts'], 'to'],
    'an unknown list' => [['kind' => 'refunds'], 'kind'],
    'a year out of range' => [['from' => '1999-12-31'], 'from'],
]);

// --- the CSV ---------------------------------------------------------------------------------------------------------

test('the earnings CSV has exactly the fields the page shows, row for row', function () {
    $counsellor = ceh_counsellor();
    $organization = Organization::factory()->create(['is_consumer' => true, 'verified_at' => now()]);
    $reversed = ceh_earning($counsellor, ['created_at' => '2026-03-02 10:00:00', 'status' => CounsellorEarningStatusEnum::reversed->value]);
    $waived = ceh_earning($counsellor, ['created_at' => '2026-03-03 10:00:00', 'gross_amount' => 12345, 'fee_amount' => 0, 'net_amount' => 12345, 'waived_fee_amount' => 1234, 'platform_fee_waiver_id' => PlatformFeeWaiver::factory()->ended()->create()->id]);
    $byOrganization = ceh_earning($counsellor, ['created_at' => '2026-03-04 10:00:00', 'currency' => 'USD'], transaction: ['organization_id' => $organization->id]);
    $this->actingAs($counsellor->user);

    $page = ceh_props($this->get(ceh_url($counsellor)));
    $response = $this->get(ceh_url($counsellor, [], 'counsellor.earnings.export'))->assertOk()->assertDownload('talktherapy-earnings-'.now()->toDateString().'.csv');
    $csv = ceh_csv($response);

    expect($response->headers->get('Content-Type'))->toContain('text/csv');
    expect($page['columns'])->toBe(ExportCounsellorEarningHistoryAction::EARNING_COLUMNS);
    expect($csv[0])->toBe(array_map(fn ($column) => __("earnings.columns.{$column}"), $page['columns']));
    expect($csv[0])->toBe(['Date', 'For', 'Paid by', 'Currency', 'Gross', 'Platform fee', 'Fee waived', 'Organisation share', 'Shared with', 'Net', 'Status']);
    expect(count($csv) - 1)->toBe(count($page['rows']['data']));
    expect(array_slice($csv, 1))->toBe([
        ['2026-03-04', ceh_label($byOrganization), 'Organisation', 'USD', '100.00', '10.00', '', '', '', '90.00', 'Pending'],
        ['2026-03-03', ceh_label($waived), 'Client', 'GHS', '123.45', '0.00', '12.34', '', '', '123.45', 'Pending'],
        ['2026-03-02', ceh_label($reversed), 'Client', 'GHS', '100.00', '10.00', '', '', '', '90.00', 'Reversed'],
    ]);
    foreach ($page['rows']['data'] as $index => $row) {
        expect($csv[$index + 1])->toBe(ExportCounsellorEarningHistoryAction::cells($row, 'earnings'));
    }
});

test('the payouts CSV has the payout fields, and both CSVs keep the date filter', function () {
    $counsellor = ceh_counsellor();
    $payout = ceh_payout($counsellor, ['created_at' => '2026-03-05 10:00:00', 'amount' => 18000, 'reference' => 'payout_ref_1']);
    ceh_earning($counsellor, ['counsellor_payout_id' => $payout->id, 'created_at' => '2026-03-01 10:00:00']);
    ceh_earning($counsellor, ['created_at' => '2026-01-01 10:00:00']);
    ceh_payout($counsellor, ['created_at' => '2026-01-05 10:00:00']);
    $this->actingAs($counsellor->user);

    $payouts = ceh_csv($this->get(ceh_url($counsellor, ['kind' => 'payouts', 'from' => '2026-03-01'], 'counsellor.earnings.export')));
    $earnings = ceh_csv($this->get(ceh_url($counsellor, ['from' => '2026-03-01'], 'counsellor.earnings.export')));

    expect($payouts)->toBe([
        ['Date', 'Reference', 'Currency', 'Amount', 'Status', 'Earnings'],
        ['2026-03-05', 'payout_ref_1', 'GHS', '180.00', 'Succeeded', '1'],
    ]);
    expect($earnings)->toHaveCount(2);
    expect($earnings[1][0])->toBe('2026-03-01');
});

test('the CSV has only the counsellor\'s own data, past one page of it', function () {
    $counsellor = ceh_counsellor();
    $other = ceh_counsellor('Bea Other');
    $therapy = ceh_therapy($counsellor);
    for ($i = 0; $i < 55; $i++) {
        ceh_earning($counsellor, [], $therapy);
    }
    ceh_earning($other, ['gross_amount' => 77777]);
    ceh_payout($other, ['reference' => 'their_payout_ref']);

    $earnings = $this->actingAs($counsellor->user)->get(ceh_url($counsellor, [], 'counsellor.earnings.export'));
    $payouts = $this->actingAs($counsellor->user)->get(ceh_url($counsellor, ['kind' => 'payouts'], 'counsellor.earnings.export'));

    expect(ceh_csv($earnings))->toHaveCount(56);
    expect($earnings->streamedContent())->not->toContain('Bea Other')->not->toContain('777.77');
    expect(ceh_csv($payouts))->toHaveCount(1);
    expect($payouts->streamedContent())->not->toContain('their_payout_ref');
});

test('a CSV cell a spreadsheet would run as a formula is written as text', function () {
    $counsellor = ceh_counsellor('=HYPERLINK("http://evil.example","x")');
    ceh_payout($counsellor, ['reference' => '=cmd|"/c calc"!A1']);
    ceh_earning($counsellor);
    $this->actingAs($counsellor->user);

    $payouts = ceh_csv($this->get(ceh_url($counsellor, ['kind' => 'payouts'], 'counsellor.earnings.export')));

    expect($payouts[1][1])->toBe("'=cmd|\"/c calc\"!A1");
    foreach (['=1+1', '+1', '-1+2', '@SUM(A1)', "\t=1", "\r=1"] as $value) {
        expect(ExportCounsellorEarningHistoryAction::safe($value))->toBe("'".$value);
    }
    expect(ExportCounsellorEarningHistoryAction::safe('Therapy with =x'))->toBe('Therapy with =x');
    expect(ExportCounsellorEarningHistoryAction::safe('90.00'))->toBe('90.00');
    // A plain number, negative included, stays a number (App\Support\Csv): it can't run.
    expect(ExportCounsellorEarningHistoryAction::safe('-1'))->toBe('-1');
    // S2: hidden behind spaces, a line break, a byte order mark, or a full-width sign.
    foreach ([' =1+1', "\n=1", "\u{FEFF}=1", "\u{FF1D}1+1", '  @x'] as $value) {
        expect(ExportCounsellorEarningHistoryAction::safe($value))->toBe("'".$value);
    }
    // S3: amounts stay numbers -- a negative one isn't quoted into text.
    $cells = ExportCounsellorEarningHistoryAction::cells(['createdAt' => now(), 'reference' => '-ref', 'currency' => 'GHS', 'amount' => -500, 'status' => 'FAILED', 'earningsCount' => 0], 'payouts');
    expect($cells)->toBe([now()->utc()->toDateString(), "'-ref", 'GHS', '-5.00', 'Failed', '0']);
});

test('the CSV is rate limited', function () {
    $counsellor = ceh_counsellor();
    ceh_earning($counsellor);
    $this->actingAs($counsellor->user);

    for ($i = 0; $i < 5; $i++) {
        $this->get(ceh_url($counsellor, [], 'counsellor.earnings.export'))->assertOk();
    }

    $this->get(ceh_url($counsellor, [], 'counsellor.earnings.export'))->assertTooManyRequests();
    // The page itself is limited separately.
    $this->get(ceh_url($counsellor))->assertOk();
});

// --- the settings page link and seed data ----------------------------------------------------------------------------

test('the demo seeder gives a counsellor earnings in every listed state, two currencies pending, and payouts of each kind', function () {
    $this->seed(CounsellorEarningHistoryDemoSeeder::class);
    $this->seed(CounsellorEarningHistoryDemoSeeder::class);

    $counsellor = User::query()->where('username', 'earnings_history_demo_counsellor')->firstOrFail()->counsellor;
    $props = ceh_props($this->actingAs($counsellor->user)->get(ceh_url($counsellor)));

    expect($counsellor->earnings()->count())->toBe(14);
    expect($counsellor->earnings()->distinct()->pluck('status')->sort()->values()->all())
        ->toBe(['PAID_OUT', 'PENDING', 'PROCESSING', 'REVERSED']);
    expect($counsellor->payouts()->distinct()->pluck('status')->sort()->values()->all())
        ->toBe(['FAILED', 'PROCESSING', 'SUCCEEDED']);
    expect($props['rows']['meta']['last_page'])->toBe(2);
    expect(collect($props['pendingBalances'])->pluck('currency')->all())->toBe(['GHS', 'USD']);
    expect(json_encode($props))->not->toContain(CounsellorEarningHistoryDemoSeeder::THERAPY_NAME)->not->toContain('earnings_history_demo_anon_client');
});

// --- review fixes ----------------------------------------------------------------------------------------------------

test('the CSV walks the list by keyset: an earning added while it streams causes no duplicate and no gap', function () {
    $counsellor = ceh_counsellor();
    $therapy = ceh_therapy($counsellor);
    for ($i = 0; $i < 60; $i++) {
        // A distinct gross per row, to tell rows apart in the file.
        ceh_earning($counsellor, ['gross_amount' => 10000 + $i, 'created_at' => now()->subHours(100 - $i)], $therapy);
    }

    $lines = [];
    foreach (ExportCounsellorEarningHistoryAction::new()->execute(PaymentHistoryDTO::new()->fromArray(['user' => $counsellor->user, 'counsellor' => $counsellor])) as $cells) {
        $lines[] = $cells;
        // After the first 50-row chunk is written (header + 50), a newer earning arrives before the next chunk is read.
        if (count($lines) === 51) {
            ceh_earning($counsellor, ['gross_amount' => 99999, 'created_at' => now()], $therapy);
        }
    }

    $grosses = array_column(array_slice($lines, 1), 4);
    expect($grosses)->toHaveCount(60);
    expect(array_unique($grosses))->toHaveCount(60);
    expect($grosses)->not->toContain('999.99');
    expect($grosses)->toBe(array_map(fn ($i) => number_format((10000 + $i) / 100, 2, '.', ''), range(59, 0)));
});

test('the CSV runs no COUNT query', function () {
    $counsellor = ceh_counsellor();
    ceh_earning($counsellor);
    DB::enableQueryLog();

    $this->actingAs($counsellor->user)->get(ceh_url($counsellor, [], 'counsellor.earnings.export'))->streamedContent();

    expect(collect(DB::getQueryLog())->pluck('query')->filter(fn ($sql) => str_contains(strtolower($sql), 'count(*) as aggregate'))->all())->toBe([]);
});

test('an earning names its therapy by number and start date, a session by its date, never the client', function () {
    $counsellor = ceh_counsellor();
    $therapy = ceh_therapy($counsellor);
    $session = Session::factory()->create(['name' => CEH_SESSION_NAME, 'for_type' => Therapy::class, 'for_id' => $therapy->id, 'start_time' => '2026-04-05 09:00:00']);
    $sessionEarning = CounsellorEarning::factory()->create([
        'counsellor_id' => $counsellor->id,
        'transaction_id' => Transaction::factory()->create(['for_type' => Session::class, 'for_id' => $session->id, 'user_id' => $therapy->addedby_id])->id,
    ]);
    $therapyEarning = ceh_earning($counsellor, [], $therapy);

    $rows = collect(ceh_props($this->actingAs($counsellor->user)->get(ceh_url($counsellor)))['rows']['data'])->keyBy('id');

    expect($rows[$sessionEarning->id])->toMatchArray(['subjectType' => 'Session', 'subjectLabel' => 'Session on 5 Apr 2026']);
    expect($rows[$therapyEarning->id])->toMatchArray(['subjectType' => 'Therapy', 'subjectLabel' => 'Therapy #'.$therapy->id.', started '.$therapy->created_at->format('j M Y')]);
    expect(json_encode($rows))->not->toContain('Ama Counsellor')->not->toContain(CEH_SESSION_NAME)->not->toContain(CEH_THERAPY_NAME);
});

test('the dashboard\'s payout overview doesn\'t compute every currency\'s pending balance; the settings page does', function () {
    $counsellor = ceh_counsellor();
    ceh_earning($counsellor);

    expect(GetCounsellorPayoutOverviewAction::new()->execute($counsellor))->not->toHaveKey('pendingBalances');
    expect(GetCounsellorPayoutOverviewAction::new()->execute($counsellor, withPendingBalances: true))->toHaveKey('pendingBalances');
});

test('a counsellor whose counsellor role is suspended still sees and downloads their history; a suspended account does not', function () {
    $counsellor = ceh_counsellor();
    ceh_earning($counsellor);
    $suspend = function (string $scope) use ($counsellor) {
        $report = new Report(['description' => 'x', 'data' => []]);
        $report->addedby()->associate(User::factory()->create());
        $report->save();
        Suspension::query()->forceCreate(['user_id' => $counsellor->user_id, 'report_id' => $report->id, 'scope' => $scope, 'starts_at' => now()->subMinute(), 'public_reason' => 'For the test.']);
    };

    $suspend(SuspensionScopeEnum::counsellor->value);
    $this->actingAs($counsellor->user)->get(ceh_url($counsellor))->assertOk();
    $this->actingAs($counsellor->user)->get(ceh_url($counsellor, [], 'counsellor.earnings.export'))->assertOk();

    $suspend(SuspensionScopeEnum::account->value);
    $fresh = User::query()->findOrFail($counsellor->user_id);
    $this->actingAs($fresh)->get(ceh_url($counsellor))->assertRedirect(route('suspended.show'));
    $this->actingAs($fresh)->get(ceh_url($counsellor, [], 'counsellor.earnings.export'))->assertRedirect(route('suspended.show'));
});
