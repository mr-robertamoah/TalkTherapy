<?php

use App\Actions\Organization\GetOrganizationFinancedTransactionsAction;
use App\Actions\PaymentHistory\GetCounsellorEarningHistoryAction;
use App\Actions\PaymentHistory\GetUserTransactionHistoryAction;
use App\DTOs\OrganizationDTO;
use App\DTOs\PaymentHistoryDTO;
use App\Enums\CounsellorEarningStatusEnum;
use App\Enums\CounsellorPayoutStatusEnum;
use App\Enums\OrganizationAdminRoleEnum;
use App\Enums\RefundStatusEnum;
use App\Enums\TransactionStatusEnum;
use App\Exceptions\OrganizationException;
use App\Exceptions\PaymentHistoryException;
use App\Http\Resources\OrganizationFinancedTransactionResource;
use App\Http\Resources\PaymentHistoryRowResource;
use App\Models\Counsellor;
use App\Models\CounsellorEarning;
use App\Models\CounsellorPayout;
use App\Models\GroupTherapy;
use App\Models\Guardianship;
use App\Models\Organization;
use App\Models\OrganizationInvoice;
use App\Models\OrganizationInvoiceLine;
use App\Models\Refund;
use App\Models\Report;
use App\Models\Session;
use App\Models\Suspension;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

// SCRUM-529: the shared payment-history read layer -- one view per role (client, guardian, counsellor, organisation),
// each limited to the viewer's own rows, with the same filters and row shape, no client free text, and no N+1.

const PHIST_THERAPY_NAME = 'My secret panic attacks';
const PHIST_SESSION_NAME = 'Talking about my divorce';
const PHIST_GROUP_NAME = 'Grief circle for my late brother';

function phist_counsellor(string $name = 'Jane Counsellor'): Counsellor
{
    return Counsellor::factory()->create(['user_id' => User::factory(), 'name' => $name]);
}

function phist_therapy(User $client, Counsellor $counsellor): Therapy
{
    return Therapy::factory()->create([
        'addedby_type' => User::class,
        'addedby_id' => $client->id,
        'counsellor_id' => $counsellor->id,
        'name' => PHIST_THERAPY_NAME,
        'anonymous' => true,
    ]);
}

function phist_payment(User $payer, Therapy|Session|GroupTherapy $for, array $overrides = []): Transaction
{
    return Transaction::factory()->create(array_merge([
        'for_type' => $for::class,
        'for_id' => $for->id,
        'user_id' => $payer->id,
        'amount' => 5000,
        'currency' => 'GHS',
        'status' => TransactionStatusEnum::success->value,
    ], $overrides));
}

function phist_dto(array $data): PaymentHistoryDTO
{
    return PaymentHistoryDTO::new()->fromArray($data);
}

function phist_rows(LengthAwarePaginator $paginator, string $resource = PaymentHistoryRowResource::class): array
{
    return $resource::collection($paginator)->response()->getData(true)['data'];
}

function phist_orgAdmin(): array
{
    $organization = Organization::factory()->create(['is_consumer' => true, 'verified_at' => now()]);
    $admin = User::factory()->create();
    $organization->admins()->attach($admin->id, ['role' => OrganizationAdminRoleEnum::owner->value]);

    return [$organization, $admin];
}

function phist_guardianOf(User $ward): User
{
    $guardian = User::factory()->adult()->create();
    Guardianship::query()->create(['guardian_id' => $guardian->id, 'ward_id' => $ward->id]);

    return $guardian;
}

// Lazy loading is refused while counting, so a relation the row reads but the action didn't load fails loudly.
function phist_countQueries(callable $run): int
{
    Model::preventLazyLoading();
    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        $run();

        return count(DB::getQueryLog());
    } finally {
        DB::disableQueryLog();
        Model::preventLazyLoading(false);
    }
}

// Refused with exactly this exception and HTTP code -- not just any failure.
function phist_expectRefused(callable $run, string $exception, int $code): void
{
    try {
        $run();
    } catch (Throwable $thrown) {
        expect($thrown)->toBeInstanceOf($exception);
        expect($thrown->getCode())->toBe($code);

        return;
    }

    expect(false)->toBeTrue("Expected {$exception} ({$code}), nothing was thrown.");
}

