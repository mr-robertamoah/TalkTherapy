<?php

use App\Enums\CounsellorEarningStatusEnum;
use App\Enums\CounsellorPayoutStatusEnum;
use App\Enums\OrganizationAdminRoleEnum;
use App\Enums\OrganizationInvoiceStatusEnum;
use App\Enums\OrganizationMemberStatusEnum;
use App\Enums\RefundStatusEnum;
use App\Enums\TransactionStatusEnum;
use App\Models\Counsellor;
use App\Models\CounsellorEarning;
use App\Models\CounsellorPayout;
use App\Models\GroupTherapy;
use App\Models\Organization;
use App\Models\OrganizationInvoice;
use App\Models\OrganizationInvoiceLine;
use App\Models\Refund;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use App\Support\OrganizationReconciliationCsv;
use Database\Seeders\OrganizationReconciliationDemoSeeder;
use Illuminate\Support\Facades\View;
use Illuminate\Testing\TestResponse;

// SCRUM-533 (P5): the organisation reconciliation page's filters, refunds column, per-currency totals, CSV export and
// settled-invoice PDF. Helpers are file-local (recx*): Pest runs files in parallel processes.

const RECX_THERAPY_NAME = 'Recx private therapy name about my panic attacks';
const RECX_SESSION_NAME = 'Recx private session name about my divorce';

function recxOrganization(): array
{
    $organization = Organization::factory()->create(['is_consumer' => true, 'verified_at' => now()]);
    $owner = User::factory()->create();
    $organization->admins()->attach($owner->id, ['role' => OrganizationAdminRoleEnum::owner->value]);

    return [$organization, $owner];
}

function recxMember(Organization $organization, array $attributes = []): User
{
    $member = User::factory()->create($attributes);
    $organization->members()->create(['user_id' => $member->id, 'status' => OrganizationMemberStatusEnum::active->value, 'source' => 'INVITED']);

    return $member;
}

function recxCounsellor(string $name): Counsellor
{
    return Counsellor::factory()->create(['user_id' => User::factory(), 'name' => $name]);
}

function recxTherapy(Counsellor $counsellor, ?User $client = null): Therapy
{
    return Therapy::factory()->create([
        'addedby_type' => User::class, 'addedby_id' => $client?->id ?? User::factory(),
        'counsellor_id' => $counsellor->id, 'name' => RECX_THERAPY_NAME,
    ]);
}

function recxCharge(Organization $organization, Therapy|Session|GroupTherapy $for, array $attributes = []): Transaction
{
    $transaction = Transaction::factory()->create([
        'for_type' => $for::class, 'for_id' => $for->id, 'organization_id' => $organization->id,
        'amount' => 10000, 'currency' => 'GHS', 'status' => TransactionStatusEnum::success->value,
        ...collect($attributes)->except('created_at')->all(),
    ]);

    if (isset($attributes['created_at'])) {
        $transaction->forceFill(['created_at' => $attributes['created_at']])->saveQuietly();
    }

    return $transaction;
}

function recxEarning(Transaction $transaction, Counsellor $counsellor, array $attributes = []): CounsellorEarning
{
    return CounsellorEarning::factory()->create([
        'transaction_id' => $transaction->id, 'counsellor_id' => $counsellor->id,
        'gross_amount' => $transaction->amount, 'net_amount' => (int) ($transaction->amount * 0.9), 'fee_amount' => (int) ($transaction->amount * 0.1),
        'currency' => $transaction->currency, ...$attributes,
    ]);
}

function recxRefund(Transaction $transaction, RefundStatusEnum $status, ?int $amount = null): Refund
{
    return Refund::factory()->create([
        'transaction_id' => $transaction->id, 'amount' => $amount ?? $transaction->amount, 'currency' => $transaction->currency,
        'status' => $status->value, 'reason' => 'Recx private refund reason',
    ]);
}

function recxInvoice(Organization $organization, array $attributes = [], array $lines = []): OrganizationInvoice
{
    $invoice = OrganizationInvoice::factory()->create(['organization_id' => $organization->id, ...$attributes]);

    foreach ($lines as $line) {
        OrganizationInvoiceLine::factory()->create([
            'organization_invoice_id' => $invoice->id, 'currency' => $invoice->currency,
            'session_id' => Session::factory()->create(['name' => RECX_SESSION_NAME, 'start_time' => '2026-03-03 10:00:00'])->id,
            ...$line,
        ]);
    }

    return $invoice;
}

function recxSettled(Organization $organization, string $periodStart, int $amount, array $lines = [], string $currency = 'GHS'): OrganizationInvoice
{
    return recxInvoice($organization, [
        'period_start' => $periodStart, 'period_end' => date('Y-m-t', strtotime($periodStart)),
        'status' => OrganizationInvoiceStatusEnum::settled->value, 'amount' => $amount, 'currency' => $currency,
    ], $lines);
}

function recxPage($test, Organization $organization, array $query = []): array
{
    $props = [];
    $test->get(route('organizations.reconciliation', ['organizationId' => $organization->id, ...$query]))
        ->assertOk()
        ->assertInertia(function ($page) use (&$props) {
            $props = $page->toArray()['props'];
        });

    return $props;
}

// The CSV as rows of cells, without the byte-order mark.
function recxCsv(TestResponse $response): array
{
    $body = $response->getContent();
    expect(str_starts_with($body, "\xEF\xBB\xBF"))->toBeTrue();
    $lines = preg_split('/\r?\n/', trim(substr($body, 3)));

    return array_map(fn (string $line) => str_getcsv($line, ',', '"', ''), $lines);
}

function recxCsvUrl(Organization $organization, string $section, array $query = []): string
{
    return route('organizations.reconciliation.export', ['organizationId' => $organization->id, 'section' => $section, ...$query]);
}

// The PDF's HTML, as dompdf received it (the PDF stream itself is compressed).
function recxPdfHtml($test, Organization $organization, OrganizationInvoice $invoice): string
{
    $data = null;
    View::composer('pdf.organization-invoice', function ($view) use (&$data) {
        $data = $view->getData();
    });

    $test->get(route('organizations.reconciliation.invoice_pdf', ['organizationId' => $organization->id, 'invoiceId' => $invoice->id]))
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf');

    expect($data)->not->toBeNull();

    return view('pdf.organization-invoice', $data)->render();
}

