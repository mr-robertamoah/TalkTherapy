<?php

use App\Actions\Organization\Payout\GetOrganizationPayoutHoldAction;
use App\Actions\Organization\Payout\TriggerOrganizationPayoutAction;
use App\Actions\Transaction\RecordRefundStatusAction;
use App\DTOs\OrganizationDTO;
use App\Enums\AdministratorTypeEnum;
use App\Enums\CounsellorEarningStatusEnum;
use App\Enums\CounsellorPayoutStatusEnum;
use App\Enums\CounsellorPayoutStatusSourceEnum;
use App\Enums\OrganizationAdminRoleEnum;
use App\Enums\OrganizationEarningStatusEnum;
use App\Enums\OrganizationEarningStatusSourceEnum;
use App\Enums\OrganizationPayoutAccountStatusEnum;
use App\Enums\RefundStatusEnum;
use App\Enums\RefundStatusSourceEnum;
use App\Enums\TransactionStatusEnum;
use App\Exceptions\PayoutException;
use App\Jobs\ProcessOrganizationPayoutJob;
use App\Jobs\ProcessPaystackWebhookJob;
use App\Models\Administrator;
use App\Models\Counsellor;
use App\Models\CounsellorEarning;
use App\Models\CounsellorPayout;
use App\Models\Organization;
use App\Models\OrganizationEarning;
use App\Models\OrganizationPayout;
use App\Models\OrganizationPayoutAccount;
use App\Models\Refund;
use App\Models\Report;
use App\Models\Suspension;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use App\Notifications\OrganizationPayoutFailedAdminNotification;
use App\Notifications\OrganizationPayoutStatusNotification;
use Database\Seeders\OrganizationPayoutDemoSeeder;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

// SCRUM-545 (P8-5): organisation payouts -- started by an owner or a platform administrator, the minimum with no bypass,
// the holds (when started and again before sending), one claim per share, refunded shares never paid, the transfer
// shared with counsellor payouts, the webhook routed by reference prefix, and settling only the payout's own shares.
// Helpers are file-local and orgp-prefixed (--parallel). The default GHS minimum is 5000 (GHS 50.00).

const ORGP_RECIPIENT = 'RCP_orgp_1';

function orgpUser(): User
{
    return User::factory()->adult()->create(['email_verified_at' => now()]);
}

function orgpPlatformAdmin(): User
{
    return User::factory()->adult()->has(Administrator::factory()->state(['type' => AdministratorTypeEnum::super->value]))->create(['email_verified_at' => now()]);
}

// A verified provider with an owner and a (non-owner) admin, and an approved GHS account past its wait.
function orgpClinic(array $attributes = [], bool $withAccount = true): array
{
    $organization = Organization::factory()->create(['name' => 'Orgp Clinic', 'is_provider' => true, 'verified_at' => now()->subMonth(), ...$attributes]);
    $owner = orgpUser();
    $admin = orgpUser();
    $organization->admins()->attach($owner->id, ['role' => OrganizationAdminRoleEnum::owner->value]);
    $organization->admins()->attach($admin->id, ['role' => OrganizationAdminRoleEnum::admin->value]);

    if ($withAccount) {
        orgpAccount($organization);
    }

    return [$organization, $owner, $admin];
}

function orgpAccount(Organization $organization, array $attributes = []): OrganizationPayoutAccount
{
    return OrganizationPayoutAccount::factory()->approved(now()->subDays(5))->create([
        'organization_id' => $organization->id, 'recipient_code' => ORGP_RECIPIENT, 'revision' => 3, ...$attributes,
    ]);
}

// A successful personal payment by a named client for a named therapy, its counsellor earning and the clinic's share.
function orgpShare(Organization $organization, int $amount = 3000, array $attributes = [], string $earningStatus = 'PENDING', ?Counsellor $counsellor = null): OrganizationEarning
{
    $client = User::factory()->adult()->create(['firstName' => 'Yaw', 'lastName' => 'Orgpclient']);
    $counsellor ??= Counsellor::factory()->create(['user_id' => User::factory()->adult()]);
    $therapy = Therapy::factory()->create(['name' => 'Orgp Private Therapy', 'addedby_type' => User::class, 'addedby_id' => $client->id, 'counsellor_id' => $counsellor->id]);
    $transaction = Transaction::factory()->create([
        'for_type' => Therapy::class, 'for_id' => $therapy->id, 'user_id' => $client->id,
        'reference' => 'orgp_tx_'.fake()->unique()->numerify('######'), 'amount' => 10000, 'currency' => $attributes['currency'] ?? 'GHS',
        'status' => TransactionStatusEnum::success->value,
    ]);
    $earning = CounsellorEarning::factory()->create([
        'transaction_id' => $transaction->id, 'counsellor_id' => $counsellor->id,
        'gross_amount' => 10000, 'fee_amount' => 1000, 'organization_share_amount' => $amount, 'net_amount' => 9000 - $amount,
        'currency' => $attributes['currency'] ?? 'GHS', 'revenue_share_organization_id' => $organization->id, 'status' => $earningStatus,
    ]);

    return OrganizationEarning::factory()->create([
        'organization_id' => $organization->id, 'counsellor_earning_id' => $earning->id, 'amount' => $amount, ...$attributes,
    ]);
}

function orgpRefund(OrganizationEarning $share, string $status): Refund
{
    return Refund::factory()->create(['transaction_id' => $share->transaction_id, 'amount' => 10000, 'status' => $status]);
}

function orgpWithdraw($test, User $user, Organization $organization)
{
    return $test->actingAs($user)->post(route('organizations.payouts.store', ['organizationId' => $organization->id]), ['simulated' => false]);
}

function orgpAdminStart($test, User $user, Organization $organization)
{
    return $test->actingAs($user)->post(route('admin.organization_payouts.store', ['organizationId' => $organization->id]), ['simulated' => false]);
}

function orgpFakeTransfer(string $status = 'success', int $code = 200): void
{
    Http::fake(['*/transfer' => Http::response(['status' => $code < 300, 'data' => ['transfer_code' => 'TRF_orgp', 'status' => $status]], $code)]);
}

// A payout claimed but not yet sent (the job is held back), so the job can be run after a change.
function orgpQueuedPayout(Organization $organization, User $by): OrganizationPayout
{
    Bus::fake([ProcessOrganizationPayoutJob::class]);
    $payout = TriggerOrganizationPayoutAction::new()->execute(OrganizationDTO::new()->fromArray(['user' => $by, 'organization' => $organization]));
    Bus::assertDispatched(ProcessOrganizationPayoutJob::class);

    return $payout;
}

// Runs the held-back job (Bus::fake above also holds back dispatchSync).
function orgpRunJob(OrganizationPayout $payout): void
{
    (new ProcessOrganizationPayoutJob($payout->id))->handle();
}

