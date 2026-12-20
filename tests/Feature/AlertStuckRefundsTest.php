<?php

use App\Actions\Transaction\AlertStuckRefundsAction;
use App\Enums\RefundStatusEnum;
use App\Enums\RefundStatusSourceEnum;
use App\Models\Administrator;
use App\Models\Counsellor;
use App\Models\CounsellorEarning;
use App\Models\Organization;
use App\Models\Refund;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use App\Notifications\RefundExecutionFailedNotification;
use App\Notifications\RefundStuckAdminNotification;
use App\Notifications\RefundSucceededNotification;
use Database\Seeders\StuckRefundDemoSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

// SCRUM-549: refunds stuck in PENDING or PROCESSING are looked up with Paystack once a day; a definite answer is
// recorded, and one still unsettled is alerted to the platform administrators once.

function stkrAdmin(array $attributes = []): User
{
    return User::factory()->adult()->has(Administrator::factory())->create(['email_verified_at' => now(), ...$attributes]);
}

// A refund of GHS 50.00 approved $days days ago, in $status, with Paystack's refund id when $paystackId is given.
function stkrRefund(int $days = 4, string $status = 'PROCESSING', ?string $paystackId = '7001', array $attributes = []): Refund
{
    $client = User::factory()->adult()->create(['firstName' => 'Stkrclientfirst', 'lastName' => 'Stkrclientlast']);
    $therapy = Therapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $client->id]);
    $transaction = Transaction::factory()->create([
        'for_type' => Therapy::class, 'for_id' => $therapy->id, 'reference' => 'stkr_txn_'.uniqid(), 'status' => 'SUCCESS',
        'amount' => 5000, 'currency' => 'GHS',
    ]);

    $refund = Refund::factory()->create([
        'transaction_id' => $transaction->id, 'requested_by_id' => $client->id, 'reference' => 'stkr_ref_'.uniqid(),
        'paystack_refund_id' => $paystackId, 'amount' => 5000, 'currency' => 'GHS', 'status' => $status,
        'reason' => 'Stkr private reason text', ...$attributes,
    ]);
    Refund::query()->whereKey($refund->id)->update(['created_at' => now()->subDays($days)]);

    return $refund->fresh();
}

// Paystack's GET /refund/{id} answer for $refund.
function stkrLookup(Refund $refund, string $status, array $overrides = []): array
{
    return ['status' => true, 'data' => [
        'id' => (int) $refund->paystack_refund_id, 'status' => $status, 'transaction_reference' => $refund->transaction->reference,
        'amount' => $refund->amount, 'currency' => $refund->currency, ...$overrides,
    ]];
}

beforeEach(function () {
    Notification::fake();
});

test('a definite success from Paystack is recorded, and nobody is alerted', function () {
    $admin = stkrAdmin();
    $refund = stkrRefund();
    Http::fake(['*/refund/7001' => Http::response(stkrLookup($refund, 'processed'))]);

    expect(AlertStuckRefundsAction::new()->execute())->toBe(['resolved' => 1, 'alerted' => 0, 'stillStuck' => 0]);

    $refund->refresh();
    expect($refund->status)->toBe(RefundStatusEnum::success->value)
        ->and($refund->stuck_alerted_at)->toBeNull()
        ->and($refund->statusHistories()->latest('id')->first()->source)->toBe(RefundStatusSourceEnum::stuckLookup->value);
    Notification::assertNotSentTo($admin, RefundStuckAdminNotification::class);
    Notification::assertSentTo($refund->requestedBy, RefundSucceededNotification::class);
});

test('a definite failure from Paystack is recorded the usual way (its own alert), not as stuck', function () {
    stkrAdmin();
    $refund = stkrRefund(status: 'PENDING');
    Http::fake(['*/refund/7001' => Http::response(stkrLookup($refund, 'failed'))]);

    AlertStuckRefundsAction::new()->execute();

    expect($refund->fresh()->status)->toBe(RefundStatusEnum::failed->value);
    Notification::assertSentTimes(RefundExecutionFailedNotification::class, 1);
    Notification::assertNotSentTo(User::query()->whereAdmin()->get(), RefundStuckAdminNotification::class);
});

