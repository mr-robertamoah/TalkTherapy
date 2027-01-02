<?php

use App\Actions\GroupTherapy\GetGroupSessionPaymentRosterAction;
use App\Actions\Transaction\RecordRefundStatusAction;
use App\Actions\Transaction\RecordTransactionStatusAction;
use App\Enums\CounsellorGroupTherapyStateEnum;
use App\Enums\NotificationCategoryEnum;
use App\Enums\OrganizationAdminRoleEnum;
use App\Enums\OrganizationCounsellorCompensationTypeEnum;
use App\Enums\OrganizationMemberStatusEnum;
use App\Enums\RefundStatusEnum;
use App\Enums\RefundStatusSourceEnum;
use App\Enums\TransactionStatusEnum;
use App\Enums\TransactionStatusSourceEnum;
use App\Listeners\ApplyNotificationChoices;
use App\Models\Administrator;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\Guardianship;
use App\Models\Organization;
use App\Models\OrganizationCounsellor;
use App\Models\OrganizationCounsellorCompensation;
use App\Models\Refund;
use App\Models\Request as ModelsRequest;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use App\Notifications\PaymentForWardConfirmedNotification;
use App\Notifications\PaymentForYouRefundedNotification;
use App\Notifications\PaymentMadeForYouNotification;
use App\Notifications\PaymentRefundedAfterPriceChangeNotification;
use App\Notifications\RefundFailedNotification;
use App\Notifications\RefundRequestRejectedNotification;
use App\Notifications\RefundSucceededNotification;
use App\Support\GuardianPayment;
use App\Support\NotificationCategories;
use App\Support\PaymentSubjectLabel;
use App\Support\SimulatedPayments;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;

// SCRUM-621 (SCRUM-593 M3): what happens around a payment a guardian made for their minor ward's place -- the ward is
// told and the guardian confirmed (nobody else), only the payer may ask for its refund (also once the guardianship has
// ended -- the decision in this milestone), the ward is told when it is refunded, administrators see both people on a
// refund, and no counsellor, member or organisation view changes with who paid. Helpers are file-local and
// gpn-prefixed (--parallel).

beforeEach(function () {
    Notification::fake();
    Http::fake();
    config(['services.paystack.secret_key' => 'gpn_secret', 'services.paystack.public_key' => 'pk_test_gpn', 'payments.simulated' => true]);
});

function gpnWard(): User
{
    return User::factory()->create(['dob' => now()->subYears(14)->toDateString(), 'firstName' => 'Kojo', 'lastName' => 'Gpnward', 'email_verified_at' => now()]);
}

function gpnGuardianOf(User $ward, string $first = 'Efua'): User
{
    $guardian = User::factory()->adult()->create(['firstName' => $first, 'lastName' => 'Gpnguardian', 'username' => 'gpn_'.strtolower($first).'_'.fake()->unique()->numerify('####'), 'email_verified_at' => now()]);
    Guardianship::query()->create(['guardian_id' => $guardian->id, 'ward_id' => $ward->id]);

    return $guardian;
}

// A counsellor whose provider organisation (with an owner) takes a 20% share of their earnings.
function gpnCounsellor(): array
{
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id, 'name' => 'Dr Gpn Counsellor']);
    $provider = Organization::factory()->create(['is_provider' => true, 'is_consumer' => false, 'verified_at' => now()->subMonth()]);
    $owner = User::factory()->adult()->create();
    $provider->admins()->attach($owner->id, ['role' => OrganizationAdminRoleEnum::owner->value]);
    OrganizationCounsellorCompensation::factory()->create([
        'organization_counsellor_id' => OrganizationCounsellor::query()->create([
            'organization_id' => $provider->id, 'counsellor_id' => $counsellor->id, 'status' => 'ACTIVE', 'source' => 'INVITED',
        ])->id,
        'type' => OrganizationCounsellorCompensationTypeEnum::free->value,
        'revenue_share_bps' => 2000,
        'effective_from' => now()->subWeek(),
    ]);

    return [$counsellor, $provider, $owner];
}

function gpnTherapy(User $client, ?Counsellor $counsellor = null): Therapy
{
    return Therapy::factory()->create([
        'addedby_type' => User::class, 'addedby_id' => $client->id, 'counsellor_id' => ($counsellor ?? gpnCounsellor()[0])->id,
        'public' => false, 'payment_type' => 'PAID', 'session_type' => 'PERIODIC', 'status' => 'IN_SESSION', 'max_sessions' => 5,
        'name' => 'Gpn private therapy name',
        'payment_data' => ['per' => 'PER_THERAPY', 'amount' => 150, 'currency' => 'GHS', 'inPersonAmount' => 0, 'strictPaymentGate' => true],
    ]);
}

