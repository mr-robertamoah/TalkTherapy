<?php

use App\Actions\PaymentHistory\GetPaymentReceiptAction;
use App\Actions\Transaction\ChargeOrganizationForModelAction;
use App\Actions\Transaction\EnsureCanInitiateChargeAction;
use App\Actions\Transaction\InitiatePaystackChargeAction;
use App\Actions\Transaction\RecordTransactionStatusAction;
use App\Actions\Transaction\RequestRefundAction;
use App\Actions\Transaction\VerifyPaystackTransactionAction;
use App\Actions\User\GetYourDataAction;
use App\DTOs\TransactionDTO;
use App\Enums\CounsellorGroupTherapyStateEnum;
use App\Enums\TransactionStatusEnum;
use App\Enums\TransactionStatusSourceEnum;
use App\Exceptions\TransactionException;
use App\Models\Counsellor;
use App\Models\CounsellorEarning;
use App\Models\GroupTherapy;
use App\Models\Organization;
use App\Models\Refund;
use App\Models\Request as ModelsRequest;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use App\Notifications\PaymentRefundedAfterPriceChangeNotification;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

// SCRUM-619 (SCRUM-593 M1): a payment keeps the client whose place it buys in `user_id` (the beneficiary) and who paid
// in `payer_id`. Nobody but the client pays yet, so these tests build payer != beneficiary rows directly to pin each
// read to the right side, and check one payment per place now holds for 1:1 therapies and sessions too (ALREADY_PAID).
// Helpers are file-local and tpy-prefixed (--parallel).

beforeEach(function () {
    Notification::fake();
    config(['services.paystack.secret_key' => 'tpy_secret', 'payments.simulated' => false]);
});

function tpyTherapy(string $per = 'PER_THERAPY'): Therapy
{
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);

    return Therapy::factory()->create([
        'addedby_type' => User::class, 'addedby_id' => User::factory()->adult()->create()->id, 'counsellor_id' => $counsellor->id,
        'public' => false, 'payment_type' => 'PAID', 'session_type' => 'PERIODIC', 'status' => 'IN_SESSION', 'max_sessions' => 5,
        'payment_data' => ['per' => $per, 'amount' => 150, 'currency' => 'GHS', 'inPersonAmount' => 0],
    ]);
}

// A paid group (per therapy, shared by its one counsellor) with $members.
function tpyGroup(User ...$members): GroupTherapy
{
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
    $group = GroupTherapy::factory()->create([
        'addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id, 'public' => true, 'payment_type' => 'PAID',
        'payment_data' => ['per' => 'PER_THERAPY', 'amount' => 100, 'currency' => 'GHS', 'shareEqually' => true],
    ]);
    $group->counsellors()->attach($counsellor->id, ['state' => CounsellorGroupTherapyStateEnum::active->value, 'role' => 'NORMAL']);
    foreach ($members as $member) {
        $group->users()->attach($member->id, ['anonymous' => false]);
    }

    return $group;
}

function tpySession(Therapy $therapy): Session
{
    return Session::factory()->create([
        'for_type' => Therapy::class, 'for_id' => $therapy->id, 'addedby_type' => User::class, 'addedby_id' => $therapy->addedby_id,
        'payment_type' => 'PAID', 'type' => 'ONLINE',
    ]);
}

// A payment for $for's place belonging to $beneficiary, paid by $payer.
function tpyPayment(Therapy|GroupTherapy|Session $for, User $beneficiary, User $payer, string $status = 'SUCCESS', array $attributes = []): Transaction
{
    return Transaction::factory()->create([
        'for_type' => $for::class, 'for_id' => $for->id, 'user_id' => $beneficiary->id, 'payer_id' => $payer->id,
        'amount' => 15000, 'currency' => 'GHS', 'status' => $status, ...$attributes,
    ]);
}