// A transfer.* event for $payout (its reference, amount and currency, as Paystack sends them), or a bare reference.
function orgpWebhook(string $event, CounsellorPayout|OrganizationPayout|string $payout, array $data = []): void
{
    $transfer = is_string($payout)
        ? ['reference' => $payout]
        : ['reference' => $payout->reference, 'amount' => $payout->amount, 'currency' => $payout->currency];

    ProcessPaystackWebhookJob::dispatchSync(['event' => $event, 'data' => [...$transfer, ...$data]]);
}

beforeEach(function () {
    config(['payments.organization_revenue_share.enabled' => true, 'payments.organization_payout_account.usable_after_hours' => 72]);
    Notification::fake();
});

// ---- Who ----

test('an owner withdraws: the pending shares in the account currency are claimed, sent and paid out, and everyone is told', function () {
    orgpFakeTransfer('success');
    [$organization, $owner, $admin] = orgpClinic();
    $a = orgpShare($organization, 3000);
    $b = orgpShare($organization, 2500);

    orgpWithdraw($this, $owner, $organization)->assertSessionHasNoErrors();

    $payout = OrganizationPayout::query()->sole();
    expect($payout->reference)->toStartWith('org_payout_')
        ->and($payout->amount)->toBe(5500)
        ->and($payout->currency)->toBe('GHS')
        ->and($payout->initiated_by_id)->toBe($owner->id)
        ->and($payout->payout_account_revision)->toBe(3)
        ->and($payout->recipient_code)->toBe(ORGP_RECIPIENT)
        ->and($payout->status)->toBe(CounsellorPayoutStatusEnum::succeeded->value)
        ->and($payout->transfer_code)->toBe('TRF_orgp')
        ->and($payout->send_attempted_at)->not->toBeNull()
        ->and($a->fresh()->status)->toBe(OrganizationEarningStatusEnum::paidOut->value)
        ->and($b->fresh()->organization_payout_id)->toBe($payout->id)
        ->and($a->statusHistories()->orderBy('id')->pluck('status')->all())->toBe(['PROCESSING', 'PAID_OUT'])
        ->and($a->statusHistories()->orderBy('id')->first()->actor_id)->toBe($owner->id);

    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/transfer')
        && $request['recipient'] === ORGP_RECIPIENT && $request['amount'] === 5500 && $request['reference'] === $payout->reference
        && $request['reason'] === ProcessOrganizationPayoutJob::TRANSFER_REASON);
    Notification::assertSentTo([$owner, $admin], OrganizationPayoutStatusNotification::class, fn ($notification, $channels) => $channels === ['database', 'mail']);
});

test('an organisation admin who is not an owner, and an outsider, can\'t withdraw', function () {
    orgpFakeTransfer();
    [$organization, , $admin] = orgpClinic();
    $share = orgpShare($organization, 6000);

    orgpWithdraw($this, $admin, $organization)->assertSessionHasErrors('alert');
    orgpWithdraw($this, orgpUser(), $organization)->assertSessionHasErrors('alert');
    // A missing organisation looks the same as one you don't own.
    $this->actingAs(orgpUser())->post(route('organizations.payouts.store', ['organizationId' => 999999]), ['simulated' => false])->assertSessionHasErrors('alert');

    expect(OrganizationPayout::query()->count())->toBe(0)
        ->and($share->fresh()->status)->toBe(OrganizationEarningStatusEnum::pending->value);
    Http::assertNothingSent();
});

test('a platform administrator starts a payout on the organisation\'s behalf; anyone else is turned away', function () {
    orgpFakeTransfer();
    [$organization, $owner] = orgpClinic();
    orgpShare($organization, 6000);
    $platformAdmin = orgpPlatformAdmin();

    orgpAdminStart($this, $owner, $organization);
    expect(OrganizationPayout::query()->count())->toBe(0);

    orgpAdminStart($this, $platformAdmin, $organization)->assertSessionHasNoErrors();

    expect(OrganizationPayout::query()->sole()->initiated_by_id)->toBe($platformAdmin->id);
});

// ---- The minimum ----

test('below the minimum is refused, for an owner and a platform administrator alike', function () {
    orgpFakeTransfer();
    [$organization, $owner] = orgpClinic();
    $share = orgpShare($organization, 4999);

    orgpWithdraw($this, $owner, $organization)->assertSessionHasErrors(['alert' => 'The available balance does not yet meet the minimum payout threshold for GHS.']);
    orgpAdminStart($this, orgpPlatformAdmin(), $organization)->assertSessionHasErrors('alert');

    expect(OrganizationPayout::query()->count())->toBe(0)
        ->and($share->fresh()->status)->toBe(OrganizationEarningStatusEnum::pending->value);
});

test('only the account currency is claimed; other currencies stay pending', function () {
    orgpFakeTransfer();
    [$organization, $owner] = orgpClinic();
    orgpShare($organization, 6000);
    $usd = orgpShare($organization, 9000, ['currency' => 'USD']);

    orgpWithdraw($this, $owner, $organization)->assertSessionHasNoErrors();

    expect(OrganizationPayout::query()->sole()->amount)->toBe(6000)
        ->and($usd->fresh()->status)->toBe(OrganizationEarningStatusEnum::pending->value);
});

// ---- Holds, when starting ----

test('a held organisation can\'t start a payout, whoever asks, and is told why in one sentence', function (Closure $hold, string $code) {
    orgpFakeTransfer();
    [$organization, $owner] = orgpClinic(withAccount: false);
    orgpAccount($organization);
    $share = orgpShare($organization, 6000);
    $hold($organization->fresh());

    orgpAdminStart($this, orgpPlatformAdmin(), $organization)
        ->assertSessionHasErrors(['alert' => GetOrganizationPayoutHoldAction::message($code)]);

    expect(OrganizationPayout::query()->count())->toBe(0)
        ->and($share->fresh()->status)->toBe(OrganizationEarningStatusEnum::pending->value);
    Http::assertNothingSent();
})->with([
    'unverified' => [fn (Organization $o) => $o->forceFill(['verified_at' => null])->save(), GetOrganizationPayoutHoldAction::NOT_ELIGIBLE],
    'not a provider' => [fn (Organization $o) => $o->forceFill(['is_provider' => false, 'is_consumer' => true])->save(), GetOrganizationPayoutHoldAction::NOT_ELIGIBLE],
    'soft-deleted' => [fn (Organization $o) => $o->delete(), GetOrganizationPayoutHoldAction::NOT_ELIGIBLE],
    'billing suspended after a failed invoice' => [fn (Organization $o) => $o->suspendBilling('Retainer invoice settlement failed.'), GetOrganizationPayoutHoldAction::BILLING_SUSPENDED],
    'no payout account' => [fn (Organization $o) => $o->payoutAccount()->delete(), GetOrganizationPayoutHoldAction::NO_ACCOUNT],
    'account waiting for review' => [fn (Organization $o) => $o->payoutAccount()->update(['status' => OrganizationPayoutAccountStatusEnum::pendingReview->value, 'usable_from' => null]), GetOrganizationPayoutHoldAction::ACCOUNT_NOT_APPROVED],
    'account rejected' => [fn (Organization $o) => $o->payoutAccount()->update(['status' => OrganizationPayoutAccountStatusEnum::rejected->value, 'usable_from' => null]), GetOrganizationPayoutHoldAction::ACCOUNT_NOT_APPROVED],
    'account inside its wait' => [fn (Organization $o) => $o->payoutAccount()->update(['usable_from' => now()->addHours(5)]), GetOrganizationPayoutHoldAction::ACCOUNT_WAITING],
]);