// -- Filters ----------------------------------------------------------------------------------------------------------

test('the date filters narrow charges by their date and invoices by the day their period ends', function () {
    [$organization, $owner] = recxOrganization();
    $therapy = recxTherapy(recxCounsellor('Dr. Date'));
    $early = recxCharge($organization, $therapy, ['created_at' => '2026-09-10 12:00:00']);
    $inside = recxCharge($organization, $therapy, ['created_at' => '2026-10-01 00:00:00']);
    $lastDay = recxCharge($organization, $therapy, ['created_at' => '2026-10-31 23:59:59']);
    $late = recxCharge($organization, $therapy, ['created_at' => '2026-11-01 00:00:00']);
    $september = recxSettled($organization, '2026-09-01', 1000);
    $october = recxSettled($organization, '2026-10-01', 2000);

    $this->actingAs($owner);
    $props = recxPage($this, $organization, ['from' => '2026-10-01', 'to' => '2026-10-31']);

    expect(collect($props['financedTransactions']['data'])->pluck('id')->sort()->values()->all())->toBe(collect([$inside->id, $lastDay->id])->sort()->values()->all())
        ->and(collect($props['retainerInvoices']['data'])->pluck('id')->all())->toBe([$october->id])
        ->and((array) $props['filters'])->toBe(['from' => '2026-10-01', 'to' => '2026-10-31']);

    // Only `from`: the September invoice ends before it.
    $props = recxPage($this, $organization, ['from' => '2026-09-30']);
    expect(collect($props['retainerInvoices']['data'])->pluck('id')->all())->toBe([$october->id, $september->id]);
    expect(collect($props['financedTransactions']['data'])->pluck('id'))->not->toContain($early->id)->toContain($late->id);
});

test('the status filter covers each list\'s own statuses', function () {
    [$organization, $owner] = recxOrganization();
    $therapy = recxTherapy(recxCounsellor('Dr. Status'));
    $paid = recxCharge($organization, $therapy, ['status' => TransactionStatusEnum::success->value]);
    $pending = recxCharge($organization, $therapy, ['status' => TransactionStatusEnum::pending->value]);
    $failed = recxCharge($organization, $therapy, ['status' => TransactionStatusEnum::failed->value]);
    $abandoned = recxCharge($organization, $therapy, ['status' => TransactionStatusEnum::abandoned->value]);
    $settled = recxSettled($organization, '2026-08-01', 1000);
    $open = recxInvoice($organization, ['period_start' => '2026-09-01', 'period_end' => '2026-09-30', 'status' => OrganizationInvoiceStatusEnum::open->value]);
    $charging = recxInvoice($organization, ['period_start' => '2026-07-01', 'period_end' => '2026-07-31', 'status' => OrganizationInvoiceStatusEnum::pending->value]);
    $failedInvoice = recxInvoice($organization, ['period_start' => '2026-06-01', 'period_end' => '2026-06-30', 'status' => OrganizationInvoiceStatusEnum::failed->value]);

    $this->actingAs($owner);
    $ids = fn (array $props, string $list) => collect($props[$list]['data'])->pluck('id')->sort()->values()->all();

    $props = recxPage($this, $organization, ['status' => 'paid']);
    expect($ids($props, 'financedTransactions'))->toBe([$paid->id])->and($ids($props, 'retainerInvoices'))->toBe([$settled->id]);

    $props = recxPage($this, $organization, ['status' => 'in_progress']);
    expect($ids($props, 'financedTransactions'))->toBe([$pending->id])
        ->and($ids($props, 'retainerInvoices'))->toBe(collect([$open->id, $charging->id])->sort()->values()->all());

    $props = recxPage($this, $organization, ['status' => 'failed']);
    expect($ids($props, 'financedTransactions'))->toBe(collect([$failed->id, $abandoned->id])->sort()->values()->all())
        ->and($ids($props, 'retainerInvoices'))->toBe([$failedInvoice->id])
        ->and($props['statuses'])->toBe(['paid', 'in_progress', 'failed']);
});

test('the counsellor filter keeps the rows naming that counsellor -- a therapy, a session of one, a group earning -- and only their invoice lines', function () {
    [$organization, $owner] = recxOrganization();
    $ama = recxCounsellor('Dr. Ama Filter');
    $kofi = recxCounsellor('Dr. Kofi Filter');
    $amaTherapy = recxCharge($organization, recxTherapy($ama));
    $session = Session::factory()->create(['name' => RECX_SESSION_NAME]);
    $session->for()->associate(recxTherapy($ama))->save();
    $amaSession = recxCharge($organization, $session);
    $group = GroupTherapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => User::factory()]);
    $groupCharge = recxCharge($organization, $group);
    recxEarning($groupCharge, $kofi);
    recxEarning($groupCharge, $ama);
    $kofiOnly = recxCharge($organization, recxTherapy($kofi));
    $both = recxSettled($organization, '2026-10-01', 9000, [['counsellor_id' => $ama->id], ['counsellor_id' => $kofi->id]]);
    recxSettled($organization, '2026-09-01', 4000, [['counsellor_id' => $kofi->id]]);

    // Another organisation's charge with Ama: never listed, and doesn't make her an option elsewhere.
    [$other] = recxOrganization();
    recxCharge($other, recxTherapy($ama));

    $this->actingAs($owner);
    $props = recxPage($this, $organization, ['counsellor' => $ama->id]);

    expect(collect($props['financedTransactions']['data'])->pluck('id')->sort()->values()->all())
        ->toBe(collect([$amaTherapy->id, $amaSession->id, $groupCharge->id])->sort()->values()->all())
        ->and(collect($props['financedTransactions']['data'])->pluck('id'))->not->toContain($kofiOnly->id);

    $invoices = $props['retainerInvoices']['data'];
    expect($invoices)->toHaveCount(1)
        ->and($invoices[0]['id'])->toBe($both->id)
        ->and(collect($invoices[0]['lines'])->pluck('counsellorName')->all())->toBe(['Dr. Ama Filter'])
        // The invoice's own amount is still the whole invoice.
        ->and($invoices[0]['amount'])->toBe(9000)
        ->and($props['counsellors'])->toBe([
            ['id' => $ama->id, 'name' => 'Dr. Ama Filter'],
            ['id' => $kofi->id, 'name' => 'Dr. Kofi Filter'],
        ]);
});

