<?php

use App\Enums\RefundStatusEnum;
use App\Enums\RequestStatusEnum;
use App\Enums\RequestTypeEnum;
use App\Enums\TransactionStatusEnum;
use App\Models\Counsellor;
use App\Models\Guardianship;
use App\Models\Request;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

// SCRUM-623 (SCRUM-593; the user's decision: only the paying guardian asks for a refund): on the payer's own /payments, a
// payment they made for someone else's place carries `canRequestRefund` (the server's own refund rules) and
// `refundRequestPending`, so the page can offer "Request a refund". Every other row answers false, and a guardian's view
// of a ward carries neither. Helpers are file-local and grh-prefixed (--parallel).

beforeEach(function () {
    Notification::fake();
});

function grhWard(): User
{
    return User::factory()->create(['dob' => now()->subYears(14)->toDateString(), 'email_verified_at' => now()]);
}

function grhGuardianOf(User $ward): User
{
    $guardian = User::factory()->adult()->create(['email_verified_at' => now()]);
    Guardianship::query()->create(['guardian_id' => $guardian->id, 'ward_id' => $ward->id]);

    return $guardian;
}

function grhPayment(User $beneficiary, User $payer, string $status = 'SUCCESS'): Transaction
{
    $therapy = Therapy::factory()->create([
        'addedby_type' => User::class, 'addedby_id' => $beneficiary->id,
        'counsellor_id' => Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id])->id,
        'payment_type' => 'PAID', 'status' => 'IN_SESSION',
        'payment_data' => ['per' => 'PER_THERAPY', 'amount' => 150, 'currency' => 'GHS', 'strictPaymentGate' => true],
    ]);

    return Transaction::factory()->create([
        'user_id' => $beneficiary->id, 'payer_id' => $payer->id, 'for_type' => Therapy::class, 'for_id' => $therapy->id,
        'status' => $status, 'amount' => 15000, 'currency' => 'GHS',
    ]);
}

function grhRow(User $viewer, Transaction $transaction, ?string $url = null): ?array
{
    test()->flushSession();
    $rows = test()->actingAs($viewer)->get($url ?? route('payments'))->assertOk()->viewData('page')['props']['payments']['data'];

    return collect($rows)->firstWhere('id', $transaction->id);
}

function grhRefundFields(User $viewer, Transaction $transaction): array
{
    return collect(grhRow($viewer, $transaction))->only(['canRequestRefund', 'refundRequestPending', 'refundRequestRejected'])->all();
}

function grhAsk(User $payer, Transaction $transaction, string $status = 'PENDING'): Request
{
    $request = new Request(['type' => RequestTypeEnum::refund->value, 'status' => $status, 'data' => ['reason' => 'grh reason text']]);
    $request->from()->associate($payer);
    $request->for()->associate($transaction);
    $request->save();

    return $request;
}

test('the guardian who paid for their ward may ask for a refund from their own payments page', function () {
    $ward = grhWard();
    $guardian = grhGuardianOf($ward);
    $paid = grhPayment($ward, $guardian);

    expect(grhRefundFields($guardian, $paid))->toBe(['canRequestRefund' => true, 'refundRequestPending' => false, 'refundRequestRejected' => false]);
});

test('the guardian\'s row follows the server\'s refund rules', function (Closure $change, array $expected) {
    $ward = grhWard();
    $guardian = grhGuardianOf($ward);
    $paid = grhPayment($ward, $guardian);
    $change($paid, $guardian);

    expect(grhRefundFields($guardian, $paid))->toBe($expected);
})->with([
    'a refund request is waiting' => [fn (Transaction $paid, User $guardian) => grhAsk($guardian, $paid), ['canRequestRefund' => false, 'refundRequestPending' => true, 'refundRequestRejected' => false]],
    'an earlier request was declined (they may ask again, and are told)' => [fn (Transaction $paid, User $guardian) => grhAsk($guardian, $paid, RequestStatusEnum::rejected->value), ['canRequestRefund' => true, 'refundRequestPending' => false, 'refundRequestRejected' => true]],
    'declined, then asked again (waiting)' => [function (Transaction $paid, User $guardian) {
        grhAsk($guardian, $paid, RequestStatusEnum::rejected->value);
        grhAsk($guardian, $paid);
    }, ['canRequestRefund' => false, 'refundRequestPending' => true, 'refundRequestRejected' => false]],
    'declined, then refunded another way' => [function (Transaction $paid, User $guardian) {
        grhAsk($guardian, $paid, RequestStatusEnum::rejected->value);
        $paid->refunds()->create(['requested_by_id' => $guardian->id, 'reference' => 'grh_later', 'amount' => 15000, 'currency' => 'GHS', 'status' => RefundStatusEnum::success->value]);
    }, ['canRequestRefund' => false, 'refundRequestPending' => false, 'refundRequestRejected' => false]],
    'a refund is in progress' => [fn (Transaction $paid, User $guardian) => $paid->refunds()->create(['requested_by_id' => $guardian->id, 'reference' => 'grh_processing', 'amount' => 15000, 'currency' => 'GHS', 'status' => RefundStatusEnum::processing->value]), ['canRequestRefund' => false, 'refundRequestPending' => false, 'refundRequestRejected' => false]],
    'it was refunded' => [fn (Transaction $paid, User $guardian) => $paid->refunds()->create(['requested_by_id' => $guardian->id, 'reference' => 'grh_done', 'amount' => 15000, 'currency' => 'GHS', 'status' => RefundStatusEnum::success->value]), ['canRequestRefund' => false, 'refundRequestPending' => false, 'refundRequestRejected' => false]],
    'an earlier refund failed (they may ask again)' => [fn (Transaction $paid, User $guardian) => $paid->refunds()->create(['requested_by_id' => $guardian->id, 'reference' => 'grh_failed', 'amount' => 15000, 'currency' => 'GHS', 'status' => RefundStatusEnum::failed->value]), ['canRequestRefund' => true, 'refundRequestPending' => false, 'refundRequestRejected' => false]],
    'the payment did not go through' => [fn (Transaction $paid) => $paid->forceFill(['status' => TransactionStatusEnum::failed->value])->save(), ['canRequestRefund' => false, 'refundRequestPending' => false, 'refundRequestRejected' => false]],
    'the guardianship has ended (it is still their money)' => [fn (Transaction $paid, User $guardian) => Guardianship::query()->where('guardian_id', $guardian->id)->delete(), ['canRequestRefund' => true, 'refundRequestPending' => false, 'refundRequestRejected' => false]],
]);