test('an unclear answer leaves the refund as it is and alerts the administrators', function (Closure $answer) {
    [$one, $two] = [stkrAdmin(), stkrAdmin()];
    $refund = stkrRefund();
    Http::fake(['*/refund/7001' => $answer($refund)]);

    expect(AlertStuckRefundsAction::new()->execute())->toBe(['resolved' => 0, 'alerted' => 1, 'stillStuck' => 0]);

    $refund->refresh();
    expect($refund->status)->toBe(RefundStatusEnum::processing->value)
        ->and($refund->stuck_alerted_at)->not->toBeNull()
        ->and($refund->statusHistories()->where('source', RefundStatusSourceEnum::stuckLookup->value)->exists())->toBeFalse();
    Notification::assertSentToTimes($one, RefundStuckAdminNotification::class, 1);
    Notification::assertSentToTimes($two, RefundStuckAdminNotification::class, 1);
})->with([
    'still pending at Paystack' => [fn () => fn (Refund $refund) => Http::response(stkrLookup($refund, 'pending'))],
    'needs attention' => [fn () => fn (Refund $refund) => Http::response(stkrLookup($refund, 'needs-attention'))],
    'a record that is not this refund' => [fn () => fn (Refund $refund) => Http::response(stkrLookup($refund, 'processed', ['amount' => 1]))],
    'not found' => [fn () => fn () => Http::response(['status' => false], 404)],
    'Paystack down' => [fn () => fn () => Http::response(['status' => false], 503)],
    'unreachable' => [fn () => fn () => throw new ConnectionException('timed out')],
]);

test('a refund Paystack never gave an id is not looked up, and is alerted', function () {
    $admin = stkrAdmin();
    $refund = stkrRefund(status: 'PENDING', paystackId: null);
    Http::fake();

    AlertStuckRefundsAction::new()->execute();

    Http::assertNothingSent();
    expect($refund->fresh()->status)->toBe(RefundStatusEnum::pending->value);
    Notification::assertSentTo($admin, RefundStuckAdminNotification::class);
});

test('running again never alerts twice for the same refund, but keeps asking Paystack', function () {
    $admin = stkrAdmin();
    $refund = stkrRefund();
    Http::fake(['*/refund/7001' => Http::sequence()
        ->push(stkrLookup($refund, 'pending'))
        ->push(stkrLookup($refund, 'pending'))
        ->push(stkrLookup($refund, 'processed'))]);

    AlertStuckRefundsAction::new()->execute();
    $alertedAt = $refund->fresh()->stuck_alerted_at;
    $this->travel(1)->days();
    expect(AlertStuckRefundsAction::new()->execute())->toBe(['resolved' => 0, 'alerted' => 0, 'stillStuck' => 1]);

    Notification::assertSentToTimes($admin, RefundStuckAdminNotification::class, 1);
    expect($refund->fresh()->stuck_alerted_at->equalTo($alertedAt))->toBeTrue();

    // Settled on a later run: recorded, still no second alert.
    $this->travel(1)->days();
    expect(AlertStuckRefundsAction::new()->execute())->toBe(['resolved' => 1, 'alerted' => 0, 'stillStuck' => 0]);
    expect($refund->fresh()->status)->toBe(RefundStatusEnum::success->value);
    Notification::assertSentToTimes($admin, RefundStuckAdminNotification::class, 1);
    Http::assertSentCount(3);
});

test('a refund already claimed by another run is not alerted again', function () {
    $admin = stkrAdmin();
    $refund = stkrRefund(paystackId: null, attributes: ['stuck_alerted_at' => null]);
    Refund::query()->whereKey($refund->id)->update(['stuck_alerted_at' => now()->subHour()]);

    expect(AlertStuckRefundsAction::new()->execute())->toBe(['resolved' => 0, 'alerted' => 0, 'stillStuck' => 1]);
    Notification::assertNotSentTo($admin, RefundStuckAdminNotification::class);
});