test('paging links and the JSON lists keep the filters', function () {
    [$organization, $owner] = recxOrganization();
    $therapy = recxTherapy(recxCounsellor('Dr. Pages'));
    foreach (range(1, 12) as $day) {
        recxCharge($organization, $therapy, ['created_at' => sprintf('2026-10-%02d 09:00:00', $day)]);
    }
    recxCharge($organization, $therapy, ['status' => TransactionStatusEnum::failed->value, 'created_at' => '2026-10-20 09:00:00']);

    $this->actingAs($owner);
    $props = recxPage($this, $organization, ['status' => 'paid']);

    expect($props['financedTransactions']['data'])->toHaveCount(10)
        ->and($props['financedTransactions']['meta']['total'])->toBe(12)
        ->and($props['financedTransactions']['links']['next'])->toContain('status=paid');

    $json = $this->getJson($props['financedTransactions']['links']['next'])->assertOk();
    expect($json->json('data'))->toHaveCount(2)
        ->and(collect($json->json('data'))->pluck('status')->unique()->all())->toBe([TransactionStatusEnum::success->value]);

    $this->getJson(route('organizations.reconciliation.invoices', ['organizationId' => $organization->id, 'status' => 'failed']))
        ->assertOk()->assertJsonCount(0, 'data');
});

test('a bad filter sends the page back without filters, with the error; the JSON lists answer 422', function (array $query, string $field) {
    [$organization, $owner] = recxOrganization();
    $this->actingAs($owner);

    $this->get(route('organizations.reconciliation', ['organizationId' => $organization->id, ...$query]))
        ->assertRedirect(route('organizations.reconciliation', ['organizationId' => $organization->id]))
        ->assertSessionHasErrors($field);

    $this->getJson(route('organizations.reconciliation.transactions', ['organizationId' => $organization->id, ...$query]))
        ->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    'an unparseable date' => [['from' => 'tomorrow'], 'from'],
    'to before from' => [['from' => '2026-10-02', 'to' => '2026-10-01'], 'to'],
    'a raw status' => [['status' => 'SUCCESS'], 'status'],
    'a counsellor that isn\'t an id' => [['counsellor' => 'ama'], 'counsellor'],
]);

// -- Refunds and reversals ----------------------------------------------------------------------------------------------

test('the refunds column shows each refund and what ReconcileOrgFinancedRefundAction did: reversed, manual follow-up, or nothing yet', function () {
    [$organization, $owner] = recxOrganization();
    $counsellor = recxCounsellor('Dr. Refund');
    $therapy = recxTherapy($counsellor);

    $reversed = recxCharge($organization, $therapy, ['amount' => 12000, 'created_at' => now()->subDays(4)]);
    recxEarning($reversed, $counsellor, ['net_amount' => 10800, 'fee_amount' => 1200, 'status' => CounsellorEarningStatusEnum::reversed->value]);
    recxRefund($reversed, RefundStatusEnum::success);

    $manual = recxCharge($organization, $therapy, ['amount' => 9000, 'created_at' => now()->subDays(3)]);
    recxEarning($manual, $counsellor, [
        'net_amount' => 8100, 'fee_amount' => 900, 'status' => CounsellorEarningStatusEnum::paidOut->value,
        'counsellor_payout_id' => CounsellorPayout::factory()->create(['counsellor_id' => $counsellor->id, 'status' => CounsellorPayoutStatusEnum::succeeded->value])->id,
    ]);
    recxRefund($manual, RefundStatusEnum::success);

    $inProgress = recxCharge($organization, $therapy, ['amount' => 7000, 'created_at' => now()->subDays(2)]);
    recxEarning($inProgress, $counsellor, ['status' => CounsellorEarningStatusEnum::pending->value]);
    recxRefund($inProgress, RefundStatusEnum::processing);

    $untouched = recxCharge($organization, $therapy, ['created_at' => now()->subDay()]);
    recxEarning($untouched, $counsellor);

    $this->actingAs($owner);
    $rows = collect(recxPage($this, $organization)['financedTransactions']['data'])->keyBy('id');

    expect($rows[$reversed->id]['refundOutcome'])->toBe(['reversedAmount' => 10800, 'needsManualReview' => false])
        ->and($rows[$reversed->id]['refunds'][0])->toMatchArray(['amount' => 12000, 'currency' => 'GHS', 'status' => 'SUCCESS'])
        ->and($rows[$reversed->id]['refunds'][0])->not->toHaveKey('reason')
        ->and($rows[$manual->id]['refundOutcome'])->toBe(['reversedAmount' => null, 'needsManualReview' => true])
        ->and($rows[$inProgress->id]['refundOutcome'])->toBeNull()
        ->and($rows[$inProgress->id]['refunds'][0]['status'])->toBe('PROCESSING')
        ->and($rows[$untouched->id]['refundOutcome'])->toBeNull()
        ->and($rows[$untouched->id]['refunds'])->toBe([]);
});

test('a retainer invoice shows its settlement charge\'s refunds and reversed shares', function () {
    [$organization, $owner] = recxOrganization();
    $counsellor = recxCounsellor('Dr. Invoice Refund');
    $invoice = recxSettled($organization, '2026-10-01', 9900, [['counsellor_id' => $counsellor->id, 'net_amount' => 9000, 'fee_amount' => 900]]);
    $settlement = Transaction::factory()->create([
        'for_type' => OrganizationInvoice::class, 'for_id' => $invoice->id, 'organization_id' => $organization->id,
        'amount' => 9900, 'currency' => 'GHS', 'status' => TransactionStatusEnum::success->value,
    ]);
    recxEarning($settlement, $counsellor, ['net_amount' => 9000, 'fee_amount' => 900, 'status' => CounsellorEarningStatusEnum::reversed->value]);
    recxRefund($settlement, RefundStatusEnum::success);

    $this->actingAs($owner);
    $row = recxPage($this, $organization)['retainerInvoices']['data'][0];

    expect($row['refunds'])->toHaveCount(1)
        ->and($row['refunds'][0])->toMatchArray(['amount' => 9900, 'status' => 'SUCCESS'])
        ->and($row['refundOutcome'])->toBe(['reversedAmount' => 9000, 'needsManualReview' => false])
        ->and($row['hasPdf'])->toBeTrue();
});

// -- Totals -------------------------------------------------------------------------------------------------------------

