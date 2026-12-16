<?php

use App\Actions\Payout\GetCounsellorPayoutOverviewAction;
use App\Actions\Payout\RecordCounsellorPayoutStatusAction;
use App\Actions\Payout\ResumeHeldPayoutsAction;
use App\Actions\Payout\TriggerCounsellorPayoutAction;
use App\Actions\Transaction\ReconcileRefundedTransactionEarningsAction;
use App\Actions\Transaction\RecordRefundStatusAction;
use App\DTOs\TriggerPayoutDTO;
use App\Enums\CounsellorEarningStatusEnum;
use App\Enums\CounsellorEarningStatusSourceEnum;
use App\Enums\CounsellorPayoutStatusEnum;
use App\Enums\CounsellorPayoutStatusSourceEnum;
use App\Enums\RefundStatusEnum;
use App\Enums\RefundStatusSourceEnum;
use App\Enums\SuspensionScopeEnum;
use App\Enums\TransactionStatusEnum;
use App\Jobs\ProcessCounsellorPayoutJob;
use App\Models\Administrator;
use App\Models\Counsellor;
use App\Models\CounsellorEarning;
use App\Models\CounsellorPayout;
use App\Models\CounsellorPayoutAccount;
use App\Models\GroupTherapy;
use App\Models\Refund;
use App\Models\Report;
use App\Models\Suspension;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use App\Notifications\PayoutFailedNotification;
use App\Notifications\RefundedEarningNeedsManualReviewNotification;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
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
    $admin = User::factory()->has(Administrator::factory())->create();
    $earning = rreClientPaidEarning();

    rreRecordRefund(rreRefund($earning->transaction), RefundStatusEnum::success->value);

    expect($earning->fresh()->status)->toBe(CounsellorEarningStatusEnum::reversed->value);
    $history = $earning->statusHistories()->sole();
    expect($history->status)->toBe(CounsellorEarningStatusEnum::reversed->value)
        ->and($history->source)->toBe(CounsellorEarningStatusSourceEnum::refundReconciliation->value);
    Notification::assertNotSentTo($admin, RefundedEarningNeedsManualReviewNotification::class);
});

test('a processing or paid-out earning is left alone, flagged in its history, and platform admins are told', function (string $earningStatus, bool $mentionsAutoReversal) {
    $admin = User::factory()->has(Administrator::factory())->create();
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory(), 'name' => 'Dr. Ama Mensah']);
    $payout = CounsellorPayout::factory()->create(['counsellor_id' => $counsellor->id, 'reference' => 'payout_rre_flag']);
    $earning = rreClientPaidEarning($earningStatus, $payout);

    rreRecordRefund(rreRefund($earning->transaction), RefundStatusEnum::success->value);

    expect($earning->fresh()->status)->toBe($earningStatus);
    $flag = $earning->statusHistories()->sole();
    expect($flag->status)->toBe($earningStatus)
        ->and($flag->source)->toBe(CounsellorEarningStatusSourceEnum::refundReconciliation->value)
        ->and($flag->message)->toBe("Flagged for manual review -- transaction {$earning->transaction->reference} refunded after payout claim.");

    Notification::assertSentTo($admin, RefundedEarningNeedsManualReviewNotification::class, function ($notification) use ($admin, $earning, $mentionsAutoReversal) {
        $mail = implode(' ', $notification->toMail($admin)->introLines);

        return $notification->toArray($admin) === ['transactionId' => $earning->transaction_id, 'counsellorEarningIds' => [$earning->id], 'organizationEarningIds' => []]
            && str_contains($mail, 'payout_rre_flag')
            && str_contains($mail, 'Dr. Ama Mensah')
            && str_contains($mail, 'If a payout in progress fails') === $mentionsAutoReversal;
    });
})->with([
    'processing' => [CounsellorEarningStatusEnum::processing->value, true],
    'paid out' => [CounsellorEarningStatusEnum::paidOut->value, false],
]);

test('reconciling the same refund again neither flags nor notifies twice', function () {
    $admin = User::factory()->has(Administrator::factory())->create();
    $earning = rreClientPaidEarning(CounsellorEarningStatusEnum::paidOut->value);

    ReconcileRefundedTransactionEarningsAction::new()->execute($earning->transaction);
    $needsReview = ReconcileRefundedTransactionEarningsAction::new()->execute($earning->transaction);

    expect($needsReview)->toBeTrue()
        ->and($earning->statusHistories()->count())->toBe(1);
    Notification::assertSentToTimes($admin, RefundedEarningNeedsManualReviewNotification::class, 1);
});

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
        ->and($refunded->statusHistories()->latest('id')->first()->only('status', 'source'))->toBe([
            'status' => CounsellorEarningStatusEnum::reversed->value,
            'source' => CounsellorEarningStatusSourceEnum::refundReconciliation->value,
        ])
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

