<?php

use App\Actions\Admin\GetAdminToDoCountsAction;
use App\Actions\PaymentHistory\GetPaymentReceiptAction;
use App\Actions\Request\RespondToRefundRequestAction;
use App\Actions\Transaction\AlertStuckRefundsAction;
use App\Actions\Transaction\LookUpRefundOutcomeAction;
use App\Actions\Transaction\RecordRefundStatusAction;
use App\Enums\AdministratorTypeEnum;
use App\Enums\CounsellorEarningStatusEnum;
use App\Enums\OrganizationAdminRoleEnum;
use App\Enums\OrganizationEarningStatusEnum;
use App\Enums\RefundStatusEnum;
use App\Enums\RefundStatusSourceEnum;
use App\Enums\RequestStatusEnum;
use App\Enums\StarSourceEnum;
use App\Enums\TherapyPaymentTypeEnum;
use App\Enums\TherapyPerPaymentEnum;
use App\Enums\TherapySessionTypeEnum;
use App\Enums\TherapyStatusEnum;
use App\Enums\TransactionStatusEnum;
use App\Http\Resources\TherapyResource;
use App\Jobs\ProcessRefundJob;
use App\Models\Administrator;
use App\Models\Counsellor;
use App\Models\CounsellorEarning;
use App\Models\Organization;
use App\Models\OrganizationEarning;
use App\Models\Refund;
use App\Models\Request as RefundRequest;
use App\Models\Session;
use App\Models\Star;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use App\Notifications\OrganizationFinancedTransactionRefundedNotification;
use App\Notifications\OrganizationShareRefundedAfterPayoutNotification;
use App\Notifications\RefundedEarningNeedsManualReviewNotification;
use App\Notifications\RefundExecutionFailedNotification;
use App\Notifications\RefundFailedNotification;
use App\Notifications\RefundRequestedNotification;
use App\Notifications\RefundRequestRejectedNotification;
use App\Notifications\RefundSucceededNotification;
use App\Services\Paystack\PaystackClient;
use App\Services\Paystack\SimulatedPaystackClient;
use App\Support\SimulatedPayments;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

// SCRUM-568 (SCRUM-561 M6): refunds of simulated payments -- the full process (ask, approve, complete) with no Paystack
// call, the usual follow-on effects (earnings reversed, stars taken back) on records that stay simulated, labelled
// notifications, and no administrator alerts or manual reviews for money that never moved. Helpers are file-local and
// smrf-prefixed (--parallel).

// Paystack answers a real refund "processed" -- for the real refunds here; nothing simulated may reach it.
beforeEach(function () {
    Notification::fake();
    Http::fake(['*' => Http::response(['status' => true, 'data' => ['id' => 9001, 'status' => 'processed']])]);
});

function smrfSwitch(bool $on): void
{
    config(['payments.simulated' => $on, 'services.paystack.secret_key' => 'sk_test_srf', 'services.paystack.public_key' => 'pk_test_srf']);
}

function smrfAdmin(): User
{
    return User::factory()->adult()->has(Administrator::factory()->state(['type' => AdministratorTypeEnum::super->value]))->create();
}

function smrfTherapy(): Therapy
{
    return Therapy::factory()->create([
        'addedby_type' => User::class,
        'addedby_id' => User::factory()->adult(),
        'counsellor_id' => Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id])->id,
        'session_type' => TherapySessionTypeEnum::once->value,
        'status' => TherapyStatusEnum::in_session->value,
        'payment_type' => TherapyPaymentTypeEnum::paid->value,
        'payment_data' => ['per' => TherapyPerPaymentEnum::therapy->value, 'amount' => 150, 'currency' => 'GHS', 'strictPaymentGate' => true],
    ]);
}