test('totals are per currency, across every page, counting only paid charges and settled invoices less refunds that went through', function () {
    [$organization, $owner] = recxOrganization();
    $therapy = recxTherapy(recxCounsellor('Dr. Totals'));
    foreach (range(1, 12) as $i) {
        recxCharge($organization, $therapy, ['amount' => 1000]);
    }
    recxCharge($organization, $therapy, ['amount' => 50000, 'status' => TransactionStatusEnum::failed->value]);
    recxCharge($organization, $therapy, ['amount' => 50000, 'status' => TransactionStatusEnum::pending->value]);
    $refunded = recxCharge($organization, $therapy, ['amount' => 3000]);
    recxRefund($refunded, RefundStatusEnum::success, 2000);
    recxRefund(recxCharge($organization, $therapy, ['amount' => 4000]), RefundStatusEnum::processing);
    recxCharge($organization, $therapy, ['amount' => 2500, 'currency' => 'USD']);

    $settled = recxSettled($organization, '2026-10-01', 7000);
    $settlement = Transaction::factory()->create(['for_type' => OrganizationInvoice::class, 'for_id' => $settled->id, 'organization_id' => $organization->id, 'amount' => 7000, 'currency' => 'GHS', 'status' => 'SUCCESS']);
    recxRefund($settlement, RefundStatusEnum::success, 1500);
    recxInvoice($organization, ['period_start' => '2026-11-01', 'period_end' => '2026-11-30', 'status' => OrganizationInvoiceStatusEnum::open->value], [['net_amount' => 5000, 'fee_amount' => 500]]);
    recxInvoice($organization, ['period_start' => '2026-09-01', 'period_end' => '2026-09-30', 'status' => OrganizationInvoiceStatusEnum::failed->value, 'amount' => 8000]);

    // Another organisation's money never counts.
    [$other] = recxOrganization();
    recxCharge($other, $therapy, ['amount' => 99999]);

    $this->actingAs($owner);
    $props = recxPage($this, $organization);

    expect($props['financedTransactions']['meta']['last_page'])->toBeGreaterThan(1)
        ->and($props['totals'])->toBe([
            ['currency' => 'GHS', 'payPerUse' => 12000 + 3000 + 4000, 'retainer' => 7000, 'refunded' => 2000 + 1500, 'net' => 19000 + 7000 - 3500],
            ['currency' => 'USD', 'payPerUse' => 2500, 'retainer' => 0, 'refunded' => 0, 'net' => 2500],
        ]);
});

test('totals follow the filters', function () {
    [$organization, $owner] = recxOrganization();
    $ama = recxCounsellor('Dr. Ama Totals');
    $kofi = recxCounsellor('Dr. Kofi Totals');
    recxCharge($organization, recxTherapy($ama), ['amount' => 1000, 'created_at' => '2026-10-05 10:00:00']);
    recxCharge($organization, recxTherapy($kofi), ['amount' => 2000, 'created_at' => '2026-10-06 10:00:00']);
    recxCharge($organization, recxTherapy($ama), ['amount' => 4000, 'created_at' => '2026-11-06 10:00:00']);

    $this->actingAs($owner);

    expect(recxPage($this, $organization, ['from' => '2026-10-01', 'to' => '2026-10-31'])['totals'][0]['payPerUse'])->toBe(3000)
        ->and(recxPage($this, $organization, ['counsellor' => $ama->id])['totals'][0]['payPerUse'])->toBe(5000)
        ->and(recxPage($this, $organization, ['status' => 'failed'])['totals'])->toBe([]);
});

// -- CSV ----------------------------------------------------------------------------------------------------------------

test('the charges CSV has exactly the page\'s columns and, row for row, the values the page shows', function () {
    [$organization, $owner] = recxOrganization();
    $counsellor = recxCounsellor('Dr. Csv Counsellor');
    $member = recxMember($organization, ['firstName' => 'Recxmembername', 'lastName' => 'Secretsurname', 'username' => 'recx_member_username']);
    $charge = recxCharge($organization, recxTherapy($counsellor, $member), ['user_id' => $member->id, 'amount' => 12000, 'created_at' => '2026-10-05 10:00:00']);
    recxEarning($charge, $counsellor, ['net_amount' => 10800, 'fee_amount' => 1200, 'status' => CounsellorEarningStatusEnum::reversed->value]);
    recxRefund($charge, RefundStatusEnum::success);
    recxCharge($organization, recxTherapy($counsellor), ['amount' => 5000, 'status' => TransactionStatusEnum::failed->value, 'created_at' => '2026-10-04 10:00:00']);

    $this->actingAs($owner);
    $pageRows = recxPage($this, $organization)['financedTransactions']['data'];
    $csv = recxCsv($this->get(recxCsvUrl($organization, 'charges'))
        ->assertOk()
        ->assertHeader('Content-Type', 'text/csv; charset=UTF-8')
        ->assertHeader('Cache-Control', 'no-store, private'));

    expect($csv[0])->toBe([
        'Date', 'Member', 'Engagement', 'Counsellor', 'Total charged', 'Counsellor share', 'Platform fee', 'Waived',
        'Refunds and reversals', 'Counsellor payout', 'Status', 'Currency',
    ])->and(array_map(fn (string $key) => __($key), array_values(OrganizationReconciliationCsv::CHARGE_COLUMNS)))->toBe($csv[0])
        ->and(count($csv) - 1)->toBe(count($pageRows));

    expect($csv[1])->toBe([
        '2026-10-05', 'Member', $pageRows[0]['subjectLabel'], 'Dr. Csv Counsellor', '120.00', '108.00', '12.00', '',
        'Refunded: GHS 120.00; Counsellor share reversed: GHS 108.00', 'Not paid out yet', 'Paid', 'GHS',
    ])->and($pageRows[0]['subjectLabel'])->toBe('Therapy with Dr. Csv Counsellor')
        ->and($pageRows[0]['memberLabel'])->toBe('Member')
        ->and($csv[2])->toBe(['2026-10-04', 'Member', 'Therapy with Dr. Csv Counsellor', 'Dr. Csv Counsellor', '50.00', '', '', '', '', 'Not paid out yet', 'Failed', 'GHS']);

    // Never the member, the therapy's or session's name, or the refund's reason -- nor the reference, which the page
    // doesn't show either.
    $body = implode("\n", array_map(fn ($row) => implode(',', $row), $csv));
    foreach (['Recxmembername', 'Secretsurname', 'recx_member_username', RECX_THERAPY_NAME, 'Recx private refund reason', $charge->reference] as $secret) {
        expect($body)->not->toContain($secret);
    }
});