test('a payout outcome never overwrites a reversed earning that still points at it', function (string $payoutStatus, string $claimedBecomes) {
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()]);
    $payout = CounsellorPayout::factory()->create(['counsellor_id' => $counsellor->id]);
    $reversed = rreClientPaidEarning(CounsellorEarningStatusEnum::reversed->value, $payout);
    $claimed = rreClientPaidEarning(CounsellorEarningStatusEnum::processing->value, $payout);

    rreRecordPayout($payout, $payoutStatus);

    expect($reversed->fresh()->status)->toBe(CounsellorEarningStatusEnum::reversed->value)
        ->and($claimed->fresh()->status)->toBe($claimedBecomes);
})->with([
    'succeeded' => [CounsellorPayoutStatusEnum::succeeded->value, CounsellorEarningStatusEnum::paidOut->value],
    'failed' => [CounsellorPayoutStatusEnum::failed->value, CounsellorEarningStatusEnum::pending->value],
]);

test('a flagged processing earning whose payout then succeeds is paid out, and keeps its flag', function () {
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()]);
    $payout = CounsellorPayout::factory()->create(['counsellor_id' => $counsellor->id]);
    $earning = rreClientPaidEarning(CounsellorEarningStatusEnum::processing->value, $payout);
    rreRecordRefund(rreRefund($earning->transaction), RefundStatusEnum::success->value);

    rreRecordPayout($payout, CounsellorPayoutStatusEnum::succeeded->value);

    expect($earning->fresh()->status)->toBe(CounsellorEarningStatusEnum::paidOut->value);
    $flag = $earning->statusHistories()->sole();
    expect($flag->source)->toBe(CounsellorEarningStatusSourceEnum::refundReconciliation->value)
        ->and($flag->message)->toStartWith('Flagged for manual review');
});

test('a failed payout that reverses refunded earnings says so to the counsellor and the admins', function () {
    $admin = User::factory()->has(Administrator::factory())->create();
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()]);
    $payout = CounsellorPayout::factory()->create(['counsellor_id' => $counsellor->id, 'amount' => 30000, 'currency' => 'GHS']);
    $refunded = rreClientPaidEarning(CounsellorEarningStatusEnum::processing->value, $payout);
    $refunded->update(['net_amount' => 10000]);
    rreClientPaidEarning(CounsellorEarningStatusEnum::processing->value, $payout)->update(['net_amount' => 20000]);
    rreRefund($refunded->transaction, RefundStatusEnum::success->value);

    rreRecordPayout($payout, CounsellorPayoutStatusEnum::failed->value);

    foreach ([$counsellor, $admin] as $recipient) {
        Notification::assertSentTo($recipient, PayoutFailedNotification::class, function ($notification) use ($recipient) {
            $mail = implode(' ', $notification->toMail($recipient)->introLines);

            return str_contains($mail, 'GHS 100.00 of it came from payments that were refunded')
                && str_contains($mail, 'a new payout can be requested');
        });
    }
});

// Security review: the duplicate/terminal checks now run on the locked, re-read row -- a stale
// in-memory copy can't move a payout out of a terminal status.
test('a stale copy of a failed payout can not then record it as succeeded', function () {
    $admin = User::factory()->has(Administrator::factory())->create();
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()]);
    $payout = CounsellorPayout::factory()->create(['counsellor_id' => $counsellor->id]);
    $earning = rreClientPaidEarning(CounsellorEarningStatusEnum::processing->value, $payout);
    $stale = CounsellorPayout::find($payout->id);

    rreRecordPayout($payout, CounsellorPayoutStatusEnum::failed->value);
    rreRecordPayout($stale, CounsellorPayoutStatusEnum::succeeded->value);

    expect($payout->fresh()->status)->toBe(CounsellorPayoutStatusEnum::failed->value)
        ->and($earning->fresh()->status)->toBe(CounsellorEarningStatusEnum::pending->value)
        ->and($payout->statusHistories()->count())->toBe(1);
    Notification::assertSentToTimes($admin, PayoutFailedNotification::class, 1);
});