function gpnGroup(string $per, User ...$members): GroupTherapy
{
    [$counsellor] = gpnCounsellor();
    $group = GroupTherapy::factory()->create([
        'addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id, 'public' => true, 'payment_type' => 'PAID',
        'payment_data' => ['per' => $per, 'amount' => 100, 'currency' => 'GHS', 'shareEqually' => true, 'strictPaymentGate' => true],
    ]);
    $group->counsellors()->attach($counsellor->id, ['state' => CounsellorGroupTherapyStateEnum::active->value, 'role' => 'NORMAL']);
    foreach ($members as $member) {
        $group->users()->attach($member->id, ['anonymous' => false]);
    }

    return $group;
}

// A simulated checkout through the real route and its callback, as the browser would.
function gpnCheckout(User $payer, string $route, array $parameters, ?User $ward = null): Transaction
{
    $authorizationUrl = test()->actingAs($payer)->postJson(route($route, $parameters), $ward ? ['wardId' => $ward->id] : [])
        ->assertOk()
        ->json('authorizationUrl');
    test()->actingAs($payer)->get($authorizationUrl)->assertRedirect();

    return Transaction::query()->where('payer_id', $payer->id)->latest('id')->firstOrFail();
}

function gpnPaidTherapy(): array
{
    $ward = gpnWard();
    $guardian = gpnGuardianOf($ward);
    $therapy = gpnTherapy($ward);

    return [$ward, $guardian, $therapy, gpnCheckout($guardian, 'transactions.initiate.therapy', ['therapyId' => $therapy->id], $ward)];
}

function gpnAdmin(): User
{
    return User::factory()->adult()->has(Administrator::factory())->create();
}

function gpnAskRefund(User $asker, Transaction $transaction): TestResponse
{
    return test()->actingAs($asker)->postJson(route('transactions.refund_request.store', ['transactionId' => $transaction->id]), ['reason' => 'gpn: the session did not happen']);
}

// The refund a guardian asked for, approved by an administrator (simulated: completes at once).
function gpnRefundApproved(User $guardian, Transaction $transaction): Refund
{
    gpnAskRefund($guardian, $transaction)->assertOk();
    $request = ModelsRequest::query()->where('for_type', Transaction::class)->where('for_id', $transaction->id)->sole();
    test()->actingAs(gpnAdmin())->postJson(route('requests.respond', ['requestId' => $request->id]), ['response' => 'accepted', 'reason' => 'gpn: checked'])->assertStatus(201);

    return Refund::query()->where('transaction_id', $transaction->id)->sole();
}

// The one $class notification sent to $notifiable, and what it shows: its email's subject and lines, and its centre
// entry built from its saved data as the centre would.
function gpnNotice(User $notifiable, string $class): array
{
    $sent = Notification::sent($notifiable, $class);
    expect($sent)->toHaveCount(1);
    $notice = $sent->first();
    $mail = $notice->toMail($notifiable);
    $data = $notice->toArray($notifiable);

    return [
        'data' => $data,
        'mail' => $mail->subject.' | '.implode(' ', $mail->introLines),
        'entry' => $class::present(json_decode(json_encode($data), true)),
        'channels' => $notice->via($notifiable),
    ];
}

// --- the notices when a guardian pays -----------------------------------------------------------------------------------

test('when a guardian pays, the ward is told who paid and for what, the guardian gets a confirmation, and nobody else is told', function () {
    [$ward, $guardian, $therapy, $paid] = gpnPaidTherapy();
    $otherGuardian = gpnGuardianOf($ward, 'Yaw');
    $label = PaymentSubjectLabel::forSubject($therapy->fresh());
    $receiptLabel = PaymentSubjectLabel::forReceipt($therapy->fresh());

    expect($paid->status)->toBe(TransactionStatusEnum::success->value)
        ->and($label)->toContain('Dr Gpn Counsellor');

    // Only ids are saved; the centre's entry uses the full label, the email the receipt's (no counsellor).
    $toWard = gpnNotice($ward, PaymentMadeForYouNotification::class);
    expect($toWard['data'])->toBe(['transactionId' => $paid->id, 'simulated' => true])
        ->and($toWard['channels'])->toBe(['database', 'mail'])
        ->and($toWard['mail'])->toContain("Your guardian {$guardian->name} paid GHS 150.00 for {$receiptLabel}.")->not->toContain('Dr Gpn Counsellor')
        ->and($toWard['entry']->title)->toBe("Your guardian {$guardian->name} paid for {$label}")
        ->and($toWard['entry']->url)->toBe(route('payments'));

    $toGuardian = gpnNotice($guardian, PaymentForWardConfirmedNotification::class);
    expect($toGuardian['data'])->toBe(['transactionId' => $paid->id, 'simulated' => true])
        ->and($toGuardian['mail'])->toContain("You paid GHS 150.00 for {$ward->name}'s place: {$receiptLabel} (reference \"{$paid->reference}\").")->not->toContain('Dr Gpn Counsellor')
        ->and($toGuardian['entry']->title)->toBe("You paid for {$ward->name}'s place")
        ->and($toGuardian['entry']->message)->toStartWith("{$label}. ");

    // The other guardian, the counsellor and the provider organisation are told nothing; the ward no confirmation of
    // their own, the guardian no "paid for you".
    foreach ([$otherGuardian, $therapy->counsellor->user] as $someoneElse) {
        Notification::assertNotSentTo($someoneElse, PaymentMadeForYouNotification::class);
        Notification::assertNotSentTo($someoneElse, PaymentForWardConfirmedNotification::class);
    }
    Notification::assertCount(2);
});

