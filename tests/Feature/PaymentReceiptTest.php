<?php

use App\Enums\AdministratorTypeEnum;
use App\Enums\RefundStatusEnum;
use App\Enums\TransactionStatusEnum;
use App\Models\Administrator;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\Guardianship;
use App\Models\Organization;
use App\Models\Refund;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Facades\View;
use Inertia\Testing\AssertableInertia;

// SCRUM-531 (P3): a client's PDF receipt for one of their own successful payments (/payments/{transaction}/receipt).
// Who gets one is GetPaymentReceiptAction's: only the payer, only a successful payment they made themselves, and every
// refusal is the same 404. The PDF's own text is checked on the HTML dompdf is given (its streams are compressed),
// captured from the real request by a view composer.

const PRCPT_THERAPY_NAME = 'prcpt-PRIVATE therapy name about my panic attacks';

const PRCPT_SESSION_NAME = 'prcpt-PRIVATE session name';

function prcpt_client(array $attributes = []): User
{
    return User::factory()->adult()->create(['firstName' => 'Kofi', 'lastName' => 'Receiptholder', ...$attributes]);
}

function prcpt_therapy(User $client, bool $anonymous = false): Therapy
{
    $counsellor = Counsellor::factory()->create([
        'user_id' => User::factory()->adult()->create(['firstName' => 'Efua', 'lastName' => 'Counselloruser', 'username' => 'prcpt_counsellor_'.uniqid()]),
        'name' => 'Ama Receiptcounsellor',
    ]);

    return Therapy::factory()->create([
        'addedby_type' => User::class,
        'addedby_id' => $client->id,
        'counsellor_id' => $counsellor->id,
        'name' => PRCPT_THERAPY_NAME,
        'background_story' => 'prcpt-PRIVATE story',
        'anonymous' => $anonymous,
    ]);
}

function prcpt_pay(User $payer, Therapy|Session|GroupTherapy $for, array $overrides = []): Transaction
{
    return Transaction::factory()->create([
        'for_type' => $for::class,
        'for_id' => $for->id,
        'user_id' => $payer->id,
        'reference' => 'prcpt_ref_'.uniqid(),
        'amount' => 5000,
        'currency' => 'GHS',
        'status' => TransactionStatusEnum::success->value,
        ...$overrides,
    ]);
}

// Downloads the receipt as $viewer and returns the HTML the PDF was made from.
function prcpt_html($test, User $viewer, Transaction $transaction): string
{
    $data = null;
    View::composer('pdf.receipt', function ($view) use (&$data) {
        $data = $view->getData();
    });

    $test->actingAs($viewer)->get(route('payments.receipt', $transaction->id))->assertOk();

    expect($data)->not->toBeNull();

    return view('pdf.receipt', collect($data)->except(['__env', 'app', 'errors'])->all())->render();
}

test('a guest is sent to sign in', function () {
    $client = prcpt_client();
    $transaction = prcpt_pay($client, prcpt_therapy($client));

    $this->get(route('payments.receipt', $transaction->id))->assertRedirect(route('login'));
});

test('the payer downloads a PDF receipt of their own successful payment, never cached', function () {
    $client = prcpt_client();
    $transaction = prcpt_pay($client, prcpt_therapy($client));

    $response = $this->actingAs($client)->get(route('payments.receipt', $transaction->id))
        ->assertOk()
        ->assertDownload('talktherapy-receipt-'.$transaction->reference.'.pdf');

    expect($response->headers->get('Content-Type'))->toBe('application/pdf')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and(substr($response->getContent(), 0, 5))->toBe('%PDF-');
});