test('the invoices CSV lists each invoice with the page\'s columns, then its sessions', function () {
    [$organization, $owner] = recxOrganization();
    $counsellor = recxCounsellor('Dr. Csv Invoice');
    $members = [recxMember($organization, ['firstName' => 'Recxlinemember']), recxMember($organization)];
    recxSettled($organization, '2026-10-01', 9900, [
        ['counsellor_id' => $counsellor->id, 'user_id' => $members[0]->id, 'net_amount' => 4000, 'fee_amount' => 400],
        ['counsellor_id' => $counsellor->id, 'user_id' => $members[1]->id, 'net_amount' => 5000, 'fee_amount' => 500],
    ]);

    $this->actingAs($owner);
    $csv = recxCsv($this->get(recxCsvUrl($organization, 'invoices'))->assertOk());

    expect($csv[0])->toBe(['Period', 'Members', 'Amount', 'Refunds and reversals', 'Status', 'Session', 'Counsellor', 'Net amount', 'Fee', 'Waived', 'Currency'])
        ->and($csv[1])->toBe(['2026-10-01 – 2026-10-31', 'Members', '99.00', '', 'Paid', '', '', '', '', '', 'GHS'])
        ->and($csv[2])->toBe(['2026-10-01 – 2026-10-31', 'Member', '', '', '', 'Session on 3 Mar 2026', 'Dr. Csv Invoice', '40.00', '4.00', '', 'GHS'])
        ->and($csv)->toHaveCount(4)
        ->and(implode("\n", array_map(fn ($row) => implode(',', $row), $csv)))->not->toContain('Recxlinemember')->not->toContain(RECX_SESSION_NAME);
});

test('the CSV follows the filters in force', function () {
    [$organization, $owner] = recxOrganization();
    $therapy = recxTherapy(recxCounsellor('Dr. Csv Filter'));
    recxCharge($organization, $therapy, ['status' => TransactionStatusEnum::success->value]);
    recxCharge($organization, $therapy, ['status' => TransactionStatusEnum::failed->value]);

    $this->actingAs($owner);
    $csv = recxCsv($this->get(recxCsvUrl($organization, 'charges', ['status' => 'failed']))->assertOk());

    expect($csv)->toHaveCount(2)->and($csv[1][10])->toBe('Failed');
});

test('a CSV cell that a spreadsheet would run as a formula is neutralised', function () {
    [$organization, $owner] = recxOrganization();
    $counsellor = recxCounsellor('=HYPERLINK("http://evil.example","click")');
    recxCharge($organization, recxTherapy($counsellor));

    $this->actingAs($owner);
    $csv = recxCsv($this->get(recxCsvUrl($organization, 'charges'))->assertOk());

    // Csv::cell's own cases are in tests/Unit/CsvTest.php.
    expect($csv[1][3])->toBe('\'=HYPERLINK("http://evil.example","click")');
});

test('both owners and plain admins of the organisation can export', function () {
    [$organization] = recxOrganization();
    $admin = User::factory()->create();
    $organization->admins()->attach($admin->id, ['role' => OrganizationAdminRoleEnum::admin->value]);

    $this->actingAs($admin)->get(recxCsvUrl($organization, 'charges'))->assertOk();
    $this->actingAs($admin)->get(recxCsvUrl($organization, 'invoices'))->assertOk();
});

test('the CSV is refused to another organisation\'s admin, a member, an outsider and a guest', function () {
    [$organization] = recxOrganization();
    [, $otherAdmin] = recxOrganization();
    recxCharge($organization, recxTherapy(recxCounsellor('Dr. Refused')));
    $member = recxMember($organization);

    foreach ([$otherAdmin, $member, User::factory()->create()] as $user) {
        $this->actingAs($user)->get(recxCsvUrl($organization, 'charges'))->assertForbidden();
        $this->actingAs($user)->get(recxCsvUrl($organization, 'invoices'))->assertForbidden();
    }

    // A missing organisation answers the same as one you don't administer (SCRUM-170).
    $this->actingAs($otherAdmin)->get(route('organizations.reconciliation.export', ['organizationId' => 999999, 'section' => 'charges']))->assertForbidden();

    auth()->logout();
    $this->get(recxCsvUrl($organization, 'charges'))->assertRedirect(route('login'));
});

test('a section that isn\'t one of the two lists is not a route', function () {
    [$organization, $owner] = recxOrganization();

    $this->actingAs($owner)->get('/organizations/'.$organization->id.'/reconciliation/export/members')->assertNotFound();
});

test('the CSV export is rate-limited', function () {
    [$organization, $owner] = recxOrganization();
    $this->actingAs($owner);

    foreach (range(1, 10) as $i) {
        $this->get(recxCsvUrl($organization, 'charges'))->assertOk();
    }

    $this->get(recxCsvUrl($organization, 'charges'))->assertTooManyRequests();
});

// -- Invoice PDF --------------------------------------------------------------------------------------------------------

test('a settled invoice has a PDF statement, marked as not a tax invoice, with the page\'s fields and no names', function () {
    [$organization, $owner] = recxOrganization();
    $organization->update(['name' => 'Recx Sponsor Org']);
    $counsellor = recxCounsellor('Dr. Pdf Counsellor');
    $member = recxMember($organization, ['firstName' => 'Recxpdfmember', 'lastName' => 'Pdfsurname', 'username' => 'recx_pdf_member']);
    $invoice = recxSettled($organization, '2026-10-01', 4400, [['counsellor_id' => $counsellor->id, 'user_id' => $member->id, 'net_amount' => 4000, 'fee_amount' => 400]]);
    $settlement = Transaction::factory()->create(['for_type' => OrganizationInvoice::class, 'for_id' => $invoice->id, 'organization_id' => $organization->id, 'amount' => 4400, 'currency' => 'GHS', 'status' => 'SUCCESS']);
    recxRefund($settlement, RefundStatusEnum::success, 4400);

    $this->actingAs($owner);
    $response = $this->get(route('organizations.reconciliation.invoice_pdf', ['organizationId' => $organization->id, 'invoiceId' => $invoice->id]));
    $response->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('Cache-Control', 'no-store, private');
    expect($response->headers->get('Content-Disposition'))->toContain('attachment; filename="talktherapy-retainer-statement-2026-10-01-to-2026-10-31.pdf"')
        ->and(substr($response->getContent(), 0, 5))->toBe('%PDF-');

    $html = recxPdfHtml($this, $organization, $invoice);

    expect($html)->toContain('It is not a tax invoice')
        ->toContain('2026-10-01 – 2026-10-31')
        ->toContain('Recx Sponsor Org')
        ->toContain('Session on 3 Mar 2026')
        ->toContain('Dr. Pdf Counsellor')
        ->toContain('GHS 44.00')
        ->toContain('Refunded: GHS 44.00')
        ->toContain('Member');
    foreach (['Recxpdfmember', 'Pdfsurname', 'recx_pdf_member', RECX_SESSION_NAME, 'Recx private refund reason', $settlement->reference] as $secret) {
        expect($html)->not->toContain($secret);
    }
});