test('each notice is sent once: a second success for the same payment sends nothing new', function () {
    [, , , $paid] = gpnPaidTherapy();

    RecordTransactionStatusAction::new()->execute($paid->fresh(), TransactionStatusEnum::success->value, TransactionStatusSourceEnum::webhook->value);

    Notification::assertCount(2);
});

test('a ward who switched off payment emails gets the notice in the app only; an unverified email gets no mail', function (Closure $setUp) {
    $ward = gpnWard();
    $setUp($ward);
    $guardian = gpnGuardianOf($ward);
    gpnCheckout($guardian, 'transactions.initiate.therapy', ['therapyId' => gpnTherapy($ward)->id], $ward);

    $ward = $ward->fresh();
    $notice = Notification::sent($ward, PaymentMadeForYouNotification::class)->sole();
    // What would go out: its channels, less any the person's choices stop (ApplyNotificationChoices, as when delivered).
    $delivered = collect($notice->via($ward))
        ->reject(fn (string $channel) => (new ApplyNotificationChoices)->handle(new NotificationSending($ward, $notice, $channel)) === false)
        ->values()->all();

    expect($delivered)->toBe(['database']);
})->with([
    'payment emails switched off' => [fn (User $ward) => $ward->forceFill(['notification_channels' => [NotificationCategoryEnum::payments->value => ['mail' => false]]])->save()],
    'email not verified' => [fn (User $ward) => $ward->forceFill(['email_verified_at' => null])->save()],
]);

test('a deleted guardian\'s payment: the ward is told without a name, and the deleted account gets no confirmation', function () {
    config(['payments.simulated' => false]);
    $ward = gpnWard();
    $guardian = gpnGuardianOf($ward);
    gpnGuardianOf($ward, 'Yaw');
    $pending = Transaction::factory()->create([
        'for_type' => Therapy::class, 'for_id' => gpnTherapy($ward)->id, 'user_id' => $ward->id, 'payer_id' => $guardian->id,
        'status' => TransactionStatusEnum::pending->value, 'amount' => 15000, 'currency' => 'GHS',
    ]);
    $guardian->delete();

    RecordTransactionStatusAction::new()->execute($pending, TransactionStatusEnum::success->value, TransactionStatusSourceEnum::webhook->value);

    $toWard = gpnNotice($ward, PaymentMadeForYouNotification::class);
    expect($toWard['mail'])->toContain('Your guardian paid GHS 150.00')->not->toContain($guardian->name)
        ->and($toWard['entry']->title)->toStartWith('Your guardian paid for ');
    Notification::assertNotSentTo($guardian, PaymentForWardConfirmedNotification::class);
});

test('the centre\'s entries follow the live records: erased accounts are never named, and the guardian\'s stops naming the ward once the guardianship ends', function () {
    [$ward, $guardian, $therapy] = gpnPaidTherapy();
    gpnGuardianOf($ward, 'Yaw');
    $wardEntry = fn () => PaymentMadeForYouNotification::present(Notification::sent($ward, PaymentMadeForYouNotification::class)->sole()->toArray($ward));
    $guardianEntry = fn () => PaymentForWardConfirmedNotification::present(Notification::sent($guardian, PaymentForWardConfirmedNotification::class)->sole()->toArray($guardian));

    expect($guardianEntry()->title)->toBe("You paid for {$ward->name}'s place");

    // The guardianship ends: nameless, with the receipt's label (no counsellor).
    Guardianship::query()->where('guardian_id', $guardian->id)->delete();
    expect($guardianEntry()->title)->toBe("You paid for a former ward's place")
        ->and($guardianEntry()->message)->toStartWith(PaymentSubjectLabel::forReceipt($therapy->fresh()).'.')
        ->and($guardianEntry()->message)->not->toContain('Dr Gpn Counsellor');

    // The guardian's account is erased: the ward's entry names no one.
    $name = $guardian->name;
    $guardian->forceFill(['anonymised_at' => now()])->save();
    $guardian->delete();
    expect($wardEntry()->title)->toStartWith('Your guardian paid for ')->not->toContain($name);
});