test('refunds under the threshold, or settled, are left alone', function () {
    $admin = stkrAdmin();
    stkrRefund(days: 2);
    stkrRefund(days: 10, status: 'SUCCESS');
    stkrRefund(days: 10, status: 'FAILED');
    Http::fake();

    expect(AlertStuckRefundsAction::new()->execute())->toBe(['resolved' => 0, 'alerted' => 0, 'stillStuck' => 0]);

    Http::assertNothingSent();
    Notification::assertNotSentTo($admin, RefundStuckAdminNotification::class);
});

test('the threshold is configurable', function () {
    $admin = stkrAdmin();
    stkrRefund(days: 4, paystackId: null);

    config(['payments.stuck_refund_alert_after_days' => 5]);
    AlertStuckRefundsAction::new()->execute();
    Notification::assertNotSentTo($admin, RefundStuckAdminNotification::class);

    config(['payments.stuck_refund_alert_after_days' => 4]);
    AlertStuckRefundsAction::new()->execute();
    Notification::assertSentTo($admin, RefundStuckAdminNotification::class);
});

test('an administrator involved in the payment is not the one told', function () {
    $refund = stkrRefund(paystackId: null);
    $payer = $refund->requestedBy;
    $payer->administrator()->save(Administrator::factory()->make());
    $counsellorAdmin = stkrAdmin();
    $counsellor = Counsellor::factory()->create(['user_id' => $counsellorAdmin->id]);
    CounsellorEarning::factory()->create(['transaction_id' => $refund->transaction_id, 'counsellor_id' => $counsellor->id]);
    $other = stkrAdmin();

    AlertStuckRefundsAction::new()->execute();

    Notification::assertSentTo($other, RefundStuckAdminNotification::class);
    Notification::assertNotSentTo($payer, RefundStuckAdminNotification::class);
    Notification::assertNotSentTo($counsellorAdmin, RefundStuckAdminNotification::class);
});

test('with nobody to tell, the refund is not marked alerted, so the next run tries again', function () {
    $refund = stkrRefund(paystackId: null);

    expect(AlertStuckRefundsAction::new()->execute())->toBe(['resolved' => 0, 'alerted' => 0, 'stillStuck' => 1]);
    expect($refund->fresh()->stuck_alerted_at)->toBeNull();

    $admin = stkrAdmin();
    AlertStuckRefundsAction::new()->execute();
    Notification::assertSentTo($admin, RefundStuckAdminNotification::class);
    expect($refund->fresh()->stuck_alerted_at)->not->toBeNull();
});

test('the alert names no client, reason or reference -- the internal id, amount, status, age and a link', function () {
    $admin = stkrAdmin();
    $refund = stkrRefund(days: 5, paystackId: null);

    AlertStuckRefundsAction::new()->execute();

    Notification::assertSentTo($admin, RefundStuckAdminNotification::class, function (RefundStuckAdminNotification $notification) use ($admin, $refund) {
        $mail = (string) $notification->toMail($admin)->render();
        $saved = json_encode($notification->toArray($admin));
        $entry = RefundStuckAdminNotification::present($notification->toArray($admin));

        foreach ([$mail, $saved, $entry->title.' '.$entry->message] as $text) {
            expect($text)->not->toContain('Stkrclientfirst')->not->toContain('Stkrclientlast')->not->toContain('Stkr private reason')
                ->not->toContain($refund->reference)->not->toContain($refund->transaction->reference)
                ->not->toContain($refund->requestedBy->email);
        }

        expect($mail)->toContain("Refund #{$refund->id}")->toContain('GHS 50.00')->toContain('status PROCESSING')->toContain('5 days')
            ->toContain(route('administrator.refund_requests'))
            ->and($notification->via($admin))->toBe(['database', 'mail'])
            ->and($entry->url)->toBe(route('administrator.refund_requests'));

        return true;
    });
});