test('only a settled invoice of this organisation has a PDF', function () {
    [$organization, $owner] = recxOrganization();
    [$other] = recxOrganization();
    $open = recxInvoice($organization, ['status' => OrganizationInvoiceStatusEnum::open->value]);
    $failed = recxInvoice($organization, ['period_start' => '2026-08-01', 'period_end' => '2026-08-31', 'status' => OrganizationInvoiceStatusEnum::failed->value]);
    $charging = recxInvoice($organization, ['period_start' => '2026-07-01', 'period_end' => '2026-07-31', 'status' => OrganizationInvoiceStatusEnum::pending->value]);
    $othersSettled = recxSettled($other, '2026-10-01', 1000);

    $this->actingAs($owner);

    foreach ([$open->id, $failed->id, $charging->id, $othersSettled->id, 999999] as $invoiceId) {
        $this->get(route('organizations.reconciliation.invoice_pdf', ['organizationId' => $organization->id, 'invoiceId' => $invoiceId]))->assertNotFound();
    }

    $rows = collect(recxPage($this, $organization)['retainerInvoices']['data']);
    expect($rows->pluck('hasPdf')->unique()->all())->toBe([false]);
});

test('the invoice PDF is refused to another organisation\'s admin and to a member', function () {
    [$organization] = recxOrganization();
    [$other, $otherAdmin] = recxOrganization();
    $invoice = recxSettled($organization, '2026-10-01', 1000);
    $member = recxMember($organization);

    foreach ([$otherAdmin, $member] as $user) {
        $this->actingAs($user)->get(route('organizations.reconciliation.invoice_pdf', ['organizationId' => $organization->id, 'invoiceId' => $invoice->id]))->assertForbidden();
    }

    // Through their own organisation's route, someone else's invoice is simply not there.
    $this->actingAs($otherAdmin)->get(route('organizations.reconciliation.invoice_pdf', ['organizationId' => $other->id, 'invoiceId' => $invoice->id]))->assertNotFound();
});

test('the invoice PDF is rate-limited', function () {
    [$organization, $owner] = recxOrganization();
    $invoice = recxSettled($organization, '2026-10-01', 1000);
    $this->actingAs($owner);
    $url = route('organizations.reconciliation.invoice_pdf', ['organizationId' => $organization->id, 'invoiceId' => $invoice->id]);

    foreach (range(1, 10) as $i) {
        $this->get($url)->assertOk();
    }

    $this->get($url)->assertTooManyRequests();
});

// -- Members and names --------------------------------------------------------------------------------------------------

test('the page never names a member, a therapy or a session, nor counts an invoice\'s members', function () {
    [$organization, $owner] = recxOrganization();
    $counsellor = recxCounsellor('Dr. Names');
    $member = recxMember($organization, ['firstName' => 'Recxpagemember', 'lastName' => 'Pagesurname', 'username' => 'recx_page_member']);
    recxCharge($organization, recxTherapy($counsellor, $member), ['user_id' => $member->id]);
    recxSettled($organization, '2026-10-01', 3000, [
        ['counsellor_id' => $counsellor->id, 'user_id' => $member->id],
        ['counsellor_id' => $counsellor->id, 'user_id' => $member->id],
        ['counsellor_id' => $counsellor->id, 'user_id' => recxMember($organization)->id],
    ]);

    $this->actingAs($owner);
    $props = recxPage($this, $organization);

    expect($props['financedTransactions']['data'][0]['memberLabel'])->toBe('Member')
        ->and($props['retainerInvoices']['data'][0]['memberLabel'])->toBe('Members')
        ->and($props['retainerInvoices']['data'][0]['lines'][0]['memberLabel'])->toBe('Member');

    $json = json_encode([$props['financedTransactions'], $props['retainerInvoices'], $props['totals'], $props['counsellors']]);
    foreach (['Recxpagemember', 'Pagesurname', 'recx_page_member', RECX_THERAPY_NAME, RECX_SESSION_NAME, 'Recx private refund reason'] as $secret) {
        expect($json)->not->toContain($secret);
    }
});

test('the page itself is still refused to another organisation\'s admin and to a member', function () {
    [$organization] = recxOrganization();
    [, $otherAdmin] = recxOrganization();
    $member = recxMember($organization);

    foreach ([$otherAdmin, $member] as $user) {
        $this->actingAs($user)->get(route('organizations.reconciliation', ['organizationId' => $organization->id, 'status' => 'paid']))->assertRedirect(route('home'));
        $this->actingAs($user)->getJson(route('organizations.reconciliation.transactions', ['organizationId' => $organization->id, 'status' => 'paid']))->assertForbidden();
    }
});

// -- Demo data ----------------------------------------------------------------------------------------------------------