test('the receipt shows the reference, date, amount, currency and a label that never names the counsellor, and says it is not a tax invoice', function () {
    $client = prcpt_client();
    $transaction = prcpt_pay($client, prcpt_therapy($client), ['amount' => 12345, 'created_at' => '2026-11-03 10:00:00']);

    $html = prcpt_html($this, $client, $transaction);

    expect($html)->toContain($transaction->reference)
        ->toContain('3 November 2026')
        ->toContain('GHS 123.45')
        ->toContain('<th>Paid for</th><td>Therapy</td>')
        ->not->toContain('Receiptcounsellor')
        ->not->toContain('Counselloruser')
        ->toContain('Kofi')
        ->toContain('Payment receipt')
        ->toContain('It is not a tax invoice.')
        ->not->toContain(PRCPT_THERAPY_NAME)
        ->not->toContain('prcpt-PRIVATE');
});

test('a session\'s or a group\'s receipt never shows the session, therapy or group name, nor the counsellor', function () {
    $client = prcpt_client();
    $therapy = prcpt_therapy($client);
    $session = Session::factory()->create(['for_type' => Therapy::class, 'for_id' => $therapy->id, 'name' => PRCPT_SESSION_NAME]);
    $group = GroupTherapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $client->id, 'name' => 'prcpt-PRIVATE group name']);

    $sessionHtml = prcpt_html($this, $client, prcpt_pay($client, $session));
    $groupHtml = prcpt_html($this, $client, prcpt_pay($client, $group));

    expect($sessionHtml)->toContain('<th>Paid for</th><td>Therapy</td>')->not->toContain('Receiptcounsellor')->not->toContain('prcpt-PRIVATE')
        ->and($groupHtml)->toContain('Group therapy (started')->not->toContain('Receiptcounsellor')->not->toContain('prcpt-PRIVATE');
});

test('an anonymous therapy\'s receipt names no one but the account holder', function () {
    $client = prcpt_client();
    $therapy = prcpt_therapy($client, anonymous: true);
    $counsellorUser = $therapy->counsellor->user;
    $session = Session::factory()->create(['for_type' => Therapy::class, 'for_id' => $therapy->id, 'name' => PRCPT_SESSION_NAME]);

    foreach ([prcpt_pay($client, $therapy), prcpt_pay($client, $session)] as $transaction) {
        $html = prcpt_html($this, $client, $transaction);

        expect($html)->toContain('Kofi Receiptholder')
            ->not->toContain('Ama Receiptcounsellor')
            ->not->toContain('Receiptcounsellor')
            ->not->toContain('Counselloruser')
            ->not->toContain($counsellorUser->username)
            ->not->toContain('prcpt-PRIVATE');
    }
});

test('a refunded payment\'s receipt shows the refund, the total refunded and what was kept -- never the refund reason', function () {
    $client = prcpt_client();
    $transaction = prcpt_pay($client, prcpt_therapy($client), ['amount' => 5000]);
    Refund::factory()->create([
        'transaction_id' => $transaction->id, 'requested_by_id' => $client->id, 'amount' => 5000, 'currency' => 'GHS',
        'status' => RefundStatusEnum::success->value, 'reason' => 'prcpt-PRIVATE refund reason',
    ]);

    $html = prcpt_html($this, $client, $transaction);

    expect($html)->toContain('Refunds')
        ->toContain('Refunded')
        ->toContain('Total refunded')
        ->toContain('GHS 0.00')
        ->not->toContain('prcpt-PRIVATE');
});

test('a refund still in progress is listed, but not counted as refunded', function () {
    $client = prcpt_client();
    $transaction = prcpt_pay($client, prcpt_therapy($client), ['amount' => 6000]);
    Refund::factory()->create([
        'transaction_id' => $transaction->id, 'requested_by_id' => $client->id, 'amount' => 6000, 'currency' => 'GHS',
        'status' => RefundStatusEnum::processing->value,
    ]);

    $html = prcpt_html($this, $client, $transaction);

    // The refund's own row (status, amount), not "Amount paid", which is GHS 60.00 too.
    expect($html)->toMatch('#<th>Refund in progress</th><td>GHS 60\.00 \(#')->not->toContain('Total refunded');
});