test('a counsellor\'s suspension does not hold the organisation\'s payout', function () {
    orgpFakeTransfer();
    [$organization, $owner] = orgpClinic();
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()]);
    $share = orgpShare($organization, 6000, counsellor: $counsellor);
    $report = new Report(['description' => 'Orgp report', 'data' => ['counsellorId' => $counsellor->id]]);
    $report->addedby()->associate(orgpUser());
    $report->reportable()->associate($share->transaction->for);
    $report->save();
    Suspension::create(['user_id' => $counsellor->user_id, 'report_id' => $report->id, 'scope' => 'counsellor', 'starts_at' => now()->subDay(), 'public_reason' => 'Orgp.']);
    expect($counsellor->fresh()->isSuspended())->toBeTrue();

    orgpWithdraw($this, $owner, $organization)->assertSessionHasNoErrors();

    expect($share->fresh()->status)->toBe(OrganizationEarningStatusEnum::paidOut->value);
});

// ---- One claim per share ----

test('the same shares are never claimed twice -- a second request finds nothing left', function () {
    orgpFakeTransfer('pending');
    [$organization, $owner] = orgpClinic();
    $share = orgpShare($organization, 6000);
    $platformAdmin = orgpPlatformAdmin();

    orgpWithdraw($this, $owner, $organization)->assertSessionHasNoErrors();
    orgpAdminStart($this, $platformAdmin, $organization)->assertSessionHasErrors('alert');
    orgpWithdraw($this, $owner, $organization)->assertSessionHasErrors('alert');

    expect(OrganizationPayout::query()->count())->toBe(1)
        ->and($share->fresh()->status)->toBe(OrganizationEarningStatusEnum::processing->value)
        ->and($share->fresh()->organization_payout_id)->toBe(OrganizationPayout::query()->sole()->id);
    Http::assertSentCount(1);
});

// The row locks $run takes, in order, as "table:update" (FOR UPDATE) or "table:share" (a shared lock). SQLite drops
// lock clauses, so the connection's grammar is swapped for one that writes each lock as an SQL comment -- what the
// query builder asked for, which MySQL turns into FOR UPDATE / LOCK IN SHARE MODE.
function orgpLocksTakenBy(Closure $run): array
{
    $connection = DB::connection();
    $original = $connection->getQueryGrammar();
    $connection->setQueryGrammar(new class($connection) extends SQLiteGrammar
    {
        protected function compileLock(QueryBuilder $query, $value)
        {
            return is_string($value) ? $value : ($value ? '/* lock:update */' : '/* lock:share */');
        }
    });
    $locks = [];
    DB::listen(function ($query) use (&$locks) {
        if (preg_match('/\/\* lock:(update|share) \*\//', $query->sql, $mode) && preg_match('/ from "(\w+)"/', $query->sql, $table)) {
            $locks[] = $table[1].':'.$mode[1];
        }
    });

    try {
        $run();
    } finally {
        $connection->setQueryGrammar($original);
    }

    return $locks;
}

test('the claim locks the organisation first (its first statement), then refunds, counsellor earnings and the shares', function () {
    [$organization, $owner] = orgpClinic();
    orgpShare($organization, 6000);
    $statements = [];
    Event::listen(TransactionBeginning::class, function () use (&$statements) {
        $statements[] = 'BEGIN';
    });
    DB::listen(function ($query) use (&$statements) {
        $statements[] = $query->sql;
    });

    $locks = orgpLocksTakenBy(fn () => orgpQueuedPayout($organization, $owner));

    expect($locks)->toBe(['organizations:update', 'refunds:share', 'counsellor_earnings:share', 'organization_earnings:update']);
    $begin = array_search('BEGIN', $statements, true);
    expect($statements[$begin + 1])->toMatch('/^select \* from "organizations" where "organizations"\."id" = \? limit 1 \/\* lock:update \*\//');
});

test('before sending, the job locks the organisation, the account, then reads refunds and counsellor earnings with shared locks', function () {
    orgpFakeTransfer('success');
    [$organization, $owner] = orgpClinic();
    orgpShare($organization, 6000);
    $payout = orgpQueuedPayout($organization, $owner);

    $locks = orgpLocksTakenBy(fn () => orgpRunJob($payout));

    expect($locks)->toBe([
        'organizations:update', 'organization_payout_accounts:update', 'refunds:share', 'counsellor_earnings:share',
        // Settling: the payout, then its shares.
        'organization_payouts:update', 'organization_earnings:update',
    ]);
});

// ---- Refunded shares ----

test('a share whose payment is being refunded, or whose counsellor earning was reversed, is never claimed', function (string $refundStatus) {
    orgpFakeTransfer();
    [$organization, $owner] = orgpClinic();
    $payable = orgpShare($organization, 6000);
    $refunding = orgpShare($organization, 3000);
    orgpRefund($refunding, $refundStatus);
    $reversed = orgpShare($organization, 3000, earningStatus: CounsellorEarningStatusEnum::reversed->value);

    orgpWithdraw($this, $owner, $organization)->assertSessionHasNoErrors();

    expect(OrganizationPayout::query()->sole()->amount)->toBe(6000)
        ->and($payable->fresh()->status)->toBe(OrganizationEarningStatusEnum::paidOut->value)
        ->and($refunding->fresh()->status)->toBe(OrganizationEarningStatusEnum::pending->value)
        ->and($refunding->fresh()->organization_payout_id)->toBeNull()
        ->and($reversed->fresh()->status)->toBe(OrganizationEarningStatusEnum::pending->value);
})->with(['PENDING', 'PROCESSING', 'SUCCESS']);

test('a failed refund doesn\'t hold a share back', function () {
    orgpFakeTransfer();
    [$organization, $owner] = orgpClinic();
    $share = orgpShare($organization, 6000);
    orgpRefund($share, RefundStatusEnum::failed->value);

    orgpWithdraw($this, $owner, $organization)->assertSessionHasNoErrors();

    expect($share->fresh()->status)->toBe(OrganizationEarningStatusEnum::paidOut->value);
});