test('the guardian\'s entry never names an erased ward', function () {
    [$ward, $guardian] = gpnPaidTherapy();
    $name = $ward->name;
    $ward->forceFill(['anonymised_at' => now()])->save();
    $ward->delete();

    $entry = PaymentForWardConfirmedNotification::present(Notification::sent($guardian, PaymentForWardConfirmedNotification::class)->sole()->toArray($guardian));

    expect($entry->title)->toBe("You paid for a former ward's place")->not->toContain($name);
});

test('a name is kept on one line in the emails', function () {
    [$ward, $guardian] = gpnPaidTherapy();
    $guardian->forceFill(['firstName' => "# Heading\nline"])->save();

    expect(gpnNotice($ward, PaymentMadeForYouNotification::class)['mail'])->not->toContain("\n");
});

test('a guardian paying for a group place sends the same two notices, naming the group by its start date', function () {
    $ward = gpnWard();
    $guardian = gpnGuardianOf($ward);
    $member = User::factory()->adult()->create();
    $group = gpnGroup('PER_THERAPY', $ward, $member);

    gpnCheckout($guardian, 'transactions.initiate.group_therapy', ['groupTherapyId' => $group->id], $ward);

    $label = PaymentSubjectLabel::forSubject($group->fresh());
    expect(gpnNotice($ward, PaymentMadeForYouNotification::class)['entry']->title)->toEndWith($label)
        ->and(gpnNotice($guardian, PaymentForWardConfirmedNotification::class)['entry']->message)->toStartWith($label);
    Notification::assertNotSentTo($member, PaymentMadeForYouNotification::class);
    Notification::assertNotSentTo($group->counsellors()->first()->user, PaymentMadeForYouNotification::class);
});

test('the ward paying for themselves sends neither notice', function () {
    $ward = gpnWard();
    gpnGuardianOf($ward);
    $therapy = gpnTherapy($ward);

    gpnCheckout($ward, 'transactions.initiate.therapy', ['therapyId' => $therapy->id]);

    Notification::assertNothingSent();
});

test('a payment refused automatically tells the guardian it is being refunded, and the ward nothing', function () {
    config(['payments.simulated' => false]);
    $ward = gpnWard();
    $guardian = gpnGuardianOf($ward);
    $therapy = gpnTherapy($ward);
    Transaction::factory()->create([
        'for_type' => Therapy::class, 'for_id' => $therapy->id, 'user_id' => $ward->id, 'payer_id' => $ward->id,
        'status' => TransactionStatusEnum::success->value, 'amount' => 15000, 'currency' => 'GHS',
    ]);
    $guardians = Transaction::factory()->create([
        'for_type' => Therapy::class, 'for_id' => $therapy->id, 'user_id' => $ward->id, 'payer_id' => $guardian->id,
        'status' => TransactionStatusEnum::pending->value, 'amount' => 15000, 'currency' => 'GHS',
    ]);
    Bus::fake();

    expect(RecordTransactionStatusAction::new()->execute($guardians, TransactionStatusEnum::success->value, TransactionStatusSourceEnum::webhook->value)->status)
        ->toBe(TransactionStatusEnum::alreadyPaid->value);

    Notification::assertSentTo($guardian, PaymentRefundedAfterPriceChangeNotification::class);
    Notification::assertNotSentTo($ward, PaymentMadeForYouNotification::class);
    Notification::assertNotSentTo($ward, PaymentRefundedAfterPriceChangeNotification::class);
    Notification::assertNotSentTo($guardian, PaymentForWardConfirmedNotification::class);
});