// Every integer anywhere in a row, so a test can say an amount appears nowhere in it.
function phist_integersIn(array $row): array
{
    $integers = [];
    array_walk_recursive($row, function ($value) use (&$integers) {
        if (is_int($value)) {
            $integers[] = $value;
        }
    });

    return $integers;
}

// --- client ----------------------------------------------------------------------------------------------------------

test('a client sees only their own payments, in minor units with currency', function () {
    $client = User::factory()->create();
    $counsellor = phist_counsellor();
    $therapy = phist_therapy($client, $counsellor);
    $mine = phist_payment($client, $therapy, ['amount' => 12345, 'currency' => 'NGN', 'created_at' => now()->subDay()]);

    [$organization] = phist_orgAdmin();
    phist_payment(User::factory()->create(), $therapy); // someone else's
    Transaction::factory()->create(['user_id' => $client->id, 'for_type' => Organization::class, 'for_id' => $organization->id]);

    $rows = phist_rows(GetUserTransactionHistoryAction::new()->execute(phist_dto(['user' => $client])));

    expect($rows)->toHaveCount(1);
    expect($rows[0])->toMatchArray([
        'id' => $mine->id,
        'kind' => 'payment',
        'amount' => 12345,
        'currency' => 'NGN',
        'status' => TransactionStatusEnum::success->value,
        'paidByOrganization' => false,
        'subjectType' => 'Therapy',
        'subjectLabel' => 'Therapy with Jane Counsellor',
        'refunds' => [],
    ]);
});

// SCRUM-530 (the user's decision in SCRUM-529's log): listed as "paid by your organisation", without the amount -- the
// data export's rule. Its refund's amount would be the same amount, so it goes too.
test('a payment an organisation made for the client is listed without its amount or its refund\'s', function () {
    $client = User::factory()->create();
    $therapy = phist_therapy($client, phist_counsellor());
    [$organization] = phist_orgAdmin();
    $sponsored = phist_payment($client, $therapy, ['organization_id' => $organization->id, 'amount' => 98765, 'currency' => 'GHS']);
    Refund::factory()->create(['transaction_id' => $sponsored->id, 'requested_by_id' => $client->id, 'amount' => 98765, 'status' => RefundStatusEnum::success->value]);

    $rows = phist_rows(GetUserTransactionHistoryAction::new()->execute(phist_dto(['user' => $client])));

    expect($rows)->toHaveCount(1);
    expect($rows[0])->toMatchArray([
        'id' => $sponsored->id,
        'paidByOrganization' => true,
        'amount' => null,
        'currency' => null,
        'reference' => $sponsored->reference,
        'subjectLabel' => 'Therapy with Jane Counsellor',
    ]);
    expect($rows[0]['refunds'][0])->toMatchArray(['amount' => null, 'status' => RefundStatusEnum::success->value]);
    expect(phist_integersIn($rows[0]))->not->toContain(98765);
});

test('subject labels never carry a therapy, session or group name the client typed', function () {
    $client = User::factory()->create(['firstName' => 'Kwabena', 'lastName' => 'Mensah']);
    $counsellor = phist_counsellor();
    $therapy = phist_therapy($client, $counsellor);
    $session = Session::factory()->create(['for_type' => Therapy::class, 'for_id' => $therapy->id, 'name' => PHIST_SESSION_NAME]);
    $group = GroupTherapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $client->id, 'name' => PHIST_GROUP_NAME]);
    phist_payment($client, $therapy);
    phist_payment($client, $session);
    phist_payment($client, $group);

    $rows = phist_rows(GetUserTransactionHistoryAction::new()->execute(phist_dto(['user' => $client])));
    $json = json_encode($rows);

    expect(collect($rows)->pluck('subjectLabel')->sort()->values()->all())->toBe([
        'Group therapy (started '.$group->created_at->format('j M Y').')',
        'Therapy with Jane Counsellor',
        'Therapy with Jane Counsellor',
    ]);
    expect($json)->not->toContain(PHIST_THERAPY_NAME)
        ->not->toContain(PHIST_SESSION_NAME)
        ->not->toContain(PHIST_GROUP_NAME);
});

