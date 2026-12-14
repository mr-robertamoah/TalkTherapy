<?php

use App\Actions\Payout\RecordCounsellorPayoutStatusAction;
use App\Actions\Transaction\RecordRefundStatusAction;
use App\Enums\CounsellorEarningStatusEnum;
use App\Enums\CounsellorEarningStatusSourceEnum;
use App\Enums\CounsellorPayoutStatusEnum;
use App\Enums\CounsellorPayoutStatusSourceEnum;
use App\Enums\RefundStatusEnum;
use App\Enums\RefundStatusSourceEnum;
use App\Enums\TransactionStatusEnum;
use App\Models\Administrator;
use App\Models\Counsellor;
use App\Models\CounsellorEarning;
use App\Models\CounsellorPayout;
use App\Models\GroupTherapy;
use App\Models\Refund;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use App\Notifications\RefundedEarningNeedsManualReviewNotification;
use Illuminate\Support\Facades\Notification;

// Bugfix (2026-12-14): a client's own (not org-financed) refunded payment used to leave its
// counsellor earnings PENDING, so they were paid out anyway; and a failed payout returned a
// refunded (flagged) earning to PENDING, so the next payout paid it out.

// A client-paid, successful therapy transaction with one earning in $earningStatus.
function rreClientPaidEarning(string $earningStatus = 'PENDING', ?CounsellorPayout $payout = null): CounsellorEarning
{
    $counsellor = $payout?->counsellor ?? Counsellor::factory()->create(['user_id' => User::factory()]);
    $therapy = Therapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => User::factory(), 'counsellor_id' => $counsellor->id]);
    $transaction = Transaction::factory()->create([
        'for_type' => Therapy::class,
        'for_id' => $therapy->id,
        'status' => TransactionStatusEnum::success->value,
    ]);

    return CounsellorEarning::factory()->create([
        'transaction_id' => $transaction->id,
        'counsellor_id' => $counsellor->id,
        'counsellor_payout_id' => $payout?->id,
        'currency' => $payout?->currency ?? 'GHS',
        'status' => $earningStatus,
    ]);
}

function rreRefund(Transaction $transaction, string $status = 'PENDING'): Refund
{
    return Refund::factory()->create(['transaction_id' => $transaction->id, 'status' => $status]);
}

function rreRecordRefund(Refund $refund, string $status): void
{
    RecordRefundStatusAction::new()->execute($refund, $status, RefundStatusSourceEnum::webhook->value);
}

function rreRecordPayout(CounsellorPayout $payout, string $status): void
{
    RecordCounsellorPayoutStatusAction::new()->execute($payout, $status, CounsellorPayoutStatusSourceEnum::webhook->value, 'test');
}

beforeEach(function () {
    Notification::fake();
});

test('a successful refund of a client-paid transaction reverses its pending earning, with history', function () {
    $earning = rreClientPaidEarning();

    rreRecordRefund(rreRefund($earning->transaction), RefundStatusEnum::success->value);

    expect($earning->fresh()->status)->toBe(CounsellorEarningStatusEnum::reversed->value);
    $history = $earning->statusHistories()->sole();
    expect($history->status)->toBe(CounsellorEarningStatusEnum::reversed->value)
        ->and($history->source)->toBe(CounsellorEarningStatusSourceEnum::refundReconciliation->value);
    Notification::assertNotSentTo(User::query()->get(), RefundedEarningNeedsManualReviewNotification::class);
});

test('a processing or paid-out earning is left alone, flagged, and platform admins are told', function (string $earningStatus) {
    $admin = User::factory()->has(Administrator::factory())->create();
    $earning = rreClientPaidEarning($earningStatus);

    rreRecordRefund(rreRefund($earning->transaction), RefundStatusEnum::success->value);

    expect($earning->fresh()->status)->toBe($earningStatus)
        ->and($earning->statusHistories()->count())->toBe(0);
    Notification::assertSentTo($admin, RefundedEarningNeedsManualReviewNotification::class, function ($notification) use ($admin, $earning) {
        $data = $notification->toArray($admin);

        return $data['transactionId'] === $earning->transaction_id && $data['counsellorEarningIds'] === [$earning->id];
    });
})->with([
    'processing' => CounsellorEarningStatusEnum::processing->value,
    'paid out' => CounsellorEarningStatusEnum::paidOut->value,
]);