test('the demo seeder gives the reconciliation page something in every state, and never a private name', function () {
    $this->seed(OrganizationReconciliationDemoSeeder::class);
    $owner = User::where('username', 'org_recon_demo_owner')->firstOrFail();
    $organization = Organization::where('name', OrganizationReconciliationDemoSeeder::ORGANIZATION_NAME)->firstOrFail();

    $this->actingAs($owner);
    $props = recxPage($this, $organization);

    expect($props['financedTransactions']['meta']['total'])->toBe(13)
        ->and(collect($props['totals'])->pluck('currency')->all())->toBe(['GHS', 'USD'])
        ->and($props['counsellors'])->toHaveCount(2)
        ->and(collect($props['retainerInvoices']['data'])->where('hasPdf', true))->toHaveCount(2);

    $outcomes = collect(recxAllCharges($this, $organization))->pluck('refundOutcome')->filter();
    expect($outcomes->pluck('needsManualReview')->all())->toContain(true)->toContain(false);

    // SCRUM-535: org_recon_demo_member_two consented -- named on their rows, except their anonymous therapy's charge.
    $charges = collect(recxAllCharges($this, $organization));
    $memberTwo = User::where('username', 'org_recon_demo_member_two')->firstOrFail();
    $anonymousCharge = Transaction::query()->where('user_id', $memberTwo->id)->where('for_type', Therapy::class)
        ->whereIn('for_id', Therapy::query()->where('name', OrganizationReconciliationDemoSeeder::ANONYMOUS_THERAPY_NAME)->select('id'))->sole();
    expect($charges->pluck('memberLabel')->unique()->sort()->values()->all())->toBe(['Member', 'Recon Member2'])
        ->and($charges->firstWhere('id', $anonymousCharge->id)['memberLabel'])->toBe('Member');

    // Run again: nothing more is added.
    $this->seed(OrganizationReconciliationDemoSeeder::class);
    expect(Transaction::query()->where('organization_id', $organization->id)->where('for_type', '!=', OrganizationInvoice::class)->count())->toBe(13);

    $csv = $this->get(recxCsvUrl($organization, 'charges'))->assertOk()->getContent()
        .$this->get(recxCsvUrl($organization, 'invoices'))->assertOk()->getContent();
    expect($csv)->toContain('Recon Member2');
    foreach ([OrganizationReconciliationDemoSeeder::THERAPY_NAME, OrganizationReconciliationDemoSeeder::SESSION_NAME, OrganizationReconciliationDemoSeeder::ANONYMOUS_THERAPY_NAME, 'Recon Member1', 'Recon Member3', 'org_recon_demo_member'] as $secret) {
        expect($csv)->not->toContain($secret)->and(json_encode($props))->not->toContain($secret);
    }

    // A fresh session per account: the session remembers the previous one's password hash (AuthenticateSession).
    foreach (['org_recon_demo_member', 'org_recon_demo_other_owner'] as $username) {
        $this->flushSession();
        $this->actingAs(User::where('username', $username)->firstOrFail())->get(recxCsvUrl($organization, 'charges'))->assertForbidden();
    }
});

function recxAllCharges($test, Organization $organization): array
{
    $url = fn (int $page) => route('organizations.reconciliation.transactions', ['organizationId' => $organization->id, 'page' => $page]);

    return array_merge($test->getJson($url(1))->json('data'), $test->getJson($url(2))->json('data'));
}

// -- Review follow-ups ----------------------------------------------------------------------------------------------------

test('a share put back to pending by a failed payout after a refund went through still needs follow-up', function () {
    [$organization, $owner] = recxOrganization();
    $counsellor = recxCounsellor('Dr. Failed Payout');
    $charge = recxCharge($organization, recxTherapy($counsellor));
    // Claimed by a payout (so not reversed) when the refund was reconciled; the payout then failed, back to PENDING.
    recxEarning($charge, $counsellor, ['status' => CounsellorEarningStatusEnum::pending->value]);
    recxRefund($charge, RefundStatusEnum::success);

    $this->actingAs($owner);
    $row = recxPage($this, $organization)['financedTransactions']['data'][0];

    expect($row['refundOutcome'])->toBe(['reversedAmount' => null, 'needsManualReview' => true]);
    expect(recxCsv($this->get(recxCsvUrl($organization, 'charges')))[1][8])
        ->toBe("Refunded: GHS 100.00; A counsellor's share could not be reversed automatically");
});

test('a refund counts with its charge\'s date in the totals, not its own', function () {
    [$organization, $owner] = recxOrganization();
    $charge = recxCharge($organization, recxTherapy(recxCounsellor('Dr. Refund Date')), ['amount' => 5000, 'created_at' => '2026-10-20 10:00:00']);
    $refund = recxRefund($charge, RefundStatusEnum::success, 2000);
    $refund->forceFill(['created_at' => '2026-11-03 10:00:00'])->saveQuietly();

    $this->actingAs($owner);

    expect(recxPage($this, $organization, ['from' => '2026-10-01', 'to' => '2026-10-31'])['totals'])
        ->toBe([['currency' => 'GHS', 'payPerUse' => 5000, 'retainer' => 0, 'refunded' => 2000, 'net' => 3000]])
        ->and(recxPage($this, $organization, ['from' => '2026-11-01', 'to' => '2026-11-30'])['totals'])->toBe([]);
});

test('a refund on a charge that wasn\'t paid never reduces the totals', function () {
    [$organization, $owner] = recxOrganization();
    $therapy = recxTherapy(recxCounsellor('Dr. Odd Refund'));
    recxCharge($organization, $therapy, ['amount' => 5000]);
    recxRefund(recxCharge($organization, $therapy, ['amount' => 3000, 'status' => TransactionStatusEnum::failed->value]), RefundStatusEnum::success);

    $this->actingAs($owner);

    expect(recxPage($this, $organization)['totals'][0])->toMatchArray(['payPerUse' => 5000, 'refunded' => 0, 'net' => 5000]);
});

test('the JSON lists are never cached, errors included', function () {
    [$organization, $owner] = recxOrganization();
    [, $otherAdmin] = recxOrganization();
    $noStore = fn (TestResponse $response) => expect($response->headers->get('Cache-Control'))->toContain('no-store')->toContain('private');

    foreach (['transactions', 'invoices'] as $list) {
        $url = fn (array $query = []) => route("organizations.reconciliation.{$list}", ['organizationId' => $organization->id, ...$query]);

        $noStore($this->actingAs($owner)->getJson($url())->assertOk());
        $noStore($this->actingAs($owner)->getJson($url(['status' => 'nonsense']))->assertUnprocessable());
        $noStore($this->actingAs($otherAdmin)->getJson($url())->assertForbidden());
    }
});