test('pay, then refund while the payout waits: the clinic is never paid the refunded share', function () {
    orgpFakeTransfer();
    [$organization, $owner, $admin] = orgpClinic();
    $kept = orgpShare($organization, 6000);
    $refunded = orgpShare($organization, 3000);
    $payout = orgpQueuedPayout($organization, $owner);

    // The refund lands while the share is PROCESSING: it can only flag it (P8-3).
    $refund = Refund::factory()->create(['transaction_id' => $refunded->transaction_id, 'amount' => 10000, 'status' => RefundStatusEnum::pending->value]);
    RecordRefundStatusAction::new()->execute($refund, RefundStatusEnum::success->value, RefundStatusSourceEnum::webhook->value);
    expect($refunded->fresh()->status)->toBe(OrganizationEarningStatusEnum::processing->value);

    orgpRunJob($payout);

    expect($payout->fresh()->status)->toBe(CounsellorPayoutStatusEnum::failed->value)
        ->and($payout->fresh()->failure_reason)->toBe(ProcessOrganizationPayoutJob::NOT_SENT_REFUNDED)
        ->and($payout->fresh()->send_attempted_at)->toBeNull()
        ->and($refunded->fresh()->status)->toBe(OrganizationEarningStatusEnum::reversed->value)
        ->and($kept->fresh()->status)->toBe(OrganizationEarningStatusEnum::pending->value);
    Http::assertNothingSent();
    Notification::assertSentTo([$owner, $admin], OrganizationPayoutStatusNotification::class, fn ($n) => $n->toArray($owner)['status'] === 'FAILED');

    // The rest can be withdrawn again, without the refunded share.
    orgpWithdraw($this, $owner, $organization)->assertSessionHasNoErrors();
    expect(OrganizationPayout::query()->latest('id')->first()->amount)->toBe(6000);
});

// ---- Holds, just before sending ----

test('a queued payout is not sent once the organisation is held, and its shares come back', function (Closure $hold) {
    orgpFakeTransfer();
    [$organization, $owner] = orgpClinic();
    $share = orgpShare($organization, 6000);
    $payout = orgpQueuedPayout($organization, $owner);
    $hold($organization->fresh());

    orgpRunJob($payout);

    expect($payout->fresh()->status)->toBe(CounsellorPayoutStatusEnum::failed->value)
        ->and($payout->fresh()->failure_reason)->toStartWith('Not sent: ')
        ->and($share->fresh()->status)->toBe(OrganizationEarningStatusEnum::pending->value)
        ->and($share->fresh()->organization_payout_id)->toBe($payout->id)
        ->and($share->statusHistories()->latest('id')->first()->only('status', 'source'))->toBe(['status' => 'PENDING', 'source' => 'PAYOUT']);
    Http::assertNothingSent();
    Notification::assertSentTo($owner, OrganizationPayoutStatusNotification::class);
})->with([
    'unverified' => [fn (Organization $o) => $o->forceFill(['verified_at' => null])->save()],
    'deleted' => [fn (Organization $o) => $o->delete()],
    'billing suspended' => [fn (Organization $o) => $o->suspendBilling('Retainer invoice settlement failed.')],
    'account sent back for review' => [fn (Organization $o) => $o->payoutAccount()->update(['status' => OrganizationPayoutAccountStatusEnum::pendingReview->value, 'usable_from' => null])],
]);

test('a queued payout is never sent to an account changed since it was started, even one approved again', function (array $change) {
    orgpFakeTransfer();
    [$organization, $owner] = orgpClinic();
    $share = orgpShare($organization, 6000);
    $payout = orgpQueuedPayout($organization, $owner);
    $organization->payoutAccount()->update($change);
    expect($organization->payoutAccount()->first()->isUsableForPayouts())->toBeTrue();

    orgpRunJob($payout);

    expect($payout->fresh()->status)->toBe(CounsellorPayoutStatusEnum::failed->value)
        ->and($payout->fresh()->failure_reason)->toBe(ProcessOrganizationPayoutJob::NOT_SENT_ACCOUNT_CHANGED)
        ->and($share->fresh()->status)->toBe(OrganizationEarningStatusEnum::pending->value);
    Http::assertNothingSent();
})->with([
    'a new revision' => [['revision' => 4, 'recipient_code' => 'RCP_orgp_new']],
    'the revision alone' => [['revision' => 4]],
]);

test('a payout that may already have reached Paystack is never sent again when held -- Paystack is asked instead', function () {
    [$organization, $owner] = orgpClinic();
    $share = orgpShare($organization, 6000);
    $payout = orgpQueuedPayout($organization, $owner);
    $payout->forceFill(['send_attempted_at' => now()->subMinutes(3)])->save();
    $organization->suspendBilling('Retainer invoice settlement failed.');
    Http::fake([
        '*/transfer/verify/*' => Http::response(['status' => true, 'data' => ['reference' => $payout->reference, 'amount' => 6000, 'currency' => 'GHS', 'status' => 'success']], 200),
        '*/transfer' => Http::response([], 500),
    ]);

    orgpRunJob($payout);

    expect($payout->fresh()->status)->toBe(CounsellorPayoutStatusEnum::succeeded->value)
        ->and($payout->fresh()->statusHistories()->latest('id')->first()->source)->toBe(CounsellorPayoutStatusSourceEnum::retryLookup->value)
        ->and($share->fresh()->status)->toBe(OrganizationEarningStatusEnum::paidOut->value);
    Http::assertNotSent(fn ($request) => $request->method() === 'POST');
});

test('without a Paystack key the transfer is refused: the payout fails and the shares come back to pending', function () {
    Http::fake(['*/transfer' => Http::response(['status' => false, 'message' => 'Invalid key'], 401)]);
    [$organization, $owner] = orgpClinic();
    $share = orgpShare($organization, 6000);

    orgpWithdraw($this, $owner, $organization)->assertSessionHasNoErrors();

    $payout = OrganizationPayout::query()->sole();
    expect($payout->status)->toBe(CounsellorPayoutStatusEnum::failed->value)
        ->and($payout->failure_reason)->toBe('Paystack could not initiate this transfer.')
        ->and($share->fresh()->status)->toBe(OrganizationEarningStatusEnum::pending->value);
});

test('a 5xx is not a failure: the job fails for a retry and the payout stays pending, marked as maybe sent', function () {
    orgpFakeTransfer('failed', 502);
    [$organization, $owner] = orgpClinic();
    $share = orgpShare($organization, 6000);
    $payout = orgpQueuedPayout($organization, $owner);

    expect(fn () => orgpRunJob($payout))->toThrow(RequestException::class);

    expect($payout->fresh()->status)->toBe(CounsellorPayoutStatusEnum::pending->value)
        ->and($payout->fresh()->send_attempted_at)->not->toBeNull()
        ->and($share->fresh()->status)->toBe(OrganizationEarningStatusEnum::processing->value);
});