// A payment refused for a price change $minutesAgo, as the app records it (its PRICE_CHANGED history row).
function tpyRefusedForPriceChange(Therapy $therapy, User $beneficiary, User $payer, int $minutesAgo): void
{
    tpyPayment($therapy, $beneficiary, $payer, 'PRICE_CHANGED')
        ->statusHistories()->create(['status' => 'PRICE_CHANGED', 'source' => 'WEBHOOK', 'message' => 'tpy'])
        ->forceFill(['created_at' => now()->subMinutes($minutesAgo)])->save();
}

function tpySucceed(Transaction $transaction): Transaction
{
    return RecordTransactionStatusAction::new()->execute($transaction, TransactionStatusEnum::success->value, TransactionStatusSourceEnum::webhook->value);
}

// --- the column and the model -----------------------------------------------------------------------------------------

test('a payment written without a payer is paid by its beneficiary; a given payer is kept', function () {
    $client = User::factory()->adult()->create();
    $guardian = User::factory()->adult()->create();

    $therapy = tpyTherapy();
    $own = Transaction::factory()->create(['for_type' => Therapy::class, 'for_id' => $therapy->id, 'user_id' => $client->id]);
    $byGuardian = tpyPayment($therapy, $client, $guardian);

    expect($own->fresh()->payer_id)->toBe($client->id)
        ->and($byGuardian->fresh()->payer_id)->toBe($guardian->id)
        ->and($byGuardian->payer->is($guardian))->toBeTrue()
        ->and($byGuardian->user->is($client))->toBeTrue()
        ->and(Transaction::query()->paidBy($guardian)->pluck('id')->all())->toBe([$byGuardian->id])
        ->and(Transaction::query()->paidBy($client)->pluck('id')->all())->toBe([$own->id]);
});