// The client pays for the therapy through the simulated checkout (no Paystack call).
function smrfSimulatedPayment(Therapy $therapy): Transaction
{
    $url = test()->actingAs($therapy->addedby)->postJson(route('transactions.initiate.therapy', ['therapyId' => $therapy->id]))
        ->assertOk()
        ->json('authorizationUrl');
    test()->actingAs($therapy->addedby)->get($url)->assertRedirect()->assertSessionHasNoErrors();

    return Transaction::query()->where('user_id', $therapy->addedby_id)->latest('id')->firstOrFail();
}

function smrfAsk(Transaction $transaction): RefundRequest
{
    test()->actingAs($transaction->user)
        ->postJson(route('transactions.refund_request.store', $transaction->id), ['reason' => 'I would like to try the refund.'])
        ->assertOk();

    return RefundRequest::query()->where('for_type', Transaction::class)->where('for_id', $transaction->id)->latest('id')->firstOrFail();
}

function smrfApprove(RefundRequest $request, ?User $admin = null): TestResponse
{
    return test()->actingAs($admin ?? smrfAdmin())
        ->postJson(route('requests.respond', ['requestId' => $request->id]), ['response' => 'accepted', 'reason' => 'Trying the refund flow.']);
}

// A session of the therapy, held, with the star it earned its counsellor.
function smrfStarredSession(Therapy $therapy): Star
{
    $session = Session::factory()->create(['for_type' => Therapy::class, 'for_id' => $therapy->id, 'payment_type' => TherapyPaymentTypeEnum::paid->value]);

    $star = (new Star)->forceFill([
        'type' => StarSourceEnum::sessionHeld->starType()->value,
        'source' => StarSourceEnum::sessionHeld,
        'award_key' => "session_held:{$session->id}",
    ]);
    $star->starred()->associate($therapy->counsellor);
    $star->starreable()->associate($session);
    $star->save();

    return $star;
}

// A successful payment for a therapy, real or simulated.
function smrfPayment(bool $simulated, array $attributes = []): Transaction
{
    $therapy = smrfTherapy();

    return Transaction::factory()->create([
        'for_type' => Therapy::class, 'for_id' => $therapy->id, 'user_id' => $therapy->addedby_id,
        'reference' => $simulated ? SimulatedPayments::identifier() : 'ref_'.Str::uuid(),
        'status' => TransactionStatusEnum::success->value, 'is_simulated' => $simulated, ...$attributes,
    ]);
}

function smrfSimulatedRefund(array $attributes = [], array $transaction = []): Refund
{
    $payment = smrfPayment(true, $transaction);

    return Refund::factory()->create([
        'transaction_id' => $payment->id, 'requested_by_id' => $payment->user_id, 'amount' => $payment->amount,
        'currency' => $payment->currency, 'reference' => SimulatedPayments::identifier('refund_'), 'is_simulated' => true, ...$attributes,
    ]);
}