test('an asynchronous answer leaves the payout processing until the webhook settles it', function () {
    orgpFakeTransfer('pending');
    [$organization, $owner] = orgpClinic();
    $share = orgpShare($organization, 6000);

    orgpWithdraw($this, $owner, $organization);

    expect(OrganizationPayout::query()->sole()->status)->toBe(CounsellorPayoutStatusEnum::processing->value)
        ->and($share->fresh()->status)->toBe(OrganizationEarningStatusEnum::processing->value);
    Notification::assertNothingSent();
});

// ---- The webhook ----

test('a transfer.success for an org_payout_ reference settles that organisation payout, only its own processing shares', function () {
    orgpFakeTransfer('pending');
    [$organization, $owner] = orgpClinic();
    $share = orgpShare($organization, 6000);
    orgpWithdraw($this, $owner, $organization);
    $payout = OrganizationPayout::query()->sole();
    // A share pointing at this payout but no longer held by it, and another payout's share: neither moves.
    $reversed = orgpShare($organization, 1000, ['status' => OrganizationEarningStatusEnum::reversed->value, 'organization_payout_id' => $payout->id]);
    $other = OrganizationPayout::factory()->create(['organization_id' => $organization->id, 'status' => CounsellorPayoutStatusEnum::processing->value]);
    $othersShare = orgpShare($organization, 1000, ['status' => OrganizationEarningStatusEnum::processing->value, 'organization_payout_id' => $other->id]);
    $counsellorPayout = CounsellorPayout::factory()->create(['counsellor_id' => Counsellor::factory()->create(['user_id' => User::factory()->adult()])->id, 'status' => CounsellorPayoutStatusEnum::processing->value]);

    orgpWebhook('transfer.success', $payout);

    expect($payout->fresh()->status)->toBe(CounsellorPayoutStatusEnum::succeeded->value)
        ->and($payout->statusHistories()->latest('id')->first()->source)->toBe(CounsellorPayoutStatusSourceEnum::webhook->value)
        ->and($share->fresh()->status)->toBe(OrganizationEarningStatusEnum::paidOut->value)
        ->and($reversed->fresh()->status)->toBe(OrganizationEarningStatusEnum::reversed->value)
        ->and($othersShare->fresh()->status)->toBe(OrganizationEarningStatusEnum::processing->value)
        ->and($other->fresh()->status)->toBe(CounsellorPayoutStatusEnum::processing->value)
        ->and($counsellorPayout->fresh()->status)->toBe(CounsellorPayoutStatusEnum::processing->value);
});

test('a transfer.failed or transfer.reversed returns the shares to pending, and reverses a share refunded meanwhile', function (string $event) {
    orgpFakeTransfer('pending');
    [$organization, $owner, $admin] = orgpClinic();
    $kept = orgpShare($organization, 6000);
    $refunded = orgpShare($organization, 3000);
    orgpWithdraw($this, $owner, $organization);
    $payout = OrganizationPayout::query()->sole();
    $refund = Refund::factory()->create(['transaction_id' => $refunded->transaction_id, 'amount' => 10000, 'status' => RefundStatusEnum::pending->value]);
    RecordRefundStatusAction::new()->execute($refund, RefundStatusEnum::success->value, RefundStatusSourceEnum::webhook->value);

    orgpWebhook($event, $payout, ['reason' => 'Account closed']);

    expect($payout->fresh()->status)->toBe(CounsellorPayoutStatusEnum::failed->value)
        ->and($payout->fresh()->failure_reason)->toBe('Account closed')
        ->and($kept->fresh()->status)->toBe(OrganizationEarningStatusEnum::pending->value)
        ->and($refunded->fresh()->status)->toBe(OrganizationEarningStatusEnum::reversed->value)
        ->and($refunded->statusHistories()->latest('id')->first()->source)->toBe(OrganizationEarningStatusSourceEnum::refundReconciliation->value);
    Notification::assertSentTo([$owner, $admin], OrganizationPayoutStatusNotification::class);
})->with(['transfer.failed', 'transfer.reversed']);

test('a settled organisation payout is final: a later different event, or a replay, changes nothing and tells no one again', function () {
    orgpFakeTransfer('success');
    [$organization, $owner] = orgpClinic();
    $share = orgpShare($organization, 6000);
    orgpWithdraw($this, $owner, $organization);
    $payout = OrganizationPayout::query()->sole();

    orgpWebhook('transfer.failed', $payout);
    orgpWebhook('transfer.success', $payout);

    expect($payout->fresh()->status)->toBe(CounsellorPayoutStatusEnum::succeeded->value)
        ->and($share->fresh()->status)->toBe(OrganizationEarningStatusEnum::paidOut->value);
    Notification::assertSentToTimes($owner, OrganizationPayoutStatusNotification::class, 1);
});

test('the webhook routes by reference: counsellor references as before, unknown organisation references ignored', function () {
    $counsellorPayout = CounsellorPayout::factory()->create(['counsellor_id' => Counsellor::factory()->create(['user_id' => User::factory()->adult()])->id, 'status' => CounsellorPayoutStatusEnum::processing->value]);
    [$organization] = orgpClinic();
    $organizationPayout = OrganizationPayout::factory()->create(['organization_id' => $organization->id, 'status' => CounsellorPayoutStatusEnum::processing->value]);

    orgpWebhook('transfer.success', $counsellorPayout);
    orgpWebhook('transfer.success', 'org_payout_'.fake()->uuid());
    orgpWebhook('transfer.success', 'payout_'.fake()->uuid());

    expect($counsellorPayout->fresh()->status)->toBe(CounsellorPayoutStatusEnum::succeeded->value)
        ->and($organizationPayout->fresh()->status)->toBe(CounsellorPayoutStatusEnum::processing->value);

    // A counsellor reference is never looked up as an organisation payout, even if one carried it.
    $lookalike = OrganizationPayout::factory()->create(['organization_id' => $organization->id, 'reference' => 'payout_lookalike', 'status' => CounsellorPayoutStatusEnum::processing->value]);
    orgpWebhook('transfer.failed', $lookalike);
    expect($lookalike->fresh()->status)->toBe(CounsellorPayoutStatusEnum::processing->value);
});

test('a signed transfer webhook for an organisation payout is routed at the real endpoint', function () {
    $secret = 'orgp_secret';
    config(['services.paystack.secret_key' => $secret]);
    [$organization] = orgpClinic();
    $payout = OrganizationPayout::factory()->create(['organization_id' => $organization->id, 'status' => CounsellorPayoutStatusEnum::processing->value]);
    $payload = ['event' => 'transfer.success', 'data' => ['reference' => $payout->reference, 'amount' => $payout->amount, 'currency' => 'GHS']];
    $raw = json_encode($payload);

    $this->postJson('/api/paystack/webhook', $payload, ['x-paystack-signature' => hash_hmac('sha512', $raw, $secret)])->assertOk();

    expect($payout->fresh()->status)->toBe(CounsellorPayoutStatusEnum::succeeded->value);
});