test('a refund is attached to the payment it belongs to, without the client\'s reason', function () {
    $client = User::factory()->create();
    $therapy = phist_therapy($client, phist_counsellor());
    $refunded = phist_payment($client, $therapy, ['amount' => 7000]);
    $other = phist_payment($client, $therapy);
    $refund = Refund::factory()->create([
        'transaction_id' => $refunded->id,
        'requested_by_id' => $client->id,
        'amount' => 7000,
        'currency' => 'GHS',
        'status' => RefundStatusEnum::success->value,
        'reason' => 'The counsellor never showed up and I felt awful',
    ]);

    $rows = collect(phist_rows(GetUserTransactionHistoryAction::new()->execute(phist_dto(['user' => $client]))))->keyBy('id');

    expect($rows[$refunded->id]['refunds'])->toHaveCount(1);
    expect($rows[$refunded->id]['refunds'][0])->toMatchArray([
        'id' => $refund->id,
        'amount' => 7000,
        'currency' => 'GHS',
        'status' => RefundStatusEnum::success->value,
    ]);
    expect($rows[$refunded->id]['refunds'][0])->not->toHaveKey('reason');
    expect($rows[$other->id]['refunds'])->toBe([]);
    expect(json_encode($rows))->not->toContain('never showed up');
});

test('the history filters by date range, status and currency and pages', function () {
    $client = User::factory()->create();
    $therapy = phist_therapy($client, phist_counsellor());
    $old = phist_payment($client, $therapy, ['created_at' => '2026-01-10 09:00:00']);
    $january = phist_payment($client, $therapy, ['created_at' => '2026-01-31 23:59:00']);
    $failed = phist_payment($client, $therapy, ['created_at' => '2026-02-01 00:00:00', 'status' => TransactionStatusEnum::failed->value]);
    $naira = phist_payment($client, $therapy, ['created_at' => '2026-02-15 12:00:00', 'currency' => 'NGN']);

    $ids = fn (array $filters) => collect(GetUserTransactionHistoryAction::new()->execute(phist_dto(['user' => $client, ...$filters]))->items())
        ->pluck('id')->all();

    expect($ids(['from' => '2026-01-31', 'to' => '2026-02-01']))->toBe([$failed->id, $january->id]);
    expect($ids(['status' => TransactionStatusEnum::failed->value]))->toBe([$failed->id]);
    expect($ids(['currency' => 'ngn']))->toBe([$naira->id]);
    expect($ids(['perPage' => 2, 'page' => 2]))->toBe([$january->id, $old->id]);

    $paginator = GetUserTransactionHistoryAction::new()->execute(phist_dto(['user' => $client, 'perPage' => 500]));
    expect($paginator->perPage())->toBe(50);
});

test('a filter that cannot match anything real is refused, not ignored', function (array $filters) {
    $client = User::factory()->create();

    phist_expectRefused(
        fn () => GetUserTransactionHistoryAction::new()->execute(phist_dto(['user' => $client, ...$filters])),
        PaymentHistoryException::class,
        422,
    );
})->with([
    'unknown status' => [['status' => 'REFUNDED']],
    'bad currency' => [['currency' => 'cedis']],
    'from after to' => [['from' => '2026-03-01', 'to' => '2026-02-01']],
    'not a date' => [['from' => 'yesterday-ish']],
    'a relative date' => [['from' => 'tomorrow']],
    'a day that does not exist' => [['to' => '2026-02-30']],
    'a relative offset' => [['to' => '+9000 years']],
    'a date with a time' => [['from' => '2026-01-31 10:00:00']],
    'before 2000' => [['from' => '1999-12-31']],
    'after 2100' => [['to' => '2101-01-01']],
]);

test('a bad date is refused with a message saying what a date looks like', function () {
    $client = User::factory()->create();

    expect(fn () => GetUserTransactionHistoryAction::new()->execute(phist_dto(['user' => $client, 'from' => 'tomorrow'])))
        ->toThrow(PaymentHistoryException::class, 'The start date must look like 2026-01-31.');
    expect(fn () => GetUserTransactionHistoryAction::new()->execute(phist_dto(['user' => $client, 'to' => '2026-02-30'])))
        ->toThrow(PaymentHistoryException::class, 'The end date must look like 2026-01-31.');
});

test('no signed-in viewer is refused with 401', function (callable $run) {
    phist_expectRefused($run, PaymentHistoryException::class, 401);
})->with([
    'client history' => [fn () => GetUserTransactionHistoryAction::new()->execute(phist_dto(['subject' => User::factory()->create()]))],
    'counsellor history' => [fn () => GetCounsellorEarningHistoryAction::new()->execute(phist_dto(['counsellor' => phist_counsellor()]))],
]);