test('a stale copy of a succeeded payout can not then fail it, putting paid earnings back in the balance', function () {
    $admin = User::factory()->has(Administrator::factory())->create();
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()]);
    $payout = CounsellorPayout::factory()->create(['counsellor_id' => $counsellor->id]);
    $earning = rreClientPaidEarning(CounsellorEarningStatusEnum::processing->value, $payout);
    $stale = CounsellorPayout::find($payout->id);

    rreRecordPayout($payout, CounsellorPayoutStatusEnum::succeeded->value);
    rreRecordPayout($stale, CounsellorPayoutStatusEnum::failed->value);

    expect($payout->fresh()->status)->toBe(CounsellorPayoutStatusEnum::succeeded->value)
        ->and($earning->fresh()->status)->toBe(CounsellorEarningStatusEnum::paidOut->value);
    Notification::assertNotSentTo($admin, PayoutFailedNotification::class);
});

// Security review: a payout's amount is fixed when it claims its earnings, so one still queued (or
// held) when a payment behind it is refunded must not be sent.
test('a queued payout that includes a refunded earning is not sent: it fails, the refunded part is reversed', function () {
    Http::fake();
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()]);
    CounsellorPayoutAccount::factory()->create(['counsellor_id' => $counsellor->id, 'recipient_code' => 'RCP_rre']);
    $payout = CounsellorPayout::factory()->create(['counsellor_id' => $counsellor->id]);
    $refunded = rreClientPaidEarning(CounsellorEarningStatusEnum::processing->value, $payout);
    $kept = rreClientPaidEarning(CounsellorEarningStatusEnum::processing->value, $payout);
    rreRecordRefund(rreRefund($refunded->transaction), RefundStatusEnum::success->value);

    ProcessCounsellorPayoutJob::dispatchSync($payout->id);

    Http::assertNothingSent();
    expect($payout->fresh()->status)->toBe(CounsellorPayoutStatusEnum::failed->value)
        ->and($payout->statusHistories()->latest('id')->first()->message)->toBe(ProcessCounsellorPayoutJob::NOT_SENT_REFUNDED)
        ->and($refunded->fresh()->status)->toBe(CounsellorEarningStatusEnum::reversed->value)
        ->and($kept->fresh()->status)->toBe(CounsellorEarningStatusEnum::pending->value);
});

test('a queued payout whose refund is still in progress is not sent either; that earning stays unclaimable', function () {
    Http::fake();
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()]);
    CounsellorPayoutAccount::factory()->create(['counsellor_id' => $counsellor->id, 'recipient_code' => 'RCP_rre']);
    $payout = CounsellorPayout::factory()->create(['counsellor_id' => $counsellor->id]);
    $earning = rreClientPaidEarning(CounsellorEarningStatusEnum::processing->value, $payout);
    rreRefund($earning->transaction, RefundStatusEnum::processing->value);

    ProcessCounsellorPayoutJob::dispatchSync($payout->id);

    Http::assertNothingSent();
    expect($payout->fresh()->status)->toBe(CounsellorPayoutStatusEnum::failed->value)
        ->and($earning->fresh()->status)->toBe(CounsellorEarningStatusEnum::pending->value)
        ->and(CounsellorEarning::query()->whereKey($earning->id)->whereNotBeingRefunded()->exists())->toBeFalse();
});

test('a payout held through a suspension and resumed after a refund is not sent with the refunded money', function () {
    Http::fake();
    $counsellorUser = User::factory()->create();
    $counsellor = Counsellor::factory()->create(['user_id' => $counsellorUser->id]);
    CounsellorPayoutAccount::factory()->create(['counsellor_id' => $counsellor->id, 'recipient_code' => 'RCP_rre']);
    $payout = CounsellorPayout::factory()->create(['counsellor_id' => $counsellor->id]);
    $earning = rreClientPaidEarning(CounsellorEarningStatusEnum::processing->value, $payout);
    $suspension = rreSuspend($counsellorUser);

    ProcessCounsellorPayoutJob::dispatchSync($payout->id);
    expect($payout->fresh()->status)->toBe(CounsellorPayoutStatusEnum::pending->value);

    rreRecordRefund(rreRefund($earning->transaction), RefundStatusEnum::success->value);
    $suspension->update(['lifted_at' => now()]);
    ResumeHeldPayoutsAction::new()->execute($counsellorUser);

    Http::assertNothingSent();
    expect($payout->fresh()->status)->toBe(CounsellorPayoutStatusEnum::failed->value)
        ->and($earning->fresh()->status)->toBe(CounsellorEarningStatusEnum::reversed->value);
});