test('a guardian whose guardianship ended mid-checkout is confirmed without the ward\'s or the counsellor\'s name; the ward is still told', function (string $change) {
    config(['payments.simulated' => false]);
    $ward = gpnWard();
    $guardian = gpnGuardianOf($ward);
    gpnGuardianOf($ward, 'Yaw'); // another, so the ward isn't paused either way
    $therapy = gpnTherapy($ward);
    $pending = Transaction::factory()->create([
        'for_type' => Therapy::class, 'for_id' => $therapy->id, 'user_id' => $ward->id, 'payer_id' => $guardian->id,
        'status' => TransactionStatusEnum::pending->value, 'amount' => 15000, 'currency' => 'GHS',
    ]);

    $change === 'guardianship ended'
        ? Guardianship::query()->where('guardian_id', $guardian->id)->delete()
        : $ward->forceFill(['dob' => now()->subYears(18)->subDay()->toDateString()])->save();

    RecordTransactionStatusAction::new()->execute($pending, TransactionStatusEnum::success->value, TransactionStatusSourceEnum::webhook->value);

    $notice = gpnNotice($guardian, PaymentForWardConfirmedNotification::class);
    $text = $notice['mail'].' '.json_encode($notice['data']).' '.$notice['entry']->title.' '.$notice['entry']->message;

    expect($text)->toContain("a former ward's place")->toContain(PaymentSubjectLabel::forReceipt($therapy->fresh()))
        ->not->toContain($ward->name)->not->toContain('Dr Gpn Counsellor');
    Notification::assertSentTo($ward, PaymentMadeForYouNotification::class);
})->with(['guardianship ended' => ['guardianship ended'], 'ward turned 18' => ['ward turned 18']]);

test('the notices follow the person\'s payments notification choices', function () {
    expect(NotificationCategories::for(new PaymentMadeForYouNotification(new Transaction)))->toBe(NotificationCategoryEnum::payments)
        ->and(NotificationCategories::for(new PaymentForWardConfirmedNotification(new Transaction)))->toBe(NotificationCategoryEnum::payments)
        ->and(NotificationCategories::for(new PaymentForYouRefundedNotification(new Refund)))->toBe(NotificationCategoryEnum::payments);
});

test('a simulated payment\'s notices say so', function () {
    [$ward, $guardian] = gpnPaidTherapy();

    Notification::assertSentTo($ward, PaymentMadeForYouNotification::class, fn ($notice) => str_starts_with($notice->toMail($ward)->subject, '[Simulated] ')
        && str_contains(PaymentMadeForYouNotification::present($notice->toArray($ward))->message, SimulatedPayments::CENTER_NOTE));
    Notification::assertSentTo($guardian, PaymentForWardConfirmedNotification::class, fn ($notice) => str_starts_with($notice->toMail($guardian)->subject, '[Simulated] '));
});

// --- refunds: only the payer asks; the ward is told ----------------------------------------------------------------------

test('neither the ward nor another guardian may ask for a refund of a guardian\'s payment', function () {
    [$ward, , , $paid] = gpnPaidTherapy();
    $otherGuardian = gpnGuardianOf($ward, 'Yaw');

    gpnAskRefund($ward, $paid)->assertForbidden();
    gpnAskRefund($otherGuardian, $paid)->assertForbidden();

    expect(ModelsRequest::query()->where('for_type', Transaction::class)->where('for_id', $paid->id)->exists())->toBeFalse();
});

test('the guardian who paid may still ask for a refund once the guardianship has ended or the ward turned 18; it goes back to them and the ward is told', function (string $change) {
    [$ward, $guardian, $therapy, $paid] = gpnPaidTherapy();
    gpnGuardianOf($ward, 'Yaw');

    $change === 'guardianship ended'
        ? Guardianship::query()->where('guardian_id', $guardian->id)->delete()
        : $ward->forceFill(['dob' => now()->subYears(18)->subDay()->toDateString()])->save();

    $refund = gpnRefundApproved($guardian, $paid);

    expect($refund->fresh()->status)->toBe(RefundStatusEnum::success->value)
        ->and($refund->requested_by_id)->toBe($guardian->id);

    Notification::assertSentTo($guardian, RefundSucceededNotification::class, fn ($notice) => str_contains(implode(' ', $notice->toMail($guardian)->introLines), 'The access of the person you paid for is unaffected'));
    $toWard = gpnNotice($ward, PaymentForYouRefundedNotification::class);
    $receiptLabel = PaymentSubjectLabel::forReceipt($therapy->fresh());
    expect($toWard['data'])->toBe(['refundId' => $refund->id, 'transactionId' => $paid->id, 'simulated' => true])
        ->and($toWard['mail'])->toContain("The payment your guardian {$guardian->name} made for {$receiptLabel} (GHS 150.00) has been refunded to them.")
        ->toContain('unaffected')
        ->and($toWard['entry']->message)->toStartWith("Your guardian's payment for ".PaymentSubjectLabel::forSubject($therapy->fresh()).' was refunded to them.');

    // A second "refund succeeded" (a replayed webhook) sends nothing new.
    RecordRefundStatusAction::new()->execute($refund->fresh(), RefundStatusEnum::success->value, RefundStatusSourceEnum::webhook->value);
    Notification::assertSentToTimes($ward, PaymentForYouRefundedNotification::class, 1);
    Notification::assertNotSentTo($ward, RefundSucceededNotification::class);
})->with(['guardianship ended' => ['guardianship ended'], 'ward turned 18' => ['ward turned 18']]);