test('a payment for a therapy, session or group deleted since keeps its label', function () {
    $client = User::factory()->create();
    $therapy = phist_therapy($client, phist_counsellor());
    $sessionTherapy = phist_therapy($client, phist_counsellor('Session Counsellor'));
    $session = Session::factory()->create(['for_type' => Therapy::class, 'for_id' => $sessionTherapy->id]);
    $group = GroupTherapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $client->id]);
    $therapyPayment = phist_payment($client, $therapy);
    $sessionPayment = phist_payment($client, $session);
    $groupPayment = phist_payment($client, $group);
    $therapy->delete();
    $session->delete();
    $sessionTherapy->delete();
    $group->delete();

    $rows = collect(phist_rows(GetUserTransactionHistoryAction::new()->execute(phist_dto(['user' => $client]))))->keyBy('id');

    expect($rows[$therapyPayment->id]['subjectLabel'])->toBe('Therapy with Jane Counsellor');
    expect($rows[$sessionPayment->id]['subjectLabel'])->toBe('Therapy with Session Counsellor');
    expect($rows[$groupPayment->id]['subjectLabel'])->toStartWith('Group therapy (started ');
});

// --- guardian --------------------------------------------------------------------------------------------------------

test('an active guardian can see their ward\'s payments', function () {
    $ward = User::factory()->create();
    $guardian = phist_guardianOf($ward);
    $payment = phist_payment($ward, phist_therapy($ward, phist_counsellor()));

    $rows = phist_rows(GetUserTransactionHistoryAction::new()->execute(phist_dto(['user' => $guardian, 'subject' => $ward])));

    expect(collect($rows)->pluck('id')->all())->toBe([$payment->id]);
});

// --- leaks: client and guardian --------------------------------------------------------------------------------------

test('a client cannot read another client\'s payments', function () {
    $client = User::factory()->create();
    $other = User::factory()->create();
    phist_payment($other, phist_therapy($other, phist_counsellor()));

    phist_expectRefused(
        fn () => GetUserTransactionHistoryAction::new()->execute(phist_dto(['user' => $client, 'subject' => $other])),
        PaymentHistoryException::class,
        403,
    );
});

test('a guardian cannot read the payments of someone else\'s ward', function () {
    $myWard = User::factory()->create();
    $guardian = phist_guardianOf($myWard);
    $otherWard = User::factory()->create();
    phist_guardianOf($otherWard);
    phist_payment($otherWard, phist_therapy($otherWard, phist_counsellor()));

    phist_expectRefused(
        fn () => GetUserTransactionHistoryAction::new()->execute(phist_dto(['user' => $guardian, 'subject' => $otherWard])),
        PaymentHistoryException::class,
        403,
    );
});

test('a guardianship that does not count (a guardian who is not an adult) gives no access', function () {
    $ward = User::factory()->create();
    $guardian = User::factory()->create(['dob' => now()->subYears(15)->toDateString()]);
    Guardianship::query()->create(['guardian_id' => $guardian->id, 'ward_id' => $ward->id]);

    phist_expectRefused(
        fn () => GetUserTransactionHistoryAction::new()->execute(phist_dto(['user' => $guardian, 'subject' => $ward])),
        PaymentHistoryException::class,
        403,
    );
});

test('a guardian is refused when the guardianship no longer gives access', function (Closure $breakIt) {
    $ward = User::factory()->create();
    $guardian = phist_guardianOf($ward);
    phist_payment($ward, phist_therapy($ward, phist_counsellor()));

    $breakIt($guardian, $ward);

    phist_expectRefused(
        fn () => GetUserTransactionHistoryAction::new()->execute(phist_dto(['user' => $guardian, 'subject' => $ward->fresh()])),
        PaymentHistoryException::class,
        403,
    );
})->with([
    // SCRUM-529 review: an adult's spending is their own, even with a guardianship left over from their minority.
    'the ward is an adult' => [fn (User $guardian, User $ward) => $ward->update(['dob' => now()->subYears(19)->toDateString()])],
    'the guardian\'s account is suspended' => [function (User $guardian) {
        $report = new Report(['description' => 'x', 'data' => []]);
        $report->addedby()->associate(User::factory()->create());
        $report->save();
        Suspension::query()->create(['user_id' => $guardian->id, 'report_id' => $report->id, 'scope' => 'account', 'starts_at' => now()->subMinute(), 'public_reason' => 'For the test.']);
    }],
    'the guardian\'s account is deleted' => [fn (User $guardian) => $guardian->delete()],
    'the guardianship was removed' => [fn (User $guardian, User $ward) => Guardianship::query()->where('guardian_id', $guardian->id)->where('ward_id', $ward->id)->delete()],
]);