test('a transfer webhook whose amount or currency is not the payout\'s is never recorded, for organisation and counsellor payouts', function (array $mismatch) {
    [$organization, $owner] = orgpClinic();
    orgpFakeTransfer('pending');
    $share = orgpShare($organization, 6000);
    orgpWithdraw($this, $owner, $organization);
    $organizationPayout = OrganizationPayout::query()->sole();
    $counsellorPayout = CounsellorPayout::factory()->create(['counsellor_id' => Counsellor::factory()->create(['user_id' => User::factory()->adult()])->id, 'status' => CounsellorPayoutStatusEnum::processing->value]);

    expect(fn () => orgpWebhook('transfer.success', $organizationPayout, $mismatch))->toThrow(RuntimeException::class)
        ->and(fn () => orgpWebhook('transfer.failed', $counsellorPayout, $mismatch))->toThrow(RuntimeException::class);

    expect($organizationPayout->fresh()->status)->toBe(CounsellorPayoutStatusEnum::processing->value)
        ->and($share->fresh()->status)->toBe(OrganizationEarningStatusEnum::processing->value)
        ->and($counsellorPayout->fresh()->status)->toBe(CounsellorPayoutStatusEnum::processing->value);

    // The same events with the right amount and currency settle both.
    orgpWebhook('transfer.success', $organizationPayout);
    orgpWebhook('transfer.failed', $counsellorPayout);
    expect($organizationPayout->fresh()->status)->toBe(CounsellorPayoutStatusEnum::succeeded->value)
        ->and($share->fresh()->status)->toBe(OrganizationEarningStatusEnum::paidOut->value)
        ->and($counsellorPayout->fresh()->status)->toBe(CounsellorPayoutStatusEnum::failed->value);
})->with([
    'another amount' => [['amount' => 1]],
    'another currency' => [['currency' => 'USD']],
    'no amount' => [['amount' => null]],
]);

test('a retry refused with a 4xx after an earlier send asks Paystack: a matching answer settles, a mismatch is left pending', function (int $amount, string $expected) {
    [$organization, $owner] = orgpClinic();
    $share = orgpShare($organization, 6000);
    $payout = orgpQueuedPayout($organization, $owner);
    $payout->forceFill(['send_attempted_at' => now()->subMinutes(3)])->save();
    Http::fake([
        '*/transfer/verify/*' => Http::response(['status' => true, 'data' => ['reference' => $payout->reference, 'amount' => $amount, 'currency' => 'GHS', 'transfer_code' => 'TRF_lookup', 'status' => 'success']], 200),
        '*/transfer' => Http::response(['status' => false, 'message' => 'Duplicate Transfer Reference'], 400),
    ]);

    if ($expected === 'SUCCEEDED') {
        orgpRunJob($payout);

        expect($payout->fresh()->status)->toBe(CounsellorPayoutStatusEnum::succeeded->value)
            ->and($payout->fresh()->transfer_code)->toBe('TRF_lookup')
            ->and($payout->statusHistories()->latest('id')->first()->source)->toBe(CounsellorPayoutStatusSourceEnum::retryLookup->value)
            ->and($share->fresh()->status)->toBe(OrganizationEarningStatusEnum::paidOut->value);

        return;
    }

    expect(fn () => orgpRunJob($payout))->toThrow(RequestException::class);
    expect($payout->fresh()->status)->toBe(CounsellorPayoutStatusEnum::pending->value)
        ->and($share->fresh()->status)->toBe(OrganizationEarningStatusEnum::processing->value);
})->with([
    'the same amount' => [6000, 'SUCCEEDED'],
    'another amount' => [5999, 'PENDING'],
]);

test('a payout queued before organisation payouts were switched off is not sent; its shares come back and the webhook still settles others', function () {
    orgpFakeTransfer();
    [$organization, $owner, $admin] = orgpClinic();
    $kept = orgpShare($organization, 6000);
    $refunded = orgpShare($organization, 3000);
    $payout = orgpQueuedPayout($organization, $owner);
    $refund = Refund::factory()->create(['transaction_id' => $refunded->transaction_id, 'amount' => 10000, 'status' => RefundStatusEnum::pending->value]);
    RecordRefundStatusAction::new()->execute($refund, RefundStatusEnum::success->value, RefundStatusSourceEnum::webhook->value);
    $inFlight = OrganizationPayout::factory()->create(['organization_id' => $organization->id, 'status' => CounsellorPayoutStatusEnum::processing->value]);
    config(['payments.organization_revenue_share.enabled' => false]);

    orgpRunJob($payout);

    expect($payout->fresh()->status)->toBe(CounsellorPayoutStatusEnum::failed->value)
        ->and($payout->fresh()->failure_reason)->toBe(ProcessOrganizationPayoutJob::NOT_SENT_DISABLED)
        ->and($kept->fresh()->status)->toBe(OrganizationEarningStatusEnum::pending->value)
        ->and($refunded->fresh()->status)->toBe(OrganizationEarningStatusEnum::reversed->value);
    Http::assertNothingSent();
    Notification::assertSentTo([$owner, $admin], OrganizationPayoutStatusNotification::class);

    // The webhook is never gated: a payout already in flight still settles.
    orgpWebhook('transfer.success', $inFlight);
    expect($inFlight->fresh()->status)->toBe(CounsellorPayoutStatusEnum::succeeded->value);
});

test('an owner of one organisation can\'t withdraw another\'s balance', function () {
    orgpFakeTransfer();
    [, $ownerOfA] = orgpClinic(['name' => 'Orgp Clinic A']);
    [$organizationB] = orgpClinic(['name' => 'Orgp Clinic B']);
    $share = orgpShare($organizationB, 6000);

    orgpWithdraw($this, $ownerOfA, $organizationB)->assertSessionHasErrors('alert');

    expect(OrganizationPayout::query()->count())->toBe(0)
        ->and($share->fresh()->status)->toBe(OrganizationEarningStatusEnum::pending->value);
    Http::assertNothingSent();
});

test('a payout not sent because of a hold stores a fixed English reason, not the dashboard sentence', function () {
    orgpFakeTransfer();
    [$organization, $owner] = orgpClinic();
    orgpShare($organization, 6000);
    $payout = orgpQueuedPayout($organization, $owner);
    $organization->suspendBilling('Retainer invoice settlement failed.');

    orgpRunJob($payout);

    expect($payout->fresh()->failure_reason)->toBe(GetOrganizationPayoutHoldAction::failureReason(GetOrganizationPayoutHoldAction::BILLING_SUSPENDED))
        ->and($payout->fresh()->failure_reason)->toBe("Not sent: the organisation's billing is suspended.");
});

// ---- What the organisation is told ----