// Security re-review: once an earlier run may have reached Paystack (send_attempted_at set), a
// refund never gets the payout failed on a guess -- Paystack is asked, whatever attempts() says.
test('a payout that may already have reached Paystack is looked up, not auto-failed, when a refund appears', function () {
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()]);
    CounsellorPayoutAccount::factory()->create(['counsellor_id' => $counsellor->id, 'recipient_code' => 'RCP_rre']);
    $payout = CounsellorPayout::factory()->create(['counsellor_id' => $counsellor->id, 'send_attempted_at' => now()->subHour()]);
    $refunded = rreClientPaidEarning(CounsellorEarningStatusEnum::processing->value, $payout);
    $other = rreClientPaidEarning(CounsellorEarningStatusEnum::processing->value, $payout);
    rreRecordRefund(rreRefund($refunded->transaction), RefundStatusEnum::success->value);
    Http::fake(['*/transfer/verify/*' => Http::response(['status' => true, 'data' => [
        'reference' => $payout->reference, 'amount' => $payout->amount, 'currency' => $payout->currency, 'status' => 'success',
    ]], 200)]);

    ProcessCounsellorPayoutJob::dispatchSync($payout->id);

    Http::assertSentCount(1);
    Http::assertSent(fn ($request) => str_contains($request->url(), '/transfer/verify/'));
    expect($payout->fresh()->status)->toBe(CounsellorPayoutStatusEnum::succeeded->value)
        ->and($refunded->fresh()->status)->toBe(CounsellorEarningStatusEnum::paidOut->value)
        ->and($other->fresh()->status)->toBe(CounsellorEarningStatusEnum::paidOut->value);
});

test('a maybe-sent payout with a refunded earning that Paystack has no answer for is left alone for manual follow-up', function () {
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()]);
    CounsellorPayoutAccount::factory()->create(['counsellor_id' => $counsellor->id, 'recipient_code' => 'RCP_rre']);
    $payout = CounsellorPayout::factory()->create(['counsellor_id' => $counsellor->id, 'send_attempted_at' => now()->subHour()]);
    $refunded = rreClientPaidEarning(CounsellorEarningStatusEnum::processing->value, $payout);
    $other = rreClientPaidEarning(CounsellorEarningStatusEnum::processing->value, $payout);
    rreRecordRefund(rreRefund($refunded->transaction), RefundStatusEnum::success->value);
    Http::fake(['*/transfer/verify/*' => Http::response(['status' => false, 'message' => 'Transfer not found'], 404)]);

    expect(fn () => ProcessCounsellorPayoutJob::dispatchSync($payout->id))->toThrow(RuntimeException::class);

    Http::assertSentCount(1); // the lookup only -- never the transfer
    expect($payout->fresh()->status)->toBe(CounsellorPayoutStatusEnum::pending->value)
        ->and($refunded->fresh()->status)->toBe(CounsellorEarningStatusEnum::processing->value)
        ->and($other->fresh()->status)->toBe(CounsellorEarningStatusEnum::processing->value);
});

test('if recording the refund-skipped payout throws, the retry still runs the refund check', function () {
    Http::fake();
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()]);
    CounsellorPayoutAccount::factory()->create(['counsellor_id' => $counsellor->id, 'recipient_code' => 'RCP_rre']);
    $payout = CounsellorPayout::factory()->create(['counsellor_id' => $counsellor->id]);
    $refunded = rreClientPaidEarning(CounsellorEarningStatusEnum::processing->value, $payout);
    rreRecordRefund(rreRefund($refunded->transaction), RefundStatusEnum::success->value);

    $fail = true;
    CounsellorEarning::updated(function () use (&$fail) {
        if ($fail) {
            throw new RuntimeException('simulated failure while recording the skipped payout');
        }
    });

    expect(fn () => ProcessCounsellorPayoutJob::dispatchSync($payout->id))->toThrow(RuntimeException::class);
    expect($payout->fresh()->status)->toBe(CounsellorPayoutStatusEnum::pending->value)
        ->and($payout->fresh()->send_attempted_at)->toBeNull();

    $fail = false;
    ProcessCounsellorPayoutJob::dispatchSync($payout->id);

    Http::assertNothingSent();
    expect($payout->fresh()->status)->toBe(CounsellorPayoutStatusEnum::failed->value)
        ->and($refunded->fresh()->status)->toBe(CounsellorEarningStatusEnum::reversed->value);
});