test('a ward cannot read their guardian\'s payments', function () {
    $ward = User::factory()->create();
    $guardian = phist_guardianOf($ward);

    phist_expectRefused(
        fn () => GetUserTransactionHistoryAction::new()->execute(phist_dto(['user' => $ward, 'subject' => $guardian])),
        PaymentHistoryException::class,
        403,
    );
});

// --- counsellor ------------------------------------------------------------------------------------------------------

test('a counsellor sees their own earnings with the payment\'s refund and their reversal, never the client', function () {
    $counsellor = phist_counsellor();
    $client = User::factory()->create(['username' => 'kwabena_private', 'firstName' => 'Kwabena']);
    $therapy = phist_therapy($client, $counsellor);
    $payment = phist_payment($client, $therapy, ['amount' => 10000]);
    Refund::factory()->create([
        'transaction_id' => $payment->id,
        'requested_by_id' => $client->id,
        'amount' => 10000,
        'status' => RefundStatusEnum::success->value,
        'reason' => 'personal reasons about my marriage',
    ]);
    $earning = CounsellorEarning::factory()->create([
        'transaction_id' => $payment->id,
        'counsellor_id' => $counsellor->id,
        'gross_amount' => 10000,
        'fee_amount' => 1000,
        'net_amount' => 9000,
        'status' => CounsellorEarningStatusEnum::reversed->value,
    ]);
    $earning->statusHistories()->create([
        'status' => CounsellorEarningStatusEnum::reversed->value,
        'source' => 'REFUND_RECONCILIATION',
        'message' => 'Reversed after refund.',
    ]);
    CounsellorEarning::factory()->create(['transaction_id' => phist_payment($client, $therapy)->id, 'counsellor_id' => phist_counsellor('Other')->id]);

    $rows = phist_rows(GetCounsellorEarningHistoryAction::new()->execute(phist_dto(['user' => $counsellor->user])));

    expect($rows)->toHaveCount(1);
    expect($rows[0])->toMatchArray([
        'id' => $earning->id,
        'kind' => 'earning',
        'amount' => 9000,
        'grossAmount' => 10000,
        'feeAmount' => 1000,
        'currency' => 'GHS',
        'status' => CounsellorEarningStatusEnum::reversed->value,
        // SCRUM-532: an earning names its therapy by number and start date, never the counsellor or client.
        'subjectLabel' => 'Therapy #'.$therapy->id.', started '.$therapy->created_at->format('j M Y'),
    ]);
    expect($rows[0]['refunds'])->toHaveCount(1);
    expect($rows[0]['refunds'][0]['status'])->toBe(RefundStatusEnum::success->value);
    expect($rows[0]['refunds'][0]['amount'])->toBeNull();
    expect($rows[0]['reversal'])->toMatchArray(['amount' => 9000, 'currency' => 'GHS']);
    expect($rows[0]['reversal']['reversedAt'])->not->toBeNull();

    $json = json_encode($rows);
    expect($json)->not->toContain('kwabena')->not->toContain('Kwabena')
        ->not->toContain(PHIST_THERAPY_NAME)->not->toContain('marriage');
});

test('a retainer earning is labelled by its session date, never the session name', function () {
    $counsellor = phist_counsellor();
    $session = Session::factory()->create(['name' => PHIST_SESSION_NAME, 'start_time' => '2026-02-03 10:00:00']);
    $line = OrganizationInvoiceLine::factory()->create(['session_id' => $session->id, 'counsellor_id' => $counsellor->id]);
    $settlement = Transaction::factory()->create(['for_type' => OrganizationInvoice::class, 'for_id' => $line->organization_invoice_id]);
    CounsellorEarning::factory()->create([
        'transaction_id' => $settlement->id,
        'counsellor_id' => $counsellor->id,
        'organization_invoice_line_id' => $line->id,
    ]);

    $rows = phist_rows(GetCounsellorEarningHistoryAction::new()->execute(phist_dto(['user' => $counsellor->user])));

    expect($rows[0]['subjectLabel'])->toBe('Session on 3 Feb 2026');
    expect(json_encode($rows))->not->toContain(PHIST_SESSION_NAME);
});