test('a simulated payment is refunded end to end -- asked, approved, completed -- with no Paystack call', function () {
    smrfSwitch(true);
    $therapy = smrfTherapy();
    $transaction = smrfSimulatedPayment($therapy);
    $star = smrfStarredSession($therapy);
    $admin = smrfAdmin();

    // Asked: the request waits for an administrator, who is told it is a simulated one.
    $request = smrfAsk($transaction);
    expect($request->status)->toBe(RequestStatusEnum::pending->value);
    Notification::assertSentTo($admin, RefundRequestedNotification::class, function ($notification) use ($admin) {
        return $notification->toArray($admin)['simulated'] === true
            // SCRUM-569 (M7): the one shared label.
            && str_starts_with($notification->toMail($admin)->subject, SimulatedPayments::MAIL_SUBJECT_PREFIX);
    });

    // Approved: the refund runs at once (the queue is sync here) and completes.
    smrfApprove($request, $admin)->assertStatus(201);

    $refund = Refund::query()->where('transaction_id', $transaction->id)->sole();
    expect($request->refresh()->status)->toBe(RequestStatusEnum::accepted->value)
        ->and($refund->is_simulated)->toBeTrue()
        ->and($refund->status)->toBe(RefundStatusEnum::success->value)
        ->and($refund->amount)->toBe($transaction->amount)
        ->and(SimulatedPayments::isSimulatedIdentifier($refund->reference))->toBeTrue()
        ->and(SimulatedPayments::isSimulatedIdentifier($refund->paystack_refund_id))->toBeTrue()
        ->and($refund->statusHistories()->orderBy('id')->pluck('status')->all())->toBe([RefundStatusEnum::pending->value, RefundStatusEnum::success->value])
        ->and($refund->statusHistories()->pluck('message')->all())->toContain(SimulatedPaystackClient::REFUND_RESPONSE);

    // The follow-on effects run as for a real refund, on records that stay simulated.
    $earnings = CounsellorEarning::query()->where('transaction_id', $transaction->id)->get();
    expect($earnings)->not->toBeEmpty()
        ->and($earnings->every(fn (CounsellorEarning $earning) => $earning->status === CounsellorEarningStatusEnum::reversed->value && $earning->is_simulated))->toBeTrue()
        ->and(Star::query()->whereKey($star->id)->exists())->toBeFalse();

    // The client is told, labelled.
    $client = $transaction->user;
    Notification::assertSentTo($client, RefundSucceededNotification::class, function ($notification) use ($client) {
        $mail = $notification->toMail($client);

        return $notification->toArray($client)['simulated'] === true
            && str_contains($mail->subject, 'Simulated')
            && in_array(SimulatedPayments::REFUND_NOTICE, $mail->introLines, true)
            && str_contains(RefundSucceededNotification::present($notification->toArray($client))->title, 'simulated');
    });

    // The receipt lists the refund, labelled.
    $html = view('pdf.receipt', GetPaymentReceiptAction::new()->execute($client, $transaction->id))->render();
    expect($html)->toContain(e(__('payments.receipt.pdf.simulated_refunds')))->toContain(e(__('payments.refund.SUCCESS')));

    Http::assertNothingSent();
});

test('a simulated refund shows its steps: pending once approved, then completed by the job -- even after the switch goes off', function () {
    smrfSwitch(true);
    $therapy = smrfTherapy();
    $transaction = smrfSimulatedPayment($therapy);
    $request = smrfAsk($transaction);

    Queue::fake();
    smrfApprove($request)->assertStatus(201);
    Queue::assertPushed(ProcessRefundJob::class);

    $refund = Refund::query()->where('transaction_id', $transaction->id)->sole();
    expect($refund->status)->toBe(RefundStatusEnum::pending->value)
        ->and($refund->is_simulated)->toBeTrue()
        ->and($refund->statusHistories()->sole()->message)->toContain('Simulated refund approved');

    // The record decides, not the switch: once it is off, the simulated refund still never reaches Paystack.
    smrfSwitch(false);
    (new ProcessRefundJob($refund->id))->handle();

    expect($refund->refresh()->status)->toBe(RefundStatusEnum::success->value);
    Http::assertNothingSent();
});

test('a real payment\'s refund cannot be approved while payments are simulated, and nothing is written or sent', function () {
    smrfSwitch(true);
    $transaction = smrfPayment(false);
    $request = smrfAsk($transaction);

    smrfApprove($request)
        ->assertStatus(409)
        ->assertJsonPath('error', RespondToRefundRequestAction::REAL_WHILE_SIMULATED);

    expect($request->refresh()->status)->toBe(RequestStatusEnum::pending->value)
        ->and(Refund::query()->exists())->toBeFalse();
    Http::assertNothingSent();

    // Once the switch is off it is approved and goes to Paystack as a real refund.
    smrfSwitch(false);

    smrfApprove($request)->assertStatus(201);

    expect(Refund::query()->sole())
        ->is_simulated->toBeFalse()
        ->status->toBe(RefundStatusEnum::success->value)
        ->and(SimulatedPayments::isSimulatedIdentifier(Refund::query()->sole()->reference))->toBeFalse();
    Http::assertSentCount(1);
});