test('only refunds that went through count: listed with their statuses, totalled, and what was kept', function () {
    $client = prcpt_client();
    $transaction = prcpt_pay($client, prcpt_therapy($client), ['amount' => 5000]);
    foreach ([[RefundStatusEnum::success, 2000], [RefundStatusEnum::failed, 1000], [RefundStatusEnum::processing, 500]] as [$status, $amount]) {
        Refund::factory()->create([
            'transaction_id' => $transaction->id, 'requested_by_id' => $client->id, 'amount' => $amount, 'currency' => 'GHS',
            'status' => $status->value,
        ]);
    }

    $html = prcpt_html($this, $client, $transaction);

    expect($html)->toMatch('#<th>Refunded</th><td>GHS 20\.00 \(#')
        ->toMatch('#<th>Refund failed</th><td>GHS 10\.00 \(#')
        ->toMatch('#<th>Refund in progress</th><td>GHS 5\.00 \(#')
        ->toMatch('#<th>Total refunded</th><td>GHS 20\.00</td>#')
        ->toMatch('#<th>Amount paid after refunds</th><td class="amount">GHS 30\.00</td>#');
});

test('what was kept never goes below zero, even if refunds add up to more than the payment', function () {
    $client = prcpt_client();
    $transaction = prcpt_pay($client, prcpt_therapy($client), ['amount' => 5000]);
    foreach ([4000, 3000] as $amount) {
        Refund::factory()->create([
            'transaction_id' => $transaction->id, 'requested_by_id' => $client->id, 'amount' => $amount, 'currency' => 'GHS',
            'status' => RefundStatusEnum::success->value,
        ]);
    }

    $html = prcpt_html($this, $client, $transaction);

    expect($html)->toMatch('#<th>Total refunded</th><td>GHS 70\.00</td>#')
        ->toMatch('#<th>Amount paid after refunds</th><td class="amount">GHS 0\.00</td>#');
});

test('a refund that went through is dated when it completed, any other when it was approved', function () {
    $client = prcpt_client();
    $transaction = prcpt_pay($client, prcpt_therapy($client), ['amount' => 5000]);
    $done = Refund::factory()->create([
        'transaction_id' => $transaction->id, 'requested_by_id' => $client->id, 'amount' => 1000, 'currency' => 'GHS',
        'status' => RefundStatusEnum::success->value,
    ]);
    $done->forceFill(['created_at' => '2026-10-01 09:00:00', 'updated_at' => '2026-10-06 09:00:00'])->saveQuietly();
    $pending = Refund::factory()->create([
        'transaction_id' => $transaction->id, 'requested_by_id' => $client->id, 'amount' => 500, 'currency' => 'GHS',
        'status' => RefundStatusEnum::pending->value,
    ]);
    $pending->forceFill(['created_at' => '2026-10-02 09:00:00', 'updated_at' => '2026-10-09 09:00:00'])->saveQuietly();

    $html = prcpt_html($this, $client, $transaction);

    expect($html)->toContain('GHS 10.00 (6 October 2026)')->toContain('GHS 5.00 (2 October 2026)');
});

test('a payment that did not succeed has no receipt', function (TransactionStatusEnum $status) {
    $client = prcpt_client();
    $transaction = prcpt_pay($client, prcpt_therapy($client), ['status' => $status->value]);

    $this->actingAs($client)->get(route('payments.receipt', $transaction->id))->assertNotFound();
})->with([
    'failed' => [TransactionStatusEnum::failed],
    'pending' => [TransactionStatusEnum::pending],
    'abandoned' => [TransactionStatusEnum::abandoned],
]);

test('a payment an organisation made, or one that was not for a therapy, session or group, has no receipt', function () {
    $client = prcpt_client();
    $organization = Organization::factory()->create(['is_consumer' => true, 'verified_at' => now()]);
    $orgPaid = prcpt_pay($client, prcpt_therapy($client), ['organization_id' => $organization->id]);
    $orgCharge = Transaction::factory()->create([
        'for_type' => Organization::class, 'for_id' => $organization->id, 'user_id' => $client->id,
        'status' => TransactionStatusEnum::success->value,
    ]);

    $this->actingAs($client)->get(route('payments.receipt', $orgPaid->id))->assertNotFound();
    $this->actingAs($client)->get(route('payments.receipt', $orgCharge->id))->assertNotFound();
});