test('a counsellor sees their own payouts and can filter them by status', function () {
    $counsellor = phist_counsellor();
    $paid = CounsellorPayout::factory()->create(['counsellor_id' => $counsellor->id, 'initiated_by_id' => $counsellor->user_id, 'status' => CounsellorPayoutStatusEnum::succeeded->value]);
    CounsellorPayout::factory()->create(['counsellor_id' => $counsellor->id, 'initiated_by_id' => $counsellor->user_id, 'status' => CounsellorPayoutStatusEnum::failed->value]);
    CounsellorPayout::factory()->create(['counsellor_id' => phist_counsellor('Other')->id]);

    $all = phist_rows(GetCounsellorEarningHistoryAction::new()->execute(phist_dto(['user' => $counsellor->user, 'kind' => 'payouts'])));
    $succeeded = phist_rows(GetCounsellorEarningHistoryAction::new()->execute(phist_dto([
        'user' => $counsellor->user, 'kind' => 'payouts', 'status' => CounsellorPayoutStatusEnum::succeeded->value,
    ])));

    expect($all)->toHaveCount(2);
    expect(collect($all)->pluck('kind')->unique()->all())->toBe(['payout']);
    expect(collect($succeeded)->pluck('id')->all())->toBe([$paid->id]);
});

// --- leaks: counsellor -----------------------------------------------------------------------------------------------

test('a counsellor cannot read another counsellor\'s earnings or payouts', function (string $kind) {
    $counsellor = phist_counsellor();
    $other = phist_counsellor('Other');
    $client = User::factory()->create();
    CounsellorEarning::factory()->create(['transaction_id' => phist_payment($client, phist_therapy($client, $other))->id, 'counsellor_id' => $other->id]);
    CounsellorPayout::factory()->create(['counsellor_id' => $other->id]);

    phist_expectRefused(
        fn () => GetCounsellorEarningHistoryAction::new()->execute(phist_dto([
            'user' => $counsellor->user, 'counsellor' => $other, 'kind' => $kind,
        ])),
        PaymentHistoryException::class,
        403,
    );
})->with(['earnings', 'payouts']);

test('someone who is not a counsellor has no earning history to read', function () {
    $client = User::factory()->create();

    phist_expectRefused(
        fn () => GetCounsellorEarningHistoryAction::new()->execute(phist_dto(['user' => $client])),
        PaymentHistoryException::class,
        403,
    );
});

test('a counsellor history kind other than earnings or payouts is refused', function () {
    $counsellor = phist_counsellor();

    phist_expectRefused(
        fn () => GetCounsellorEarningHistoryAction::new()->execute(phist_dto(['user' => $counsellor->user, 'kind' => 'refunds'])),
        PaymentHistoryException::class,
        422,
    );
});

test('a counsellor\'s earning from a shared charge shows only their own share, never the other counsellor\'s or the whole charge', function () {
    [$organization] = phist_orgAdmin();
    $counsellorA = phist_counsellor('Counsellor A');
    $counsellorB = phist_counsellor('Counsellor B');
    $member = User::factory()->create();
    $group = GroupTherapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $member->id]);
    $charge = phist_payment($member, $group, ['organization_id' => $organization->id, 'amount' => 98765]);
    Refund::factory()->create(['transaction_id' => $charge->id, 'requested_by_id' => $member->id, 'amount' => 98765]);
    $mine = CounsellorEarning::factory()->create([
        'transaction_id' => $charge->id, 'counsellor_id' => $counsellorA->id,
        'gross_amount' => 31111, 'fee_amount' => 3111, 'net_amount' => 28000,
    ]);
    CounsellorEarning::factory()->create([
        'transaction_id' => $charge->id, 'counsellor_id' => $counsellorB->id,
        'gross_amount' => 67654, 'fee_amount' => 6765, 'net_amount' => 60889,
    ]);

    $rows = phist_rows(GetCounsellorEarningHistoryAction::new()->execute(phist_dto(['user' => $counsellorA->user])));

    expect($rows)->toHaveCount(1);
    expect($rows[0]['id'])->toBe($mine->id);
    expect($rows[0]['amount'])->toBe(28000);
    expect(phist_integersIn($rows[0]))->not->toContain(98765)
        ->not->toContain(67654)->not->toContain(6765)->not->toContain(60889);
    expect(json_encode($rows))->not->toContain('Counsellor B');
});