test('no refund offer on any other row: the ward\'s row, the guardian\'s own payment, another guardian\'s view', function () {
    $ward = grhWard();
    $guardian = grhGuardianOf($ward);
    $other = grhGuardianOf($ward);
    $paid = grhPayment($ward, $guardian);
    $own = grhPayment($guardian, $guardian);
    $wardsOwn = grhPayment($ward, $ward);

    // The ward's row for their guardian's payment (only the payer may ask), and the ward's own payment (its therapy page).
    expect(grhRefundFields($ward, $paid))->toBe(['canRequestRefund' => false, 'refundRequestPending' => false, 'refundRequestRejected' => false])
        ->and(grhRefundFields($ward, $wardsOwn))->toBe(['canRequestRefund' => false, 'refundRequestPending' => false, 'refundRequestRejected' => false])
        // The guardian's payment for themselves: refunded from its therapy page, as before.
        ->and(grhRefundFields($guardian, $own))->toBe(['canRequestRefund' => false, 'refundRequestPending' => false, 'refundRequestRejected' => false]);

    // A guardian's view of the ward stays read-only: neither field is sent.
    foreach ([$guardian, $other] as $viewer) {
        $row = grhRow($viewer, $paid, route('guardian.wards.payments', ['ward' => $ward->id]));
        expect($row)->not->toBeNull()
            ->not->toHaveKey('canRequestRefund')->not->toHaveKey('refundRequestPending')->not->toHaveKey('refundRequestRejected');
    }
});

test('asking from the row works and the row then says it is waiting', function () {
    $ward = grhWard();
    $guardian = grhGuardianOf($ward);
    $paid = grhPayment($ward, $guardian);

    $this->actingAs($guardian)->postJson(route('transactions.refund_request.store', $paid->id), ['reason' => 'We no longer need these sessions.'])->assertOk();

    expect(grhRefundFields($guardian, $paid))->toBe(['canRequestRefund' => false, 'refundRequestPending' => true, 'refundRequestRejected' => false]);
    // The ward still can't ask.
    $this->actingAs($ward)->postJson(route('transactions.refund_request.store', $paid->id), ['reason' => 'We no longer need these sessions.'])->assertForbidden();
});

test('a page of guardian-paid rows costs one query for the refund requests (waiting and declined), not one per row', function () {
    $ward = grhWard();
    $guardian = grhGuardianOf($ward);
    foreach (range(1, 5) as $i) {
        grhAsk($guardian, grhPayment($ward, $guardian), $i % 2 ? RequestStatusEnum::pending->value : RequestStatusEnum::rejected->value);
    }
    $this->actingAs($guardian);

    DB::enableQueryLog();
    $rows = $this->get(route('payments'))->assertOk()->viewData('page')['props']['payments']['data'];
    $requestQueries = collect(DB::getQueryLog())->filter(fn (array $query) => str_contains($query['query'], 'from "requests"') && str_contains($query['query'], 'for_type'));
    DB::disableQueryLog();

    expect(collect($rows)->where('refundRequestPending', true))->toHaveCount(3)
        ->and(collect($rows)->where('refundRequestRejected', true))->toHaveCount(2)
        ->and($requestQueries)->toHaveCount(1);
});