test('the notification says only the amount, currency, status and date -- never a client, therapy, counsellor or reference', function () {
    orgpFakeTransfer('success');
    [$organization, $owner] = orgpClinic(['name' => 'Orgp Named Clinic']);
    orgpShare($organization, 6000);
    orgpWithdraw($this, $owner, $organization);
    $payout = OrganizationPayout::query()->sole();
    $checked = false;

    Notification::assertSentTo($owner, OrganizationPayoutStatusNotification::class, function (OrganizationPayoutStatusNotification $notification) use ($owner, $payout, &$checked) {
        $mail = $notification->toMail($owner);
        $data = $notification->toArray($owner);
        $entry = OrganizationPayoutStatusNotification::present($data);
        $text = implode(' ', [$mail->subject, ...$mail->introLines, ...$mail->outroLines, json_encode($data), $entry->title, $entry->message]);

        expect(array_keys($data))->toBe(['organizationId', 'organizationName', 'amount', 'currency', 'status', 'date', 'simulated'])
            ->and($text)->toContain('GHS 60.00')->toContain('was sent')
            ->and($text)->not->toContain($payout->reference)->not->toContain('Orgpclient')->not->toContain('Orgp Private Therapy')
            ->not->toContain(ORGP_RECIPIENT)->not->toContain('TRF_orgp');
        $checked = true;

        return true;
    });
    expect($checked)->toBeTrue();
});

// ---- The flag ----

test('with the revenue share off, the routes are a 404 and the sections are hidden', function () {
    config(['payments.organization_revenue_share.enabled' => false]);
    [$organization, $owner] = orgpClinic();
    orgpShare($organization, 6000);
    $platformAdmin = orgpPlatformAdmin();

    orgpWithdraw($this, $owner, $organization)->assertNotFound();
    orgpAdminStart($this, $platformAdmin, $organization)->assertNotFound();
    $this->actingAs($owner)->get(route('organizations.dashboard', ['organizationId' => $organization->id]))
        ->assertInertia(fn ($page) => $page->where('payouts', null));
    // SCRUM-554: and the organisation tab isn't offered -- asking for it shows the default tab.
    $this->actingAs($platformAdmin)->get(route('administrator.payouts', ['tab' => 'organisations']))
        ->assertInertia(fn ($page) => $page->where('organizationPayouts', null)->where('payableOrganizations', null)->where('tab', 'counsellors'));

    expect(OrganizationPayout::query()->count())->toBe(0);
});

// ---- The dashboard and the admin page ----

test('the dashboard shows owners and admins the balance, the minimum, other currencies and recent payouts; only an owner may withdraw', function () {
    [$organization, $owner, $admin] = orgpClinic();
    orgpShare($organization, 6000);
    orgpShare($organization, 2500, ['currency' => 'USD']);
    $refunding = orgpShare($organization, 3000);
    orgpRefund($refunding, RefundStatusEnum::pending->value);
    OrganizationPayout::factory()->create(['organization_id' => $organization->id, 'amount' => 7200, 'status' => CounsellorPayoutStatusEnum::succeeded->value]);

    $this->actingAs($owner)->get(route('organizations.dashboard', ['organizationId' => $organization->id]))
        ->assertInertia(fn ($page) => $page
            ->where('payouts.currency', 'GHS')
            ->where('payouts.available', 6000)
            ->where('payouts.minimum', 5000)
            ->where('payouts.otherBalances', [['currency' => 'USD', 'amount' => 2500]])
            ->where('payouts.hold', null)
            ->where('payouts.isOwner', true)
            ->where('payouts.canWithdraw', true)
            ->has('payouts.payouts', 1)
            ->where('payouts.payouts.0.amount', 7200)
            ->where('payouts.payouts.0.status', 'SUCCEEDED')
            ->missing('payouts.payouts.0.reference'));

    $this->actingAs($admin)->get(route('organizations.dashboard', ['organizationId' => $organization->id]))
        ->assertInertia(fn ($page) => $page->where('payouts.isOwner', false)->where('payouts.canWithdraw', false)->where('payouts.available', 6000));
});

test('the dashboard says why payouts are held', function () {
    [$organization, $owner] = orgpClinic();
    orgpShare($organization, 6000);
    $organization->payoutAccount()->update(['usable_from' => now()->addDay()]);

    $this->actingAs($owner)->get(route('organizations.dashboard', ['organizationId' => $organization->id]))
        ->assertInertia(fn ($page) => $page
            ->where('payouts.hold', GetOrganizationPayoutHoldAction::ACCOUNT_WAITING)
            ->where('payouts.holdMessage', GetOrganizationPayoutHoldAction::message(GetOrganizationPayoutHoldAction::ACCOUNT_WAITING))
            ->where('payouts.canWithdraw', false));
});

test('the admin payouts page lists organisations with something to pay and recent organisation payouts', function () {
    [$organization] = orgpClinic(['name' => 'Orgp Listed Clinic']);
    orgpShare($organization, 6000);
    [$held] = orgpClinic(['name' => 'Orgp Held Clinic'], withAccount: false);
    orgpShare($held, 6000);
    $payout = OrganizationPayout::factory()->create(['organization_id' => $organization->id, 'status' => CounsellorPayoutStatusEnum::failed->value, 'failure_reason' => 'Account closed']);

    $this->actingAs(orgpPlatformAdmin())->get(route('administrator.payouts', ['tab' => 'organisations']))
        ->assertInertia(fn ($page) => $page
            ->has('payableOrganizations.data', 2)
            ->where('payableOrganizations.data.0.name', 'Orgp Listed Clinic')
            ->where('payableOrganizations.data.0.canStart', true)
            ->where('payableOrganizations.data.1.canStart', false)
            ->where('payableOrganizations.data.1.hold', GetOrganizationPayoutHoldAction::NO_ACCOUNT)
            ->where('organizationPayouts.data.0.reference', $payout->reference)
            ->where('organizationPayouts.data.0.failureReason', 'Account closed'));
});

test('the hold rule, directly: the first hold that applies, or none', function () {
    [$organization] = orgpClinic();
    $action = GetOrganizationPayoutHoldAction::new();

    expect($action->execute($organization, $organization->payoutAccount))->toBeNull();

    $organization->suspendBilling('x');
    $organization->forceFill(['verified_at' => null])->save();
    expect($action->execute($organization, $organization->payoutAccount))->toBe(GetOrganizationPayoutHoldAction::NOT_ELIGIBLE);

    expect(fn () => TriggerOrganizationPayoutAction::new()->execute(OrganizationDTO::new()->fromArray(['user' => $organization->admins()->first(), 'organization' => $organization])))
        ->toThrow(PayoutException::class);
});

// ---- Seed data ----