// --- organisation ----------------------------------------------------------------------------------------------------

test('the org ledger takes the shared filters and attaches refunds to their row', function () {
    [$organization, $admin] = phist_orgAdmin();
    $member = User::factory()->create();
    $therapy = phist_therapy($member, phist_counsellor());
    $refunded = phist_payment($member, $therapy, ['organization_id' => $organization->id, 'created_at' => '2026-03-02 10:00:00']);
    phist_payment($member, $therapy, ['organization_id' => $organization->id, 'created_at' => '2026-01-02 10:00:00']);
    Refund::factory()->create(['transaction_id' => $refunded->id, 'requested_by_id' => $member->id, 'amount' => 5000, 'reason' => 'secret reason']);

    $paginator = GetOrganizationFinancedTransactionsAction::new()->execute(
        OrganizationDTO::new()->fromArray(['user' => $admin, 'organization' => $organization]),
        phist_dto(['from' => '2026-03-01', 'to' => '2026-03-31']),
    );
    $rows = phist_rows($paginator, OrganizationFinancedTransactionResource::class);

    expect($rows)->toHaveCount(1);
    expect($rows[0])->toMatchArray(['id' => $refunded->id, 'kind' => 'payment', 'subjectLabel' => 'Therapy with Jane Counsellor']);
    expect($rows[0]['refunds'][0]['amount'])->toBe(5000);
    expect(json_encode($rows))->not->toContain('secret reason')->not->toContain(PHIST_THERAPY_NAME);
    // SCRUM-420: an organisation charge's split between counsellors never leaves the server.
    expect($rows[0])->not->toHaveKey('breakdown');
    // SCRUM-531: a receipt is the payer's alone -- the ledger never says whether one exists.
    expect($rows[0])->not->toHaveKey('receiptAvailable');
});

test('an admin listing their own organisation\'s ledger never gets another organisation\'s rows', function () {
    [$organizationA] = phist_orgAdmin();
    [$organizationB, $adminB] = phist_orgAdmin();
    $member = User::factory()->create();
    phist_payment($member, phist_therapy($member, phist_counsellor()), ['organization_id' => $organizationA->id]);
    phist_payment($member, phist_therapy($member, phist_counsellor()), ['organization_id' => $organizationA->id]);

    $paginator = GetOrganizationFinancedTransactionsAction::new()->execute(
        OrganizationDTO::new()->fromArray(['user' => $adminB, 'organization' => $organizationB]),
    );

    expect($paginator->total())->toBe(0);
});

test('an admin of another organisation cannot read this organisation\'s ledger', function () {
    [$organization] = phist_orgAdmin();
    [, $otherAdmin] = phist_orgAdmin();
    phist_payment(User::factory()->create(), phist_therapy(User::factory()->create(), phist_counsellor()), ['organization_id' => $organization->id]);

    phist_expectRefused(
        fn () => GetOrganizationFinancedTransactionsAction::new()->execute(
            OrganizationDTO::new()->fromArray(['user' => $otherAdmin, 'organization' => $organization]),
        ),
        OrganizationException::class,
        403,
    );
});

test('a member of an organisation cannot read its ledger', function () {
    [$organization] = phist_orgAdmin();
    $member = User::factory()->create();
    phist_payment($member, phist_therapy($member, phist_counsellor()), ['organization_id' => $organization->id]);

    phist_expectRefused(
        fn () => GetOrganizationFinancedTransactionsAction::new()->execute(
            OrganizationDTO::new()->fromArray(['user' => $member, 'organization' => $organization]),
        ),
        OrganizationException::class,
        403,
    );
});

// --- no N+1 ----------------------------------------------------------------------------------------------------------