test('a refund of the ward\'s own payment, or of an automatically refused one, doesn\'t send the "paid for you" refund notice', function () {
    $ward = gpnWard();
    gpnGuardianOf($ward);
    $therapy = gpnTherapy($ward);
    $own = gpnCheckout($ward, 'transactions.initiate.therapy', ['therapyId' => $therapy->id]);

    gpnRefundApproved($ward, $own);

    Notification::assertSentTo($ward, RefundSucceededNotification::class);
    Notification::assertNotSentTo($ward, PaymentForYouRefundedNotification::class);

    // A guardian's payment refused as already paid, refunded automatically.
    $guardian = gpnGuardianOf($ward, 'Yaw');
    $refused = Transaction::factory()->create([
        'for_type' => Therapy::class, 'for_id' => $therapy->id, 'user_id' => $ward->id, 'payer_id' => $guardian->id,
        'status' => TransactionStatusEnum::alreadyPaid->value, 'amount' => 15000, 'currency' => 'GHS', 'is_simulated' => true,
    ]);
    $refund = $refused->refunds()->create([
        'reference' => 'sim_gpn_refund', 'amount' => 15000, 'currency' => 'GHS', 'status' => RefundStatusEnum::processing->value,
        'requested_by_id' => $guardian->id, 'is_simulated' => true,
    ]);
    RecordRefundStatusAction::new()->execute($refund, RefundStatusEnum::success->value, RefundStatusSourceEnum::webhook->value);

    Notification::assertNotSentTo($ward, PaymentForYouRefundedNotification::class);
});

test('a guardian\'s declined or failed refund speaks of the access of the person they paid for, not their own', function () {
    [, $guardian, , $paid] = gpnPaidTherapy();
    gpnAskRefund($guardian, $paid)->assertOk();
    $request = ModelsRequest::query()->where('for_type', Transaction::class)->where('for_id', $paid->id)->sole();
    $this->actingAs(gpnAdmin())->postJson(route('requests.respond', ['requestId' => $request->id]), ['response' => 'rejected', 'reason' => 'gpn: the session took place'])->assertStatus(201);

    $failed = $paid->refunds()->create([
        'reference' => 'sim_gpn_failed_words', 'amount' => 15000, 'currency' => 'GHS', 'status' => RefundStatusEnum::processing->value,
        'requested_by_id' => $guardian->id, 'is_simulated' => true,
    ]);
    RecordRefundStatusAction::new()->execute($failed, RefundStatusEnum::failed->value, RefundStatusSourceEnum::webhook->value);

    foreach ([RefundRequestRejectedNotification::class, RefundFailedNotification::class] as $class) {
        $notice = gpnNotice($guardian, $class);
        expect($notice['mail'].' '.$notice['entry']->message)->toContain('The access of the person you paid for is unaffected')
            ->not->toContain('your therapy');
    }
});

// --- administrators see both people -------------------------------------------------------------------------------------

test('the admin refund list shows who paid and whose place it was, for a request and for a failed refund', function () {
    [$ward, $guardian, , $paid] = gpnPaidTherapy();
    gpnAskRefund($guardian, $paid)->assertOk();
    $failed = $paid->refunds()->create([
        'reference' => 'sim_gpn_failed', 'amount' => 15000, 'currency' => 'GHS', 'status' => RefundStatusEnum::failed->value,
        'requested_by_id' => $guardian->id, 'is_simulated' => true,
    ]);
    // A deleted ward is still named to administrators.
    $ward->delete();

    $props = $this->actingAs(gpnAdmin())->get(route('administrator.refund_requests'))->assertOk()->viewData('page')['props'];
    $request = $props['simulatedRefundRequests']['data'][0];
    $failedRow = collect($props['simulatedFailedRefunds']['data'])->firstWhere('id', $failed->id);

    expect($request['from'])->toMatchArray(['id' => $guardian->id, 'fullName' => $guardian->name])
        ->and($request['transaction']['paidFor'])->toBe(['id' => $ward->id, 'fullName' => $ward->name, 'username' => $ward->username, 'isUser' => true])
        ->and($failedRow['from']['id'])->toBe($guardian->id)
        ->and($failedRow['paidFor']['id'])->toBe($ward->id);
});