test('the demo seed: a clinic that can withdraw GHS 63.00 (not the share being refunded), a past payout, and a held clinic', function () {
    orgpFakeTransfer('failed', 401);
    $this->seed(OrganizationPayoutDemoSeeder::class);
    $this->seed(OrganizationPayoutDemoSeeder::class);

    $owner = User::query()->where('username', OrganizationPayoutDemoSeeder::OWNER)->sole();
    $ready = Organization::query()->where('name', OrganizationPayoutDemoSeeder::CLINIC.' -- Ready')->sole();
    $waiting = Organization::query()->where('name', OrganizationPayoutDemoSeeder::CLINIC.' -- Waiting')->sole();

    expect($ready->organizationPayouts()->sole()->status)->toBe(CounsellorPayoutStatusEnum::succeeded->value)
        ->and($ready->organizationEarnings()->where('status', 'PAID_OUT')->count())->toBe(2)
        ->and($ready->organizationEarnings()->whereBeingRefunded()->count())->toBe(1);

    $this->actingAs($owner)->get(route('organizations.dashboard', ['organizationId' => $waiting->id]))
        ->assertInertia(fn ($page) => $page->where('payouts.hold', GetOrganizationPayoutHoldAction::ACCOUNT_WAITING));

    orgpWithdraw($this, $owner, $ready)->assertSessionHasNoErrors();

    // In development there is no Paystack key: refused, and the two shares are back.
    $payout = $ready->organizationPayouts()->latest('id')->first();
    expect($payout->amount)->toBe(6300)
        ->and($payout->status)->toBe(CounsellorPayoutStatusEnum::failed->value)
        ->and($ready->organizationEarnings()->where('status', 'PENDING')->whereNotBeingRefunded()->sum('amount'))->toEqual(6300);
});

// ---- SCRUM-553: platform administrators emailed when an organisation payout fails ----

test('a failed organisation payout emails two platform administrators once -- not on success, not on a repeat webhook', function () {
    orgpFakeTransfer('pending');
    [$organization, $owner] = orgpClinic(['name' => 'Orgp Failing Clinic']);
    $kept = orgpShare($organization, 6000);
    $refunded = orgpShare($organization, 3000);
    $admins = collect([orgpPlatformAdmin(), orgpPlatformAdmin(), orgpPlatformAdmin()]);
    orgpWithdraw($this, $owner, $organization);
    $payout = OrganizationPayout::query()->sole();
    $refund = Refund::factory()->create(['transaction_id' => $refunded->transaction_id, 'amount' => 10000, 'status' => RefundStatusEnum::pending->value]);
    RecordRefundStatusAction::new()->execute($refund, RefundStatusEnum::success->value, RefundStatusSourceEnum::webhook->value);

    orgpWebhook('transfer.failed', $payout, ['reason' => 'Account closed']);
    orgpWebhook('transfer.failed', $payout, ['reason' => 'Account closed']);

    $mailed = $admins->filter(fn (User $admin) => Notification::sent($admin, OrganizationPayoutFailedAdminNotification::class)->isNotEmpty());
    expect($mailed)->toHaveCount(2);
    $mailed->each(fn (User $admin) => Notification::assertSentToTimes($admin, OrganizationPayoutFailedAdminNotification::class, 1));
    Notification::assertNotSentTo($owner, OrganizationPayoutFailedAdminNotification::class);

    $notification = Notification::sent($mailed->first(), OrganizationPayoutFailedAdminNotification::class)->first();
    $mail = json_encode($notification->toMail($mailed->first())->toArray());
    expect($notification->via($mailed->first()))->toBe(['mail'])
        ->and($mail)->toContain('Orgp Failing Clinic')
        ->toContain('GHS 90.00')
        ->toContain($payout->reference)
        ->toContain('GHS 60.00 went back')
        ->toContain('GHS 30.00 was reversed')
        ->toContain('owners and admins have been told')
        ->toContain('Reject its payout account')
        ->toContain('org_payouts_status=FAILED')
        ->not->toContain(ORGP_RECIPIENT);
});

test('a successful organisation payout emails no platform administrator', function () {
    orgpFakeTransfer();
    [$organization, $owner] = orgpClinic();
    orgpShare($organization, 6000);
    orgpPlatformAdmin();

    orgpWithdraw($this, $owner, $organization)->assertSessionHasNoErrors();

    expect(OrganizationPayout::query()->sole()->status)->toBe(CounsellorPayoutStatusEnum::succeeded->value);
    Notification::assertNotSentTo(User::query()->whereAdmin()->get(), OrganizationPayoutFailedAdminNotification::class);
});

test('a payout not sent because of a hold is not emailed to administrators (the organisation is still told)', function () {
    orgpFakeTransfer();
    [$organization, $owner] = orgpClinic();
    orgpShare($organization, 6000);
    $platformAdmin = orgpPlatformAdmin();
    $payout = orgpQueuedPayout($organization, $owner);
    $organization->fresh()->suspendBilling('Retainer invoice settlement failed.');

    orgpRunJob($payout);

    expect($payout->fresh()->status)->toBe(CounsellorPayoutStatusEnum::failed->value);
    Notification::assertSentTo($owner, OrganizationPayoutStatusNotification::class);
    Notification::assertNotSentTo($platformAdmin, OrganizationPayoutFailedAdminNotification::class);
});

test('a transfer Paystack refuses when the job sends it emails administrators, never one who helps run the organisation', function () {
    orgpFakeTransfer('failed');
    [$organization, $owner, $admin] = orgpClinic();
    orgpShare($organization, 6000);
    // A platform administrator who is also an admin of this organisation: never chosen.
    $admin->administrator()->create(['type' => AdministratorTypeEnum::super->value]);
    $outsider = orgpPlatformAdmin();

    orgpWithdraw($this, $owner, $organization);

    expect(OrganizationPayout::query()->sole()->status)->toBe(CounsellorPayoutStatusEnum::failed->value);
    Notification::assertSentToTimes($outsider, OrganizationPayoutFailedAdminNotification::class, 1);
    Notification::assertNotSentTo($admin, OrganizationPayoutFailedAdminNotification::class);
});

test('a payout not sent because its account changed is emailed to administrators', function () {
    orgpFakeTransfer();
    [$organization, $owner] = orgpClinic();
    orgpShare($organization, 6000);
    $platformAdmin = orgpPlatformAdmin();
    $payout = orgpQueuedPayout($organization, $owner);
    $organization->payoutAccount()->update(['revision' => 4]);

    orgpRunJob($payout);

    expect($payout->fresh()->failure_reason)->toBe(ProcessOrganizationPayoutJob::NOT_SENT_ACCOUNT_CHANGED);
    Notification::assertSentTo($platformAdmin, OrganizationPayoutFailedAdminNotification::class);
});

test('the failure reason in the administrators\' email is cleaned and cut short', function () {
    expect(OrganizationPayoutFailedAdminNotification::cleanReason("Bad\x00\x07 account\r\n<b>".str_repeat('x', 400)))
        ->toStartWith('Bad account <b>')
        ->not->toContain("\x00")->not->toContain("\n")
        ->and(mb_strlen(OrganizationPayoutFailedAdminNotification::cleanReason(str_repeat('y', 400))))->toBeLessThanOrEqual(OrganizationPayoutFailedAdminNotification::REASON_MAX + 3)
        ->and(OrganizationPayoutFailedAdminNotification::cleanReason("  \x01 "))->toBeNull();
});