// Each page: a mix of therapy, session and group rows, each refunded -- every relation the row reads.
function phist_seedClientPayments(User $client, int $count): void
{
    $counsellor = phist_counsellor();
    $group = GroupTherapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $client->id]);

    for ($i = 0; $i < $count; $i++) {
        $therapy = phist_therapy($client, $counsellor);
        $for = match ($i % 3) {
            0 => $therapy,
            1 => Session::factory()->create(['for_type' => Therapy::class, 'for_id' => $therapy->id]),
            2 => $group,
        };
        $payment = phist_payment($client, $for);
        Refund::factory()->create(['transaction_id' => $payment->id, 'requested_by_id' => $client->id]);
    }
}

test('a page of client payments takes the same few queries for 5 rows as for 50', function () {
    $small = User::factory()->create();
    $large = User::factory()->create();
    phist_seedClientPayments($small, 5);
    phist_seedClientPayments($large, 50);

    $run = fn (User $user) => phist_countQueries(fn () => phist_rows(
        GetUserTransactionHistoryAction::new()->execute(phist_dto(['user' => $user, 'perPage' => 50]))
    ));
    $smallCount = $run($small);
    $largeCount = $run($large);

    expect($largeCount)->toBe($smallCount)->toBeLessThanOrEqual(10);
});

test('a page of counsellor earnings takes the same few queries for 5 rows as for 50', function () {
    $seed = function (int $count): Counsellor {
        $counsellor = phist_counsellor();
        $client = User::factory()->create();

        for ($i = 0; $i < $count; $i++) {
            $therapy = phist_therapy($client, $counsellor);
            $for = $i % 2 ? Session::factory()->create(['for_type' => Therapy::class, 'for_id' => $therapy->id]) : $therapy;
            $payment = phist_payment($client, $for);
            Refund::factory()->create(['transaction_id' => $payment->id, 'requested_by_id' => $client->id]);
            CounsellorEarning::factory()->create(['transaction_id' => $payment->id, 'counsellor_id' => $counsellor->id]);
        }

        $line = OrganizationInvoiceLine::factory()->create(['counsellor_id' => $counsellor->id]);
        CounsellorEarning::factory()->create([
            'transaction_id' => Transaction::factory()->create(['for_type' => OrganizationInvoice::class, 'for_id' => $line->organization_invoice_id])->id,
            'counsellor_id' => $counsellor->id,
            'organization_invoice_line_id' => $line->id,
        ]);

        return $counsellor;
    };
    $small = $seed(5);
    $large = $seed(49);

    $run = fn (Counsellor $counsellor) => phist_countQueries(fn () => phist_rows(
        GetCounsellorEarningHistoryAction::new()->execute(phist_dto(['user' => $counsellor->user()->first(), 'perPage' => 50]))
    ));
    $smallCount = $run($small);
    $largeCount = $run($large);

    expect($largeCount)->toBe($smallCount)->toBeLessThanOrEqual(14);
});

test('a page of the org ledger takes the same few queries for 5 rows as for 50', function () {
    $seed = function (int $count): array {
        [$organization, $admin] = phist_orgAdmin();
        $member = User::factory()->create();
        $counsellor = phist_counsellor();

        for ($i = 0; $i < $count; $i++) {
            $therapy = phist_therapy($member, $counsellor);
            $for = $i % 2 ? Session::factory()->create(['for_type' => Therapy::class, 'for_id' => $therapy->id]) : $therapy;
            $payment = phist_payment($member, $for, ['organization_id' => $organization->id]);
            Refund::factory()->create(['transaction_id' => $payment->id, 'requested_by_id' => $member->id]);
            CounsellorEarning::factory()->create(['transaction_id' => $payment->id, 'counsellor_id' => $counsellor->id]);
        }

        return [$organization, $admin];
    };
    $small = $seed(5);
    $large = $seed(50);

    $run = fn (array $org) => phist_countQueries(fn () => phist_rows(
        GetOrganizationFinancedTransactionsAction::new()->execute(
            OrganizationDTO::new()->fromArray(['user' => $org[1], 'organization' => $org[0]]),
            phist_dto(['perPage' => 50]),
        ),
        OrganizationFinancedTransactionResource::class,
    ));
    $smallCount = $run($small);
    $largeCount = $run($large);

    expect($largeCount)->toBe($smallCount)->toBeLessThanOrEqual(12);
});