test('the simulated client answers refunds like Paystack, only for simulated records, and never over HTTP', function () {
    $refund = smrfSimulatedRefund();
    $client = PaystackClient::for(true);

    $answer = $client->refundTransaction(['transaction' => $refund->transaction->reference]);
    expect($answer['data'])
        ->status->toBe('processed')
        ->amount->toBe($refund->transaction->amount)
        ->transaction_reference->toBe($refund->transaction->reference)
        ->and(SimulatedPayments::isSimulatedIdentifier($answer['data']['id']))->toBeTrue();

    // A real reference, or a simulated-looking one no simulated payment has, is refused.
    expect(fn () => $client->refundTransaction(['transaction' => 'ref_real']))->toThrow(LogicException::class)
        ->and(fn () => $client->refundTransaction(['transaction' => SimulatedPayments::identifier()]))->toThrow(LogicException::class)
        ->and(fn () => $client->fetchRefund('9001'))->toThrow(LogicException::class)
        ->and(fn () => $client->fetchRefund(SimulatedPayments::identifier()))->toThrow(LogicException::class);

    // A simulated refund with an id is looked up through the simulated client, with a definite answer.
    $refund->update(['paystack_refund_id' => $answer['data']['id'], 'status' => RefundStatusEnum::processing->value]);
    $lookup = LookUpRefundOutcomeAction::new()->execute($refund->refresh());
    expect($lookup)->not->toBeNull()
        ->and(LookUpRefundOutcomeAction::statusOf($lookup))->toBe(RefundStatusEnum::success->value);

    Http::assertNothingSent();
});

test('the stuck-refund alert skips a simulated refund: no lookup, no alert', function () {
    smrfAdmin();
    $refund = smrfSimulatedRefund(['status' => RefundStatusEnum::processing->value, 'paystack_refund_id' => SimulatedPayments::identifier(), 'created_at' => now()->subDays(30)]);

    expect(AlertStuckRefundsAction::new()->execute())->toBe(['resolved' => 0, 'alerted' => 0, 'stillStuck' => 0])
        ->and($refund->refresh()->stuck_alerted_at)->toBeNull()
        ->and($refund->status)->toBe(RefundStatusEnum::processing->value);
    Notification::assertNothingSent();
    Http::assertNothingSent();
});

test('a failed simulated refund tells the client, labelled, but no administrator -- and is not on their to-do list', function () {
    $admin = smrfAdmin();
    $refund = smrfSimulatedRefund(['status' => RefundStatusEnum::processing->value]);

    RecordRefundStatusAction::new()->execute($refund, RefundStatusEnum::failed->value, RefundStatusSourceEnum::initiate->value, 'Simulated failure');

    $client = $refund->requestedBy;
    Notification::assertSentTo($client, RefundFailedNotification::class, fn ($notification) => $notification->toArray($client)['simulated'] === true
        && str_contains($notification->toMail($client)->subject, 'Simulated'));
    Notification::assertNotSentTo($admin, RefundExecutionFailedNotification::class);

    Cache::flush();
    expect(collect(GetAdminToDoCountsAction::new()->execute($admin))->firstWhere('key', 'failedRefunds')['count'])->toBe(0);
});