test('no one but the payer gets the receipt -- another client, a guardian, the counsellor, an administrator -- all a 404 like a missing id', function () {
    $ward = User::factory()->create(['firstName' => 'Kofi', 'lastName' => 'Receiptholder', 'dob' => now()->subYears(15)->toDateString()]);
    $therapy = prcpt_therapy($ward);
    $transaction = prcpt_pay($ward, $therapy);
    $guardian = User::factory()->adult()->create();
    Guardianship::query()->create(['guardian_id' => $guardian->id, 'ward_id' => $ward->id]);
    $super = User::factory()->adult()->has(Administrator::factory()->state(['type' => AdministratorTypeEnum::super->value]))->create();

    foreach ([prcpt_client(), $guardian, $therapy->counsellor->user, $super] as $other) {
        $this->actingAs($other)->get(route('payments.receipt', $transaction->id))->assertNotFound();
    }

    $this->actingAs($ward)->get(route('payments.receipt', $transaction->id + 1000))->assertNotFound();
    $this->actingAs($ward)->get(route('payments.receipt', $transaction->id))->assertOk();
    $this->actingAs($ward)->get('/payments/abc/receipt')->assertNotFound();
});

test('receipt downloads are rate-limited', function () {
    $client = prcpt_client();
    $transaction = prcpt_pay($client, prcpt_therapy($client));

    // Misses count too, so probing ids is slowed as much as downloading.
    foreach (range(1, 10) as $_) {
        $this->actingAs($client)->get(route('payments.receipt', $transaction->id + 1000))->assertNotFound();
    }

    $this->actingAs($client)->get(route('payments.receipt', $transaction->id))->assertTooManyRequests();
});

test('"Your payments" marks which rows have a receipt', function () {
    $client = prcpt_client();
    $therapy = prcpt_therapy($client);
    $organization = Organization::factory()->create(['is_consumer' => true, 'verified_at' => now()]);
    $paid = prcpt_pay($client, $therapy, ['created_at' => now()->subDays(3)]);
    $failed = prcpt_pay($client, $therapy, ['status' => TransactionStatusEnum::failed->value, 'created_at' => now()->subDays(2)]);
    $orgPaid = prcpt_pay($client, $therapy, ['organization_id' => $organization->id, 'created_at' => now()->subDay()]);

    $this->actingAs($client)->get(route('payments'))->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('payments.data.0.id', $orgPaid->id)
            ->where('payments.data.0.receiptAvailable', false)
            ->where('payments.data.1.id', $failed->id)
            ->where('payments.data.1.receiptAvailable', false)
            ->where('payments.data.2.id', $paid->id)
            ->where('payments.data.2.receiptAvailable', true));
});

test('only "Your payments" says which rows have a receipt -- not a guardian\'s view of a ward', function () {
    $ward = User::factory()->create(['dob' => now()->subYears(15)->toDateString()]);
    prcpt_pay($ward, prcpt_therapy($ward));
    $guardian = User::factory()->adult()->create();
    Guardianship::query()->create(['guardian_id' => $guardian->id, 'ward_id' => $ward->id]);

    $this->actingAs($guardian)->get(route('guardian.wards.payments', $ward->id))->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('payments.data', 1)
            ->missing('payments.data.0.receiptAvailable'));
});

test('the receipt template escapes what it is given', function () {
    $html = view('pdf.receipt', [
        'holder' => '<script>alert(1)</script>', 'reference' => '<b>ref</b>', 'paidOn' => '1 January 2026',
        'issuedOn' => '2 January 2026', 'subjectLabel' => 'Therapy with <img src=x>', 'amount' => 'GHS 1.00',
        'currency' => 'GHS', 'refunds' => [], 'refunded' => null, 'net' => null,
    ])->render();

    expect($html)->not->toContain('<script>')->not->toContain('<img')->not->toContain('<b>ref')
        ->toContain('&lt;script&gt;');
});