test('the migration fills in who paid every existing payment: its beneficiary', function () {
    $migration = require database_path('migrations/2027_01_11_000001_add_payer_id_to_transactions_table.php');
    $therapy = tpyTherapy();
    $clients = User::factory()->adult()->count(3)->create();
    $migration->down();

    foreach ($clients as $client) {
        DB::table('transactions')->insert([
            'for_type' => Therapy::class, 'for_id' => $therapy->id, 'user_id' => $client->id, 'reference' => 'tpy_'.$client->id,
            'amount' => 15000, 'currency' => 'GHS', 'status' => 'SUCCESS', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
    $migration->up();

    expect(DB::table('transactions')->orderBy('id')->get(['user_id', 'payer_id'])->map(fn ($row) => [(int) $row->user_id, (int) $row->payer_id])->all())
        ->toBe($clients->map(fn (User $client) => [$client->id, $client->id])->all());
});

test('who paid is never sent with a transaction', function () {
    $therapy = tpyTherapy();
    $transaction = tpyPayment($therapy, $therapy->addedby, User::factory()->adult()->create());

    expect($transaction->fresh()->toArray())->not->toHaveKey('payer_id');
});

test('a payment\'s beneficiary is the acting user unless one is given', function () {
    $payer = User::factory()->create();
    $ward = User::factory()->create();

    expect(TransactionDTO::new()->fromArray(['user' => $payer])->beneficiary()->is($payer))->toBeTrue()
        ->and(TransactionDTO::new()->fromArray(['user' => $payer, 'beneficiary' => $ward])->beneficiary()->is($ward))->toBeTrue();
});

// --- starting a checkout ----------------------------------------------------------------------------------------------

test('a checkout for someone else\'s place records them as the beneficiary and the acting user as the payer, whose email Paystack gets', function () {
    $therapy = tpyTherapy();
    $client = $therapy->addedby;
    $guardian = User::factory()->adult()->create();
    Http::fake(['*/transaction/initialize' => Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.test/tpy', 'reference' => 'tpy_ref_1']])]);

    $result = InitiatePaystackChargeAction::new()->execute(TransactionDTO::new()->fromArray(['user' => $guardian, 'beneficiary' => $client, 'for' => $therapy]));

    expect($result['transaction']->fresh()->only(['user_id', 'payer_id']))->toBe(['user_id' => $client->id, 'payer_id' => $guardian->id]);
    Http::assertSent(fn ($request) => $request['email'] === $guardian->email);
});

test('a checkout someone else has open for the same place is neither handed over nor abandoned: the new one is refused', function () {
    $therapy = tpyTherapy();
    $client = $therapy->addedby;
    $guardian = User::factory()->adult()->create();
    $open = tpyPayment($therapy, $client, $client, 'PENDING', ['authorization_url' => 'https://checkout.paystack.test/clients-own']);
    Http::fake();

    expect(fn () => InitiatePaystackChargeAction::new()->execute(TransactionDTO::new()->fromArray(['user' => $guardian, 'beneficiary' => $client, 'for' => $therapy])))
        ->toThrow(fn (TransactionException $exception) => expect([$exception->getCode(), $exception->getMessage()])->toBe([409, __('payments.errors.payment_in_progress')]));

    expect($open->fresh()->status)->toBe(TransactionStatusEnum::pending->value)
        ->and(Transaction::query()->count())->toBe(1);
    Http::assertNothingSent();
});

test('the client\'s own checkout is still reopened for them', function () {
    $therapy = tpyTherapy();
    $client = $therapy->addedby;
    $open = tpyPayment($therapy, $client, $client, 'PENDING', [
        'authorization_url' => 'https://checkout.paystack.test/clients-own', 'price_snapshot' => ['paymentType' => 'PAID', 'per' => 'PER_THERAPY', 'amount' => 15000, 'currency' => 'GHS'],
    ]);
    Http::fake();

    $result = InitiatePaystackChargeAction::new()->execute(TransactionDTO::new()->fromArray(['user' => $client, 'for' => $therapy]));

    expect($result['transaction']->id)->toBe($open->id)
        ->and($result['authorizationUrl'])->toBe('https://checkout.paystack.test/clients-own');
    Http::assertNothingSent();
});

// --- what belongs to the payer ----------------------------------------------------------------------------------------

test('only the payer may ask for a refund', function () {
    $therapy = tpyTherapy();
    $client = $therapy->addedby;
    $guardian = User::factory()->adult()->create();
    $transaction = tpyPayment($therapy, $client, $guardian);

    expect(fn () => RequestRefundAction::new()->execute($client, $transaction, 'Changed my mind'))
        ->toThrow(TransactionException::class, 'not authorized');

    expect(RequestRefundAction::new()->execute($guardian, $transaction, 'Changed my mind'))->toBeInstanceOf(ModelsRequest::class);
});

test('only the payer may verify a payment on return from the checkout', function () {
    $therapy = tpyTherapy();
    $client = $therapy->addedby;
    $guardian = User::factory()->adult()->create();
    $transaction = tpyPayment($therapy, $client, $guardian, 'PENDING', ['reference' => 'tpy_verify']);
    Http::fake(['*/transaction/verify/*' => Http::response(['status' => true, 'data' => ['status' => 'ongoing']])]);

    expect(fn () => VerifyPaystackTransactionAction::new()->execute(TransactionDTO::new()->fromArray(['user' => $client, 'reference' => 'tpy_verify'])))
        ->toThrow(TransactionException::class, 'Transaction not found.');

    expect(VerifyPaystackTransactionAction::new()->execute(TransactionDTO::new()->fromArray(['user' => $guardian, 'reference' => 'tpy_verify']))->id)->toBe($transaction->id);
});

test('the receipt is the payer\'s, not the beneficiary\'s', function () {
    $therapy = tpyTherapy();
    $client = $therapy->addedby;
    $guardian = User::factory()->adult()->create();
    $transaction = tpyPayment($therapy, $client, $guardian);

    expect(GetPaymentReceiptAction::new()->execute($client, $transaction->id))->toBeNull()
        ->and(GetPaymentReceiptAction::new()->execute($guardian, $transaction->id)['reference'])->toBe($transaction->reference);
});

test('"your data" counts the money a person paid, whoever it was for', function () {
    $therapy = tpyTherapy();
    $client = $therapy->addedby;
    $guardian = User::factory()->adult()->create();
    tpyPayment($therapy, $client, $guardian);

    expect(GetYourDataAction::new()->execute($guardian)['payments']['transactions'])->toBe([['currency' => 'GHS', 'count' => 1, 'paidAmount' => 15000]])
        ->and(GetYourDataAction::new()->execute($client)['payments']['transactions'])->toBe([]);
});

test('the caps on self-caused price-change refunds count what the payer paid, not what was paid for them', function () {
    $therapy = tpyTherapy();
    $creator = $therapy->addedby; // may change its price
    $someoneElse = User::factory()->adult()->create();
    $check = fn () => EnsureCanInitiateChargeAction::new()->execute(TransactionDTO::new()->fromArray(['user' => $creator, 'for' => $therapy]));

    // Paid by someone else for the creator's place: not refunds the creator caused.
    tpyRefusedForPriceChange($therapy, $creator, $someoneElse, 300);
    tpyRefusedForPriceChange($therapy, $creator, $someoneElse, 200);
    $check();

    // Paid by the creator (for someone else's place): theirs.
    tpyRefusedForPriceChange($therapy, $someoneElse, $creator, 100);
    tpyRefusedForPriceChange($therapy, $someoneElse, $creator, 50);
    expect($check)->toThrow(TransactionException::class, __('payments.errors.price_changed_too_often'));
});

test('an automatic refund is asked for by, and told to, the payer', function () {
    Bus::fake();
    $therapy = tpyTherapy();
    $client = $therapy->addedby;
    $guardian = User::factory()->adult()->create();
    tpyPayment($therapy, $client, $client, attributes: ['created_at' => now()->subHour()]);
    $second = tpyPayment($therapy, $client, $guardian, 'PENDING');

    tpySucceed($second);

    expect(Refund::query()->where('transaction_id', $second->id)->sole()->requested_by_id)->toBe($guardian->id);
    Notification::assertSentTo($guardian, PaymentRefundedAfterPriceChangeNotification::class);
    Notification::assertNotSentTo($client, PaymentRefundedAfterPriceChangeNotification::class);
});

// --- one payment per place (ALREADY_PAID), 1:1 too -------------------------------------------------------------------

test('a second successful payment for the same 1:1 therapy is refused and refunded, with no earnings', function () {
    Bus::fake();
    $therapy = tpyTherapy();
    $client = $therapy->addedby;
    $first = tpySucceed(tpyPayment($therapy, $client, $client, 'PENDING'));
    $second = tpySucceed(tpyPayment($therapy, $client, $client, 'PENDING'));

    expect($first->status)->toBe(TransactionStatusEnum::success->value)
        ->and($second->status)->toBe(TransactionStatusEnum::alreadyPaid->value)
        ->and($second->statusHistories()->latest('id')->first()->message)->toStartWith(RecordTransactionStatusAction::ALREADY_PAID_MESSAGE)
        ->and(CounsellorEarning::query()->where('transaction_id', $first->id)->exists())->toBeTrue()
        ->and(CounsellorEarning::query()->where('transaction_id', $second->id)->exists())->toBeFalse()
        ->and(Refund::query()->where('transaction_id', $second->id)->sole()->amount)->toBe(15000);
    Notification::assertSentTo($client, PaymentRefundedAfterPriceChangeNotification::class, fn ($notification) => $notification->toArray($client)['reason'] === 'already_paid');
});

test('a second successful payment for the same 1:1 session is refused; another session of the therapy is not', function () {
    Bus::fake();
    $therapy = tpyTherapy('PER_SESSION');
    $client = $therapy->addedby;
    $guardian = User::factory()->adult()->create();
    $sessionA = tpySession($therapy);
    $sessionB = tpySession($therapy);

    tpySucceed(tpyPayment($sessionA, $client, $client, 'PENDING'));

    expect(tpySucceed(tpyPayment($sessionB, $client, $client, 'PENDING'))->status)->toBe(TransactionStatusEnum::success->value)
        // Paid by someone else for the same client's place: still the same place.
        ->and(tpySucceed(tpyPayment($sessionA, $client, $guardian, 'PENDING'))->status)->toBe(TransactionStatusEnum::alreadyPaid->value);
});

test('a payment refunded in full no longer counts: the place can be paid again', function () {
    $therapy = tpyTherapy();
    $client = $therapy->addedby;
    $refunded = tpyPayment($therapy, $client, $client);
    Refund::factory()->create(['transaction_id' => $refunded->id, 'status' => 'SUCCESS', 'amount' => 15000]);

    expect(tpySucceed(tpyPayment($therapy, $client, $client, 'PENDING'))->status)->toBe(TransactionStatusEnum::success->value);
});

test('one payment per 1:1 place holds between an organisation\'s charge and the client\'s own payment, either way round', function (bool $organisationFirst) {
    Bus::fake();
    $therapy = tpyTherapy();
    $client = $therapy->addedby;
    $organisation = ['organization_id' => Organization::factory()->create()->id, 'reference' => ChargeOrganizationForModelAction::REFERENCE_PREFIX.'tpy'];
    tpyPayment($therapy, $client, $client, attributes: $organisationFirst ? $organisation : []);

    $later = tpySucceed(tpyPayment($therapy, $client, $client, 'PENDING', $organisationFirst ? [] : $organisation));

    expect($later->status)->toBe(TransactionStatusEnum::alreadyPaid->value)
        ->and(Refund::query()->where('transaction_id', $later->id)->count())->toBe(1);
})->with(['organisation first' => [true], 'client first' => [false]]);

test('a success locks the place before its own transaction row, the order every other payment path takes', function () {
    Bus::fake();
    $therapy = tpyTherapy('PER_SESSION');
    $session = tpySession($therapy);
    $transaction = tpyPayment($session, $therapy->addedby, $therapy->addedby, 'PENDING');
    $queries = [];
    DB::listen(function ($query) use (&$queries) {
        $queries[] = $query->sql;
    });

    tpySucceed($transaction);

    $position = fn (string $needle) => collect($queries)->search(fn (string $sql) => str_contains($sql, $needle));
    $therapyLock = $position('select "id", "payment_type", "payment_data" from "therapies"');
    $sessionLock = $position('select "id", "payment_type", "type" from "sessions"');
    $transactionLock = $position('select * from "transactions" where "transactions"."id" = ?');

    expect($therapyLock)->toBeInt()
        ->and($sessionLock)->toBeGreaterThan($therapyLock)
        ->and($transactionLock)->toBeGreaterThan($sessionLock);
});

// --- checks before a checkout, for someone else's place ---------------------------------------------------------------

test('a group place is "already paid" by the beneficiary\'s payment, whoever started the new one; the payer\'s own place is not theirs', function () {
    $ward = User::factory()->adult()->create();
    $guardian = User::factory()->adult()->create();
    $group = tpyGroup($ward, $guardian);
    $check = fn (User $payer, ?User $beneficiary) => EnsureCanInitiateChargeAction::new()->execute(TransactionDTO::new()->fromArray(['user' => $payer, 'beneficiary' => $beneficiary, 'for' => $group]));

    // The guardian's own place is paid: that doesn't pay for the ward's.
    tpyPayment($group, $guardian, $guardian);
    $check($guardian, $ward);

    tpyPayment($group, $ward, $ward);
    expect(fn () => $check($guardian, $ward))->toThrow(TransactionException::class, 'This has already been paid for.');
});

test('an organisation\'s charge still pending for the beneficiary\'s place holds back a checkout someone else starts for it', function () {
    $therapy = tpyTherapy();
    $ward = $therapy->addedby;
    $guardian = User::factory()->adult()->create();
    tpyPayment($therapy, $ward, $ward, 'PENDING', [
        'organization_id' => Organization::factory()->create()->id, 'reference' => ChargeOrganizationForModelAction::REFERENCE_PREFIX.'tpy-pending',
    ]);

    expect(fn () => EnsureCanInitiateChargeAction::new()->execute(TransactionDTO::new()->fromArray(['user' => $guardian, 'beneficiary' => $ward, 'for' => $therapy])))
        ->toThrow(fn (TransactionException $exception) => expect([$exception->getCode(), $exception->getMessage()])->toBe([409, __('payments.errors.ward_organisation_charge_pending')]));
});
