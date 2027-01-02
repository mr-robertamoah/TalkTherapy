<?php

use App\Enums\RequestStatusEnum;
use App\Enums\RequestTypeEnum;
use App\Enums\TransactionStatusEnum;
use App\Models\Administrator;
use App\Models\GroupTherapy;
use App\Models\Request;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use App\Support\SimulatedPayments;
use Database\Seeders\GuardianPaysForWardDemoSeeder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Notification;

// SCRUM-623 (SCRUM-593 M5): the guardian-pays demo (GuardianPaysForWardDemoSeeder) -- what it seeds is really payable by
// the guardian (the Guardian Hub's payables endpoint runs the payment's own checks), the organisation-covered ward has
// nothing to pay, and the guardian's payments show who paid. Helpers are file-local and gpws-prefixed (--parallel).

beforeEach(function () {
    config([
        'payments.simulated' => false,
        'services.paystack.secret_key' => 'sk_test_gpws', 'services.paystack.public_key' => 'pk_test_gpws',
    ]);
});

function gpwsUser(string $username): User
{
    return User::query()->where('username', $username)->sole();
}

function gpwsPayables(User $guardian, User $ward): array
{
    return test()->actingAs($guardian)
        ->getJson(route('guardian.wards.payables', ['ward' => $ward->id]))
        ->assertOk()
        ->json('data');
}

function gpwsRefundRequests(Transaction $transaction): Builder
{
    return Request::query()->whereMorphedTo('for', $transaction)->where('type', RequestTypeEnum::refund->value);
}

function gpwsPaymentRows(User $viewer): array
{
    test()->flushSession();

    return test()->actingAs($viewer)->get(route('payments'))->assertOk()->viewData('page')['props']['payments']['data'];
}

test('the guardian can pay for the ward\'s two 1:1s, members-only group place and per-session group session, and nothing for the covered ward', function () {
    $this->seed(GuardianPaysForWardDemoSeeder::class);

    $guardian = gpwsUser(GuardianPaysForWardDemoSeeder::GUARDIAN);
    $ward = gpwsUser(GuardianPaysForWardDemoSeeder::WARD);
    $therapy = Therapy::query()->where('name', GuardianPaysForWardDemoSeeder::TO_PAY_THERAPY)->sole();
    $ask = Therapy::query()->where('name', GuardianPaysForWardDemoSeeder::ASK_THERAPY)->sole();
    $group = GroupTherapy::query()->where('name', GuardianPaysForWardDemoSeeder::MEMBERS_ONLY_GROUP)->sole();
    $session = Session::query()->where('name', GuardianPaysForWardDemoSeeder::PER_SESSION_GROUP_SESSION)->sole();

    $cards = collect(gpwsPayables($guardian, $ward))->keyBy('key');

    expect($cards->keys()->sort()->values()->all())->toBe(collect(["therapy-{$therapy->id}", "therapy-{$ask->id}", "group_therapy-{$group->id}", "session-{$session->id}"])->sort()->values()->all())
        ->and($cards["therapy-{$therapy->id}"])->toMatchArray(['kind' => 'individual', 'per' => 'therapy', 'amount' => 12000, 'currency' => 'GHS'])
        ->and($cards["therapy-{$therapy->id}"]['name'])->toBeNull()
        ->and($cards["therapy-{$ask->id}"])->toMatchArray(['kind' => 'individual', 'per' => 'therapy', 'amount' => 6000])
        ->and($cards["group_therapy-{$group->id}"])->toMatchArray(['kind' => 'group', 'per' => 'therapy', 'amount' => 8000, 'name' => GuardianPaysForWardDemoSeeder::MEMBERS_ONLY_GROUP])
        ->and($cards["session-{$session->id}"])->toMatchArray(['kind' => 'group', 'per' => 'session', 'amount' => 4000, 'inPerson' => false, 'name' => GuardianPaysForWardDemoSeeder::PER_SESSION_GROUP]);

    // "Ask a Guardian" isn't simulated, so the ward is offered "Ask a guardian to pay" on it (SCRUM-624); the others are.
    expect(SimulatedPayments::appliesTo($ask))->toBeFalse()
        ->and(SimulatedPayments::appliesTo($therapy))->toBeTrue();

    // The members-only group is one the guardian can't open.
    $listed = collect($this->actingAs($guardian)->getJson(route('api.group.therapies.ward'))->assertOk()->json('data'))->firstWhere('id', $group->id);
    expect($listed['guardianCanOpen'])->toBeFalse();

    // Covered by the organisation's retainer: nothing to pay.
    $coveredWard = gpwsUser(GuardianPaysForWardDemoSeeder::COVERED_WARD);
    expect(gpwsPayables($guardian, $coveredWard))->toBe([]);

    // The hub lists both wards to pay for.
    $this->actingAs($guardian)->get(route('guardian.wards'))->assertOk()
        ->assertInertia(fn ($page) => $page->has('payingWards', 2));

    // The covered ward's list is empty because of the retainer: with organisations switched off no retainer covers anyone, and it is a card.
    config(['organization.enabled' => false]);
    $covered = Therapy::query()->where('name', GuardianPaysForWardDemoSeeder::COVERED_THERAPY)->sole();
    expect(collect(gpwsPayables($guardian, $coveredWard))->pluck('key')->all())->toBe(["therapy-{$covered->id}"]);
});