test('a failed or still-processing refund changes no earning', function (string $refundStatus) {
    $earning = rreClientPaidEarning();

    rreRecordRefund(rreRefund($earning->transaction), $refundStatus);

    expect($earning->fresh()->status)->toBe(CounsellorEarningStatusEnum::pending->value)
        ->and($earning->statusHistories()->count())->toBe(0);
})->with([
    'failed' => RefundStatusEnum::failed->value,
    'processing' => RefundStatusEnum::processing->value,
]);

test('recording the same successful refund again reverses nothing twice', function () {
    $earning = rreClientPaidEarning();
    $refund = rreRefund($earning->transaction);

    rreRecordRefund($refund, RefundStatusEnum::success->value);
    rreRecordRefund($refund->fresh(), RefundStatusEnum::success->value);

    expect($earning->fresh()->status)->toBe(CounsellorEarningStatusEnum::reversed->value)
        ->and($earning->statusHistories()->count())->toBe(1);
});

test('a refunded group place reverses every counsellor\'s pending earning', function () {
    $group = GroupTherapy::factory()->create();
    $transaction = Transaction::factory()->create([
        'for_type' => GroupTherapy::class,
        'for_id' => $group->id,
        'status' => TransactionStatusEnum::success->value,
    ]);
    $earnings = collect(range(1, 3))->map(fn () => CounsellorEarning::factory()->create([
        'transaction_id' => $transaction->id,
        'counsellor_id' => Counsellor::factory()->create(['user_id' => User::factory()])->id,
        'status' => CounsellorEarningStatusEnum::pending->value,
    ]));

    rreRecordRefund(rreRefund($transaction), RefundStatusEnum::success->value);

    $earnings->each(fn (CounsellorEarning $earning) => expect($earning->fresh()->status)->toBe(CounsellorEarningStatusEnum::reversed->value));
});

test('a failed payout reverses an earning whose transaction was refunded, and returns the rest to pending', function () {
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()]);
    $payout = CounsellorPayout::factory()->create(['counsellor_id' => $counsellor->id]);
    $refunded = rreClientPaidEarning(CounsellorEarningStatusEnum::processing->value, $payout);
    $kept = rreClientPaidEarning(CounsellorEarningStatusEnum::processing->value, $payout);

    // The refund lands while the payout holds the earning -- it can only flag it.
    rreRecordRefund(rreRefund($refunded->transaction), RefundStatusEnum::success->value);
    expect($refunded->fresh()->status)->toBe(CounsellorEarningStatusEnum::processing->value);

    rreRecordPayout($payout, CounsellorPayoutStatusEnum::failed->value);

    expect($refunded->fresh()->status)->toBe(CounsellorEarningStatusEnum::reversed->value)
        ->and($refunded->statusHistories()->sole()->source)->toBe(CounsellorEarningStatusSourceEnum::refundReconciliation->value)
        ->and($kept->fresh()->status)->toBe(CounsellorEarningStatusEnum::pending->value)
        ->and($kept->statusHistories()->count())->toBe(0);
});

test('a failed payout does not reverse an earning whose refund did not succeed', function () {
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()]);
    $payout = CounsellorPayout::factory()->create(['counsellor_id' => $counsellor->id]);
    $earning = rreClientPaidEarning(CounsellorEarningStatusEnum::processing->value, $payout);
    rreRefund($earning->transaction, RefundStatusEnum::failed->value);

    rreRecordPayout($payout, CounsellorPayoutStatusEnum::failed->value);

    expect($earning->fresh()->status)->toBe(CounsellorEarningStatusEnum::pending->value);
});

test('a payout outcome never overwrites a reversed earning that still points at it', function (string $payoutStatus) {
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()]);
    $payout = CounsellorPayout::factory()->create(['counsellor_id' => $counsellor->id]);
    $reversed = rreClientPaidEarning(CounsellorEarningStatusEnum::reversed->value, $payout);
    $claimed = rreClientPaidEarning(CounsellorEarningStatusEnum::processing->value, $payout);

    rreRecordPayout($payout, $payoutStatus);

    expect($reversed->fresh()->status)->toBe(CounsellorEarningStatusEnum::reversed->value)
        ->and($claimed->fresh()->status)->not->toBe(CounsellorEarningStatusEnum::processing->value);
})->with([
    'succeeded' => CounsellorPayoutStatusEnum::succeeded->value,
    'failed' => CounsellorPayoutStatusEnum::failed->value,
]);