test('the admin refund list shows no "paid for" on a refund of the client\'s own payment', function () {
    $ward = User::factory()->adult()->create();
    $therapy = gpnTherapy($ward);
    $own = gpnCheckout($ward, 'transactions.initiate.therapy', ['therapyId' => $therapy->id]);
    gpnAskRefund($ward, $own)->assertOk();

    $props = $this->actingAs(gpnAdmin())->get(route('administrator.refund_requests'))->assertOk()->viewData('page')['props'];

    expect($props['simulatedRefundRequests']['data'][0]['transaction']['paidFor'])->toBeNull();
});

test('an administrator involved in the payment sees only that the refund exists, with no "paid for", on both lists', function () {
    [$ward, $guardian, , $paid] = gpnPaidTherapy();
    $involved = gpnGuardianOf($ward, 'Yaw');
    $involved->administrator()->save(Administrator::factory()->make());
    gpnAskRefund($guardian, $paid)->assertOk();
    $failed = $paid->refunds()->create([
        'reference' => 'sim_gpn_failed_involved', 'amount' => 15000, 'currency' => 'GHS', 'status' => RefundStatusEnum::failed->value,
        'requested_by_id' => $guardian->id, 'is_simulated' => true,
    ]);

    $props = $this->actingAs($involved->fresh())->get(route('administrator.refund_requests'))->assertOk()->viewData('page')['props'];
    $request = $props['simulatedRefundRequests']['data'][0];
    $failedRow = collect($props['simulatedFailedRefunds']['data'])->firstWhere('id', $failed->id);

    expect($request)->toMatchArray(['involved' => true])->not->toHaveKey('transaction')
        ->and($failedRow)->toBe(['id' => $failed->id, 'involved' => true])
        ->and(json_encode($props['simulatedRefundRequests']).json_encode($props['simulatedFailedRefunds']))->not->toContain('paidFor')->not->toContain($ward->name);
});

test('the payment history and the notices agree on whether the payer still guards the ward', function (Closure $change) {
    [$ward, $guardian, , $paid] = gpnPaidTherapy();
    gpnGuardianOf($ward, 'Yaw');
    $change($guardian, $ward);

    $row = collect($this->actingAs($guardian->fresh())->get(route('payments'))->assertOk()->viewData('page')['props']['payments']['data'])->firstWhere('id', $paid->id);

    expect($row['paidForFormerWard'])->toBe(! GuardianPayment::payerStillGuards($paid->fresh()));
})->with([
    'still guarding' => [fn () => null],
    'the guardianship ended' => [fn (User $guardian) => Guardianship::query()->where('guardian_id', $guardian->id)->delete()],
    'the ward turned 18' => [fn (User $guardian, User $ward) => $ward->forceFill(['dob' => now()->subYears(18)->subDay()->toDateString()])->save()],
    'the ward\'s account was deleted' => [fn (User $guardian, User $ward) => $ward->delete()],
]);

// --- the ward's and guardians' payment lists ----------------------------------------------------------------------------

test('the guardian\'s read-only view of the ward\'s payments lists the guardian-paid row with who paid, to each guardian', function () {
    [$ward, $guardian, , $paid] = gpnPaidTherapy();
    $otherGuardian = gpnGuardianOf($ward, 'Yaw');
    $rows = fn (User $viewer) => collect($this->actingAs($viewer)->get(route('guardian.wards.payments', ['ward' => $ward->id]))->assertOk()
        ->viewData('page')['props']['payments']['data']);

    expect($rows($guardian)->firstWhere('id', $paid->id))->toMatchArray(['paidBy' => 'you', 'amount' => 15000])
        ->and($rows($otherGuardian)->firstWhere('id', $paid->id))->toMatchArray(['paidBy' => 'another_guardian', 'paidByName' => null, 'paidForName' => null, 'amount' => 15000])
        ->and(json_encode($rows($otherGuardian)->all()))->not->toContain($guardian->name)->not->toContain($guardian->username);
});

test('the payments page says it lists payments made for you too', function () {
    expect(__('payments.page.intro'))->toContain('payments made for you');
});

// --- no counsellor, member or organisation view changes with who paid ---------------------------------------------------