test('the sweep is a command, scheduled daily on one server without overlapping', function () {
    Http::fake();
    $this->artisan('payments:alert-stuck-refunds')->assertSuccessful();

    $event = collect(app(Schedule::class)->events())->first(fn ($event) => $event->description === 'alert-stuck-refunds');

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('0 7 * * *')
        ->and($event->onOneServer)->toBeTrue()
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->expiresAt)->toBe(30)
        ->and($event->runInBackground)->toBeTrue();
});

test('the demo seeder gives one refund past the threshold to alert and one under it, and resets them on a re-run', function () {
    $admin = stkrAdmin();
    $this->seed(StuckRefundDemoSeeder::class);
    Http::fake();

    expect(AlertStuckRefundsAction::new()->execute())->toMatchArray(['alerted' => 1]);
    Http::assertNothingSent();
    $stuck = Refund::query()->where('reference', StuckRefundDemoSeeder::REFERENCE_STUCK)->sole();
    expect($stuck->stuck_alerted_at)->not->toBeNull()
        ->and(Refund::query()->where('reference', StuckRefundDemoSeeder::REFERENCE_RECENT)->sole()->stuck_alerted_at)->toBeNull()
        ->and(CounsellorEarning::query()->where('transaction_id', $stuck->transaction_id)->sole()->status)->toBe('PENDING');

    $this->seed(StuckRefundDemoSeeder::class);
    expect($stuck->fresh()->stuck_alerted_at)->toBeNull()
        ->and(Refund::query()->where('reference', 'like', 'stuckrefund_demo_%')->count())->toBe(2);
    AlertStuckRefundsAction::new()->execute();
    Notification::assertSentToTimes($admin, RefundStuckAdminNotification::class, 2);
});

// Security L2: the payer may not be whoever asked (a guardian asks for a ward's payment), and an organisation that
// financed the payment is involved too.
test('the payer and the admins of the organisation that financed the payment are not told either', function () {
    $refund = stkrRefund(paystackId: null);
    $payer = stkrAdmin();
    $orgAdmin = stkrAdmin();
    $organization = Organization::factory()->create();
    $organization->admins()->attach($orgAdmin->id, ['role' => 'OWNER']);
    $refund->transaction->forceFill(['user_id' => $payer->id, 'organization_id' => $organization->id])->save();
    $other = stkrAdmin();

    AlertStuckRefundsAction::new()->execute();

    Notification::assertSentTo($other, RefundStuckAdminNotification::class);
    Notification::assertNotSentTo([$payer, $orgAdmin], RefundStuckAdminNotification::class);
});

// Security L3: a status that isn't a string is never taken as an answer.
test('a lookup whose status is not a string is unclear', function () {
    $admin = stkrAdmin();
    $refund = stkrRefund();
    Http::fake(['*/refund/7001' => Http::response(stkrLookup($refund, 'pending', ['status' => ['processed']]))]);

    AlertStuckRefundsAction::new()->execute();

    expect($refund->fresh()->status)->toBe(RefundStatusEnum::processing->value);
    Notification::assertSentTo($admin, RefundStuckAdminNotification::class);
});

// Code review: an id, amount or currency that isn't a plain value is no match -- never a crash, never an answer.
test('a lookup whose id, amount or currency is not a plain value is unclear', function (array $overrides) {
    $admin = stkrAdmin();
    $refund = stkrRefund();
    Http::fake(['*/refund/7001' => Http::response(stkrLookup($refund, 'processed', $overrides))]);

    AlertStuckRefundsAction::new()->execute();

    expect($refund->fresh()->status)->toBe(RefundStatusEnum::processing->value);
    Notification::assertSentTo($admin, RefundStuckAdminNotification::class);
})->with([
    'id' => [['id' => ['7001']]],
    'amount' => [['amount' => ['5000']]],
    'currency' => [['currency' => ['GHS']]],
]);

test('an alert that reached nobody is logged with the refund id only', function () {
    $refund = stkrRefund(paystackId: null);
    Log::spy();

    AlertStuckRefundsAction::new()->execute();

    Log::shouldHaveReceived('warning')->with('A stuck refund alert reached nobody; it will be tried again on the next run.', ['refund_id' => $refund->id])->once();
});