test('a seeded card really pays: the guardian\'s simulated checkout covers the ward\'s place', function () {
    Notification::fake();
    $this->seed(GuardianPaysForWardDemoSeeder::class);
    config(['payments.simulated' => true]);

    $guardian = gpwsUser(GuardianPaysForWardDemoSeeder::GUARDIAN);
    $ward = gpwsUser(GuardianPaysForWardDemoSeeder::WARD);
    $session = Session::query()->where('name', GuardianPaysForWardDemoSeeder::PER_SESSION_GROUP_SESSION)->sole();

    $url = $this->actingAs($guardian)
        ->postJson(route('transactions.initiate.session', ['sessionId' => $session->id]), ['wardId' => $ward->id])
        ->assertOk()
        ->json('authorizationUrl');
    $this->actingAs($guardian)->get($url)->assertRedirect(route('guardian.wards'));

    expect(Transaction::query()->whereMorphedTo('for', $session)->sole()->only(['user_id', 'payer_id', 'status']))
        ->toBe(['user_id' => $ward->id, 'payer_id' => $guardian->id, 'status' => TransactionStatusEnum::success->value])
        ->and(collect(gpwsPayables($guardian, $ward))->pluck('key'))->not->toContain("session-{$session->id}");
});

test('the guardian\'s seeded payments show who paid, to the ward, the guardian and an administrator', function () {
    $this->seed(GuardianPaysForWardDemoSeeder::class);
    $this->seed(GuardianPaysForWardDemoSeeder::class); // again: skipped, nothing doubled

    $guardian = gpwsUser(GuardianPaysForWardDemoSeeder::GUARDIAN);
    $ward = gpwsUser(GuardianPaysForWardDemoSeeder::WARD);
    $paid = Transaction::query()->whereMorphedTo('for', Therapy::query()->where('name', GuardianPaysForWardDemoSeeder::PAID_THERAPY)->sole())->sole();
    $refunding = Transaction::query()->whereMorphedTo('for', Therapy::query()->where('name', GuardianPaysForWardDemoSeeder::REFUND_THERAPY)->sole())->sole();

    foreach ([$paid, $refunding] as $transaction) {
        expect($transaction->only(['user_id', 'payer_id', 'status']))
            ->toBe(['user_id' => $ward->id, 'payer_id' => $guardian->id, 'status' => TransactionStatusEnum::success->value])
            ->and((bool) $transaction->is_simulated)->toBeTrue();
    }
    expect(Transaction::query()->where('payer_id', $guardian->id)->count())->toBe(2)
        ->and(gpwsRefundRequests($paid)->exists())->toBeFalse()
        ->and(gpwsRefundRequests($refunding)->where('status', RequestStatusEnum::pending->value)->count())->toBe(1);

    expect(collect(gpwsPaymentRows($ward))->firstWhere('id', $paid->id))
        ->toMatchArray(['paidBy' => 'guardian', 'paidByName' => $guardian->name, 'amount' => 10000, 'receiptAvailable' => false])
        ->and(collect(gpwsPaymentRows($guardian))->firstWhere('id', $paid->id))
        ->toMatchArray(['paidBy' => 'you', 'paidForName' => $ward->name, 'receiptAvailable' => true, 'canRequestRefund' => true, 'refundRequestPending' => false])
        ->and(collect(gpwsPaymentRows($guardian))->firstWhere('id', $refunding->id))
        ->toMatchArray(['canRequestRefund' => false, 'refundRequestPending' => true]);

    $this->flushSession();
    $admin = User::factory()->adult()->has(Administrator::factory())->create();
    $request = collect($this->actingAs($admin)->get(route('administrator.refund_requests'))->assertOk()->viewData('page')['props']['simulatedRefundRequests']['data'])
        ->firstWhere('transaction.id', $refunding->id);

    expect($request['from']['id'])->toBe($guardian->id)
        ->and($request['transaction']['paidFor']['id'])->toBe($ward->id);
});