test('a payout claims, and the balance shows, no earning whose refund is in progress or done -- a failed refund releases it', function () {
    Bus::fake();
    config(['settings.minimum_payout_amount.GHS' => 100]);
    $counsellorUser = User::factory()->create();
    $counsellor = Counsellor::factory()->create(['user_id' => $counsellorUser->id]);
    CounsellorPayoutAccount::factory()->create(['counsellor_id' => $counsellor->id, 'currency' => 'GHS']);
    $free = rreEarningFor($counsellor, 1000);
    $refunding = rreEarningFor($counsellor, 2000);
    $refund = rreRefund($refunding->transaction, RefundStatusEnum::processing->value);
    $released = rreEarningFor($counsellor, 4000);
    rreRefund($released->transaction, RefundStatusEnum::failed->value);

    expect(GetCounsellorPayoutOverviewAction::new()->execute($counsellor)['availableAmount'])->toBe(5000);

    $payout = TriggerCounsellorPayoutAction::new()->execute(TriggerPayoutDTO::new()->fromArray(['user' => $counsellorUser]));

    expect($payout->amount)->toBe(5000)
        ->and($free->fresh()->status)->toBe(CounsellorEarningStatusEnum::processing->value)
        ->and($released->fresh()->status)->toBe(CounsellorEarningStatusEnum::processing->value)
        ->and($refunding->fresh()->status)->toBe(CounsellorEarningStatusEnum::pending->value);

    // The counsellor sees why: the earning held back while its payment is being refunded.
    expect(GetCounsellorPayoutOverviewAction::new()->execute($counsellor)['heldForRefund'])
        ->toBe(['count' => 1, 'amount' => 2000, 'currency' => 'GHS']);

    // The refund fails at Paystack: the earning is withdrawable again, and no longer held.
    rreRecordRefund($refund, RefundStatusEnum::failed->value);
    $overview = GetCounsellorPayoutOverviewAction::new()->execute($counsellor);
    expect($overview['availableAmount'])->toBe(2000)
        ->and($overview['heldForRefund']['count'])->toBe(0);
});

test('with no payout destination the held line uses the balance currency, and pending balances leave held money out', function () {
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->create()->id]);
    $free = rreEarningFor($counsellor, 1000);
    $refunding = rreEarningFor($counsellor, 2000);
    rreRefund($refunding->transaction, RefundStatusEnum::processing->value);

    $overview = GetCounsellorPayoutOverviewAction::new()->execute($counsellor, withPendingBalances: true);

    expect($overview['currency'])->toBe('GHS')
        ->and($overview['availableAmount'])->toBe(1000)
        ->and($overview['heldForRefund'])->toBe(['count' => 1, 'amount' => 2000, 'currency' => 'GHS'])
        ->and($overview['pendingBalances'])->toBe([['currency' => 'GHS', 'amount' => 1000, 'earnings' => 1, 'withdrawable' => false]]);

    // Everything pending is held: the balance still names its currency and says why it is empty.
    $free->update(['status' => CounsellorEarningStatusEnum::reversed->value]);
    $overview = GetCounsellorPayoutOverviewAction::new()->execute($counsellor, withPendingBalances: true);

    expect($overview['currency'])->toBe('GHS')
        ->and($overview['availableAmount'])->toBe(0)
        ->and($overview['heldForRefund']['amount'])->toBe(2000)
        ->and($overview['pendingBalances'])->toBe([]);
});

function rreEarningFor(Counsellor $counsellor, int $netAmount): CounsellorEarning
{
    $earning = rreClientPaidEarning();
    $earning->update(['counsellor_id' => $counsellor->id, 'net_amount' => $netAmount, 'currency' => 'GHS']);

    return $earning;
}

function rreSuspend(User $user): Suspension
{
    $client = User::factory()->create();
    $report = new Report(['description' => 'Seeded for the test.']);
    $report->addedby()->associate($client);
    $report->reportable()->associate($user);
    $report->save();

    return Suspension::create([
        'user_id' => $user->id,
        'report_id' => $report->id,
        'scope' => SuspensionScopeEnum::counsellor->value,
        'starts_at' => now()->subMinute(),
        'public_reason' => 'Seeded for the test.',
    ]);
}