test('a simulated refund after its earning was "paid out" is flagged but asks no administrator to review it', function () {
    $admin = smrfAdmin();
    $organization = Organization::factory()->create();
    $orgAdmin = User::factory()->adult()->create();
    $organization->admins()->attach($orgAdmin->id, ['role' => OrganizationAdminRoleEnum::admin->value]);
    $refund = smrfSimulatedRefund(['status' => RefundStatusEnum::processing->value], ['organization_id' => $organization->id]);
    $earning = CounsellorEarning::factory()->create([
        'transaction_id' => $refund->transaction_id, 'counsellor_id' => $refund->transaction->for->counsellor_id,
        'status' => CounsellorEarningStatusEnum::paidOut->value, 'is_simulated' => true,
    ]);

    RecordRefundStatusAction::new()->execute($refund, RefundStatusEnum::success->value, RefundStatusSourceEnum::initiate->value);

    expect($earning->refresh()->status)->toBe(CounsellorEarningStatusEnum::paidOut->value)
        ->and($earning->statusHistories()->where('message', 'like', 'Flagged for manual review%')->exists())->toBeTrue();
    Notification::assertNotSentTo($admin, RefundedEarningNeedsManualReviewNotification::class);
    Notification::assertSentTo($orgAdmin, OrganizationFinancedTransactionRefundedNotification::class, function ($notification) use ($orgAdmin) {
        $data = $notification->toArray($orgAdmin);

        return $data['simulated'] === true && $data['needsManualReview'] === true
            && str_contains($notification->toMail($orgAdmin)->subject, 'Simulated')
            && str_contains(OrganizationFinancedTransactionRefundedNotification::present($data)->title, 'simulated');
    });
});

test('a simulated refund after an organisation\'s share was "paid out" tells the organisation, labelled, and no administrator', function () {
    $admin = smrfAdmin();
    $provider = Organization::factory()->create(['verified_at' => now(), 'is_provider' => true]);
    $owner = User::factory()->adult()->create();
    $provider->admins()->attach($owner->id, ['role' => OrganizationAdminRoleEnum::owner->value]);
    $refund = smrfSimulatedRefund(['status' => RefundStatusEnum::processing->value]);
    $earning = CounsellorEarning::factory()->create([
        'transaction_id' => $refund->transaction_id, 'counsellor_id' => $refund->transaction->for->counsellor_id, 'is_simulated' => true,
    ]);
    $share = OrganizationEarning::factory()->create([
        'organization_id' => $provider->id, 'counsellor_earning_id' => $earning->id,
        'status' => OrganizationEarningStatusEnum::paidOut->value, 'is_simulated' => true,
    ]);

    RecordRefundStatusAction::new()->execute($refund, RefundStatusEnum::success->value, RefundStatusSourceEnum::initiate->value);

    expect($earning->refresh()->status)->toBe(CounsellorEarningStatusEnum::reversed->value)
        ->and($share->refresh()->status)->toBe(OrganizationEarningStatusEnum::paidOut->value);
    Notification::assertNotSentTo($admin, RefundedEarningNeedsManualReviewNotification::class);
    Notification::assertSentTo($owner, OrganizationShareRefundedAfterPayoutNotification::class, function ($notification) use ($owner) {
        $data = $notification->toArray($owner);
        $mail = $notification->toMail($owner);

        return $data['simulated'] === true
            && str_contains($mail->subject, 'Simulated')
            && ! in_array('This needs manual follow-up. The TalkTherapy team has been told.', $mail->introLines, true)
            && str_contains(OrganizationShareRefundedAfterPayoutNotification::present($data)->title, 'simulated');
    });
});

test('a real refund after its earning was paid out still asks the administrators to review it', function () {
    $admin = smrfAdmin();
    $payment = smrfPayment(false);
    $refund = Refund::factory()->create(['transaction_id' => $payment->id, 'amount' => $payment->amount, 'status' => RefundStatusEnum::processing->value]);
    CounsellorEarning::factory()->create(['transaction_id' => $payment->id, 'counsellor_id' => $payment->for->counsellor_id, 'status' => CounsellorEarningStatusEnum::paidOut->value]);

    RecordRefundStatusAction::new()->execute($refund, RefundStatusEnum::success->value, RefundStatusSourceEnum::webhook->value);

    Notification::assertSentTo($admin, RefundedEarningNeedsManualReviewNotification::class);
});