test('another organisation\'s admin, a member and an outsider get 403 from the JSON lists, with filters too', function () {
    [$organization] = recxOrganization();
    [, $otherAdmin] = recxOrganization();
    $ama = recxCounsellor('Dr. Ama Json');
    recxCharge($organization, recxTherapy($ama));
    $member = recxMember($organization);
    $query = ['from' => '2026-01-01', 'to' => '2026-12-31', 'status' => 'paid', 'counsellor' => $ama->id];

    foreach ([$otherAdmin, $member, User::factory()->create()] as $user) {
        foreach (['transactions', 'invoices'] as $list) {
            $this->actingAs($user)
                ->getJson(route("organizations.reconciliation.{$list}", ['organizationId' => $organization->id, ...$query]))
                ->assertForbidden()
                ->assertJsonMissing(['counsellorName' => 'Dr. Ama Json']);
        }
    }
});

test('filtering by a counsellor the organisation has no rows with lists nothing, and names them nowhere', function () {
    [$organization, $owner] = recxOrganization();
    recxCharge($organization, recxTherapy(recxCounsellor('Dr. Ours')));
    recxSettled($organization, '2026-10-01', 1000, [['counsellor_id' => recxCounsellor('Dr. Ours Too')->id]]);
    [$other] = recxOrganization();
    $stranger = recxCounsellor('Dr. Stranger Elsewhere');
    recxCharge($other, recxTherapy($stranger));

    $this->actingAs($owner);
    $props = recxPage($this, $organization, ['counsellor' => $stranger->id]);

    expect($props['financedTransactions']['data'])->toBe([])
        ->and($props['retainerInvoices']['data'])->toBe([])
        ->and($props['totals'])->toBe([])
        ->and(json_encode($props))->not->toContain('Dr. Stranger Elsewhere');

    foreach (['charges', 'invoices'] as $section) {
        $csv = recxCsv($this->get(recxCsvUrl($organization, $section, ['counsellor' => $stranger->id]))->assertOk());
        expect($csv)->toHaveCount(1)
            ->and(implode(',', $csv[0]))->not->toContain('Stranger');
    }
});

test('every counsellor offered as a filter filters to at least one row', function () {
    [$organization, $owner] = recxOrganization();
    $direct = recxCounsellor('Dr. Direct');
    recxCharge($organization, recxTherapy($direct));
    $viaSession = recxCounsellor('Dr. Via Session');
    $session = Session::factory()->create();
    $session->for()->associate(recxTherapy($viaSession))->save();
    recxCharge($organization, $session);
    $viaEarning = recxCounsellor('Dr. Via Earning');
    recxEarning(recxCharge($organization, GroupTherapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => User::factory()])), $viaEarning);
    $viaLine = recxCounsellor('Dr. Via Line');
    recxSettled($organization, '2026-10-01', 1000, [['counsellor_id' => $viaLine->id]]);

    $this->actingAs($owner);
    $options = recxPage($this, $organization)['counsellors'];

    expect(collect($options)->pluck('name')->sort()->values()->all())->toBe(['Dr. Direct', 'Dr. Via Earning', 'Dr. Via Line', 'Dr. Via Session']);

    foreach ($options as $option) {
        $props = recxPage($this, $organization, ['counsellor' => $option['id']]);
        expect(count($props['financedTransactions']['data']) + count($props['retainerInvoices']['data']))->toBeGreaterThan(0, $option['name']);
    }
});

test('an open invoice\'s CSV amount is what has accrued, marked as the page marks it', function () {
    [$organization, $owner] = recxOrganization();
    recxInvoice($organization, ['period_start' => '2026-12-01', 'period_end' => '2026-12-31', 'status' => OrganizationInvoiceStatusEnum::open->value], [
        ['net_amount' => 4000, 'fee_amount' => 500],
    ]);

    $this->actingAs($owner);

    expect(recxCsv($this->get(recxCsvUrl($organization, 'invoices')))[1][2])->toBe('45.00 (so far)');
});

test('a CSV with more rows than the limit is refused -- an invoice\'s listed lines count as rows', function () {
    [$organization, $owner] = recxOrganization();
    $therapy = recxTherapy(recxCounsellor('Dr. Many'));
    recxCharge($organization, $therapy);
    recxCharge($organization, $therapy);
    $ama = recxCounsellor('Dr. Ama Rows');
    $kofi = recxCounsellor('Dr. Kofi Rows');
    recxSettled($organization, '2026-10-01', 1000, [['counsellor_id' => $ama->id], ['counsellor_id' => $kofi->id]]);
    config(['limits.reconciliation_csv_max_rows' => 2]);
    $page = route('organizations.reconciliation', ['organizationId' => $organization->id]);

    $this->actingAs($owner);

    // Two charges: exactly the limit.
    $this->get(recxCsvUrl($organization, 'charges'))->assertOk();
    recxCharge($organization, $therapy);
    $this->from($page)->get(recxCsvUrl($organization, 'charges'))
        ->assertRedirect($page)
        ->assertSessionHasErrors(['export' => 'That is more than 2 rows for one CSV. Please choose a shorter date range.']);

    // One invoice and two lines is three rows; filtered to one counsellor, two.
    $this->from($page)->get(recxCsvUrl($organization, 'invoices'))->assertRedirect($page)->assertSessionHasErrors('export');
    $this->get(recxCsvUrl($organization, 'invoices', ['counsellor' => $ama->id]))->assertOk();
});

test('an invoice too large for one PDF is refused, by lines before loading and by characters after', function () {
    [$organization, $owner] = recxOrganization();
    $counsellor = recxCounsellor('Dr. Large Pdf');
    $invoice = recxSettled($organization, '2026-10-01', 3000, [['counsellor_id' => $counsellor->id], ['counsellor_id' => $counsellor->id]]);
    $page = route('organizations.reconciliation', ['organizationId' => $organization->id]);
    $url = route('organizations.reconciliation.invoice_pdf', ['organizationId' => $organization->id, 'invoiceId' => $invoice->id]);
    $this->actingAs($owner);

    config(['limits.invoice_pdf_max_lines' => 1]);
    $this->from($page)->get($url)->assertRedirect($page)
        ->assertSessionHasErrors(['export' => 'This invoice is too large for one PDF. Please contact us for a statement.']);

    config(['limits.invoice_pdf_max_lines' => 2, 'limits.invoice_pdf_max_characters' => 10]);
    $this->from($page)->get($url)->assertRedirect($page)->assertSessionHasErrors('export');

    config(['limits.invoice_pdf_max_characters' => 150000]);
    $this->get($url)->assertOk();
});