test('the counsellor\'s earnings page and CSV, and the provider organisation\'s revenue page, are the same whoever paid', function () {
    $this->freezeTime();
    config(['payments.organization_revenue_share.enabled' => true]);
    $this->withoutVite();
    [$ward, $guardian, $therapy, $paid] = gpnPaidTherapy();
    $counsellor = $therapy->counsellor;
    $provider = OrganizationCounsellor::query()->where('counsellor_id', $counsellor->id)->sole()->organization;
    $providerOwner = $provider->admins()->first();

    $seen = fn () => [
        $this->actingAs($counsellor->user)->get(route('counsellor.earnings', ['counsellorId' => $counsellor->id]))->assertOk()->viewData('page')['props'],
        $this->actingAs($counsellor->user)->get(route('counsellor.earnings.export', ['counsellorId' => $counsellor->id]))->assertOk()->streamedContent(),
        $this->actingAs($providerOwner)->get(route('organizations.revenue', ['organizationId' => $provider->id]))->assertOk()->viewData('page')['props'],
    ];
    $strip = fn (array $seen) => [collect($seen[0])->except(['auth', 'errors', 'flash', 'ziggy'])->all(), $seen[1], collect($seen[2])->except(['auth', 'errors', 'flash', 'ziggy'])->all()];

    $paidByGuardian = $seen();
    $paid->forceFill(['payer_id' => $ward->id])->saveQuietly();

    expect($strip($paidByGuardian))->toEqual($strip($seen()));

    $text = json_encode($paidByGuardian);
    expect($text)->not->toContain($guardian->name)->not->toContain($guardian->username)->not->toContain($guardian->email)
        ->and($text)->not->toContain('"paidBy"')->not->toContain('paidByName');
});

test('the ward\'s organisation\'s reconciliation lists and CSV never carry a guardian\'s payment', function () {
    [$ward, $guardian, , $paid] = gpnPaidTherapy();
    $organization = Organization::factory()->create(['is_consumer' => true, 'verified_at' => now()]);
    $owner = User::factory()->adult()->create();
    $organization->admins()->attach($owner->id, ['role' => OrganizationAdminRoleEnum::owner->value]);
    $organization->members()->create(['user_id' => $ward->id, 'status' => OrganizationMemberStatusEnum::active->value, 'source' => 'INVITED']);

    // One of its own charges for the ward, so the lists aren't simply empty.
    $charge = Transaction::factory()->create([
        'for_type' => Therapy::class, 'for_id' => gpnTherapy($ward)->id, 'user_id' => $ward->id, 'organization_id' => $organization->id,
        'reference' => 'org_charge_gpn_visible', 'amount' => 10000, 'currency' => 'GHS', 'status' => TransactionStatusEnum::success->value,
    ]);

    $transactions = $this->actingAs($owner)->getJson(route('organizations.reconciliation.transactions', ['organizationId' => $organization->id]))->assertOk()->json();
    $csv = $this->actingAs($owner)->get(route('organizations.reconciliation.export', ['organizationId' => $organization->id, 'section' => 'charges']))->assertOk()->getContent();

    expect(json_encode($transactions))->toContain($charge->reference)
        // The CSV has no references: its one row is the organisation's charge (100.00), never the guardian's (150.00).
        ->and(substr_count(trim($csv), "\n"))->toBe(1)
        ->and($csv)->toContain(',100.00,')->not->toContain('150.00')
        ->and(json_encode($transactions).$csv)->not->toContain($paid->reference)->not->toContain($guardian->name)->not->toContain($guardian->username);
});

test('a per-session group\'s payment roster is the same to its counsellor whoever paid, and refused to a member either way', function () {
    $this->freezeTime();
    $ward = gpnWard();
    $guardian = gpnGuardianOf($ward);
    $member = User::factory()->adult()->create();
    $group = gpnGroup('PER_SESSION', $ward, $member);
    $session = Session::factory()->create(['for_type' => GroupTherapy::class, 'for_id' => $group->id, 'payment_type' => 'PAID', 'type' => 'ONLINE', 'start_time' => now()->addDay(), 'end_time' => now()->addDay()->addHour()]);
    $paid = gpnCheckout($guardian, 'transactions.initiate.session', ['sessionId' => $session->id], $ward);
    $counsellorUser = $group->counsellors()->first()->user;
    $roster = fn (?User $viewer) => rescue(fn () => json_decode(json_encode(GetGroupSessionPaymentRosterAction::new()->execute($group->fresh(), $viewer)->toArray()), true), 'refused', report: false);

    $byGuardian = [$roster($counsellorUser), $roster($member)];
    $paid->forceFill(['payer_id' => $ward->id])->saveQuietly();

    expect([$roster($counsellorUser), $roster($member)])->toBe($byGuardian)
        ->and($byGuardian[0])->not->toBe('refused')
        // The roster is for the group's counsellors only: a member is refused, whoever paid.
        ->and($byGuardian[1])->toBe('refused')
        ->and(json_encode($byGuardian))->not->toContain($guardian->name)->not->toContain($guardian->username);
});