test('a declined simulated refund request is labelled for the client', function () {
    smrfSwitch(true);
    $transaction = smrfSimulatedPayment(smrfTherapy());
    $request = smrfAsk($transaction);

    test()->actingAs(smrfAdmin())
        ->postJson(route('requests.respond', ['requestId' => $request->id]), ['response' => 'rejected', 'reason' => 'Trying the decline.'])
        ->assertStatus(201);

    $client = $transaction->user;
    Notification::assertSentTo($client, RefundRequestRejectedNotification::class, fn ($notification) => $notification->toArray($client)['simulated'] === true
        && str_contains($notification->toMail($client)->subject, 'Simulated')
        && str_contains(RefundRequestRejectedNotification::present($notification->toArray($client))->title, 'simulated'));
    expect(Refund::query()->exists())->toBeFalse();
});

test('a refund\'s flag never comes from request data', function () {
    smrfSwitch(false);
    $transaction = smrfPayment(false);
    $request = smrfAsk($transaction);

    test()->actingAs(smrfAdmin())
        ->postJson(route('requests.respond', ['requestId' => $request->id]), ['response' => 'accepted', 'reason' => 'Real refund.', 'is_simulated' => true, 'isSimulated' => true])
        ->assertStatus(201);

    expect(Refund::query()->sole()->is_simulated)->toBeFalse();
});

// The viewer's TherapyResource, as their page gets it.
function smrfTherapyView(Therapy $therapy): array
{
    $request = Request::create('/');
    $request->setUserResolver(fn () => $therapy->addedby);

    return (new TherapyResource($therapy->fresh()))->toArray($request);
}

test('the refund labels follow the payment, not the switch: a real payment on a therapy shown as simulated stays real', function () {
    smrfSwitch(true);
    $real = smrfPayment(false);
    $simulated = smrfPayment(true);
    foreach ([$real, $simulated] as $payment) {
        Refund::factory()->create([
            'transaction_id' => $payment->id, 'requested_by_id' => $payment->user_id, 'amount' => $payment->amount,
            'status' => RefundStatusEnum::success->value, 'is_simulated' => $payment->is_simulated,
        ]);
    }

    $realView = smrfTherapyView($real->for);
    $simulatedView = smrfTherapyView($simulated->for);

    expect($realView['paymentsSimulated'])->toBeTrue()
        ->and($realView['refundStatus'])->toBe(RefundStatusEnum::success->value)
        ->and($realView['paymentIsSimulated'])->toBeFalse()
        ->and($realView['refundIsSimulated'])->toBeFalse()
        ->and($simulatedView['paymentIsSimulated'])->toBeTrue()
        ->and($simulatedView['refundIsSimulated'])->toBeTrue();
});

test('a simulated refund the simulated client refuses is recorded failed, not left pending -- the client told, no administrator', function () {
    $admin = smrfAdmin();
    // A simulated refund whose payment carries no simulated reference (a bad record): the simulated client refuses it.
    $refund = smrfSimulatedRefund(transaction: ['reference' => 'ref_'.Str::uuid()]);

    (new ProcessRefundJob($refund->id))->handle();

    expect($refund->refresh()->status)->toBe(RefundStatusEnum::failed->value)
        ->and($refund->statusHistories()->latest('id')->first()->message)->toContain('Simulated refund could not be completed');
    Notification::assertSentTo($refund->requestedBy, RefundFailedNotification::class);
    Notification::assertNotSentTo($admin, RefundExecutionFailedNotification::class);
    Http::assertNothingSent();
});

test('a real refund\'s notifications keep their stored data unchanged (no simulated key)', function () {
    $refund = Refund::factory()->create(['transaction_id' => smrfPayment(false)->id]);
    $user = $refund->requestedBy;

    expect((new RefundSucceededNotification($refund))->toArray($user))->not->toHaveKey('simulated')
        ->and((new RefundFailedNotification($refund))->toArray($user))->not->toHaveKey('simulated');
});
