<?php

use App\Actions\GroupTherapy\FindUnallocatedGroupPaymentsAction;
use App\Actions\GroupTherapy\GetGroupTherapyPaymentRosterAction;
use App\Actions\GroupTherapy\GetOrganizationsPayingForGroupPlaceAction;
use App\Actions\Organization\RecordOrganizationInvoiceLineForSessionAction;
use App\Actions\Transaction\ChargeOrganizationForModelAction;
use App\Actions\Transaction\GenerateCounsellorEarningsAction;
use App\Actions\Transaction\RecordTransactionStatusAction;
use App\Actions\Transaction\ResolveCounsellorListedAmountAction;
use App\DTOs\TransactionDTO;
use App\Enums\CounsellorEarningStatusEnum;
use App\Enums\CounsellorGroupTherapyStateEnum;
use App\Enums\OrganizationAdminRoleEnum;
use App\Enums\OrganizationMemberBillingModeEnum;
use App\Enums\RefundStatusEnum;
use App\Enums\TherapyPaymentTypeEnum;
use App\Enums\TherapyStatusEnum;
use App\Enums\TransactionStatusEnum;
use App\Enums\TransactionStatusSourceEnum;
use App\Exceptions\TransactionException;
use App\Models\AdminContentAccess;
use App\Models\Administrator;
use App\Models\Counsellor;
use App\Models\CounsellorEarning;
use App\Models\GroupTherapy;
use App\Models\Organization;
use App\Models\OrganizationInvoiceLine;
use App\Models\OrganizationMember;
use App\Models\OrganizationMemberBillingConfig;
use App\Models\OrganizationPaymentInstrument;
use App\Models\Refund;
use App\Models\Session;
use App\Models\Transaction;
use App\Models\User;
use App\Notifications\PaymentRefundedAfterPriceChangeNotification;
use App\Support\GroupPlacePrice;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

// SCRUM-595 review fixes and the product owner's later decisions (2027-01-01): organisations control group spending (no
// cover for a group the member created; a group place cap), no payment while no counsellor would share it, the creator
// gone (an administrator chooses), one resolver for who shares a place, one price for it, and no place paid twice.
// Helpers are file-local, gpcr-prefixed (the suite runs --parallel).

beforeEach(fn () => config(['settings.platform_fee_percentage' => 10]));

function gpcrCounsellor(): Counsellor
{
    return Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
}

// A paid group (GHS 100 per session unless said otherwise) that accepts organisation-sponsored members, run by
// $counsellors (joined a month ago), with $members.
function gpcrGroup(array $counsellors, array $members = [], array $overrides = [], array $paymentData = []): GroupTherapy
{
    $group = GroupTherapy::factory()->create([
        'addedby_type' => User::class,
        'addedby_id' => User::factory()->adult()->create()->id,
        'status' => TherapyStatusEnum::in_session->value,
        'payment_type' => TherapyPaymentTypeEnum::paid->value,
        'payment_data' => ['per' => 'PER_SESSION', 'amount' => 100, 'currency' => 'GHS', ...$paymentData],
        'accepts_sponsored_members' => true,
        'sponsored_members_decided_at' => now(),
        'anonymous' => false,
        ...$overrides,
    ]);

    foreach ($counsellors as $counsellor) {
        $group->counsellors()->attach($counsellor->id, ['state' => CounsellorGroupTherapyStateEnum::active->value, 'role' => 'NORMAL', 'created_at' => now()->subMonth()]);
    }

    foreach ($members as $member) {
        $group->users()->attach($member->id, ['anonymous' => false, 'was_minor_at_join' => false, 'created_at' => now()->subMonth()]);
    }

    return $group->fresh();
}

// A member of a verified consumer organisation: [user, organisation, config]. $cap: [minor units, currency], or null.
function gpcrMember(string $mode = 'PAY_PER_USE', ?array $cap = [100000, 'GHS'], ?User $user = null): array
{
    $organization = Organization::factory()->create(['is_consumer' => true, 'verified_at' => now(), 'name' => 'Gpcr Org']);
    $user ??= User::factory()->adult()->create();
    $member = OrganizationMember::factory()->create(['organization_id' => $organization->id, 'user_id' => $user->id]);
    $config = OrganizationMemberBillingConfig::factory()->create([
        'organization_member_id' => $member->id,
        'mode' => $mode === 'RETAINER' ? OrganizationMemberBillingModeEnum::retainer->value : OrganizationMemberBillingModeEnum::payPerUse->value,
        'per' => $mode === 'RETAINER' ? null : 'PER_SESSION',
        'include_group_therapies' => true,
        'group_place_cap_amount' => $cap[0] ?? null,
        'group_place_cap_currency' => $cap[1] ?? null,
    ]);
    OrganizationPaymentInstrument::factory()->create(['organization_id' => $organization->id]);

    return [$user, $organization, $config];
}

function gpcrSession(GroupTherapy $group, array $attributes = []): Session
{
    return Session::factory()->create([
        'for_type' => GroupTherapy::class, 'for_id' => $group->id, 'payment_type' => TherapyPaymentTypeEnum::paid->value,
        'type' => 'ONLINE', 'start_time' => now()->subHours(2), 'end_time' => now()->subHour(), ...$attributes,
    ]);
}

function gpcrFakeCharge(int $amount): void
{
    Http::fake(['*/transaction/charge_authorization' => Http::response([
        'status' => true,
        'data' => ['status' => 'success', 'amount' => $amount, 'currency' => 'GHS', 'gateway_response' => 'Approved'],
    ], 200)]);
}

function gpcrPayViaOrganisation($test, User $user, Organization $organization, $for)
{
    $route = $for instanceof Session
        ? route('transactions.initiate.session', ['sessionId' => $for->id])
        : route('transactions.initiate.group_therapy', ['groupTherapyId' => $for->id]);

    return $test->actingAs($user)->postJson($route, ['organizationId' => $organization->id]);
}

// --- A(1): never a group the member created ----------------------------------------------------------------------

test('an organisation never covers a place in a group its own member created -- retainer, pay-per-use or the offer', function () {
    [$retained] = gpcrMember('RETAINER');
    [$payer, $payingOrganisation] = gpcrMember();
    $counsellor = gpcrCounsellor();
    $byRetained = gpcrGroup([$counsellor], overrides: ['addedby_id' => $retained->id]);
    $byPayer = gpcrGroup([$counsellor], overrides: ['addedby_id' => $payer->id]);
    Http::fake();

    RecordOrganizationInvoiceLineForSessionAction::new()->execute(gpcrSession($byRetained));
    $this->assertDatabaseCount('organization_invoice_lines', 0);

    gpcrPayViaOrganisation($this, $payer, $payingOrganisation, gpcrSession($byPayer, ['start_time' => now()->addDay(), 'end_time' => now()->addDay()->addHour()]))
        ->assertStatus(422)->assertJsonFragment(['message' => __('payments.organisation_pays.own_group')]);
    Http::assertNothingSent();

    // SCRUM-616: never a retainer's cover for a group; both are told why their organisation won't pay per use (a retainer's
    // group setting is per use too -- decision A).
    foreach ([[$retained, $byRetained], [$payer, $byPayer]] as [$user, $group]) {
        $this->actingAs($user)->get(route('group.therapies.get', ['groupTherapyId' => $group->id]))
            ->assertOk()->assertInertia(fn ($page) => $page
            ->missing('therapy.orgRetainerCoverage')
            ->where('therapy.organizationPayers', [])
            ->where('therapy.organizationCoverRefusal', 'own_group'));
    }
});

// --- A(2): the group place cap -----------------------------------------------------------------------------------

// SCRUM-616: pay-per-use only now -- a retainer with the same cap bills no group session whatever the cap says.
test('a group is covered only with a cap set and the place\'s price within it, in its currency', function (?array $cap, ?string $refusal) {
    [$retained] = gpcrMember('RETAINER', $cap);
    [$payer, $payingOrganisation] = gpcrMember(cap: $cap);
    $group = gpcrGroup([gpcrCounsellor()], [$retained, $payer]);
    gpcrFakeCharge(10000);

    RecordOrganizationInvoiceLineForSessionAction::new()->execute(gpcrSession($group));
    $response = gpcrPayViaOrganisation($this, $payer, $payingOrganisation, gpcrSession($group, ['start_time' => now()->addDay(), 'end_time' => now()->addDay()->addHour()]));

    $this->assertDatabaseCount('organization_invoice_lines', 0);

    if ($refusal === null) {
        $response->assertOk();

        return;
    }

    $response->assertStatus(422)->assertJsonFragment(['message' => __("payments.organisation_pays.{$refusal}")]);
    $this->actingAs($payer)->get(route('group.therapies.get', ['groupTherapyId' => $group->id]))
        ->assertOk()->assertInertia(fn ($page) => $page->where('therapy.organizationPayers', [])->where('therapy.organizationCoverRefusal', $refusal));
})->with([
    'a cap at the price' => [[10000, 'GHS'], null],
    'no cap' => [null, 'no_cap'],
    'a cap below the price' => [[9999, 'GHS'], 'over_cap'],
    'a cap in another currency' => [[100000, 'USD'], 'over_cap'],
]);

// SCRUM-616: the retainer half of this test (its next invoice line) went with the retainer's group cover.
test('a price rise above the cap stops cover from the next charge', function () {
    [$payer, $payingOrganisation] = gpcrMember(cap: [10000, 'GHS']);
    $group = gpcrGroup([gpcrCounsellor()], [$payer]);
    expect(GetOrganizationsPayingForGroupPlaceAction::new()->execute($group, $payer)->pluck('id')->all())->toBe([$payingOrganisation->id]);

    $group->update(['payment_data' => [...$group->payment_data, 'amount' => 150]]);
    Http::fake();

    expect(GetOrganizationsPayingForGroupPlaceAction::new()->execute($group->fresh(), $payer))->toBeEmpty();
    gpcrPayViaOrganisation($this, $payer, $payingOrganisation, gpcrSession($group, ['start_time' => now()->addDay(), 'end_time' => now()->addDay()->addHour()]))
        ->assertStatus(422)->assertJsonFragment(['message' => __('payments.organisation_pays.over_cap')]);
    Http::assertNothingSent();
});

// SCRUM-616 (decision A): a retainer keeps group therapy and the cap too -- group places paid per use, when chosen.
test('an organisation admin sets the group place cap in the billing form, typed with a thousands comma', function () {
    $organization = Organization::factory()->create(['is_consumer' => true, 'verified_at' => now()]);
    $admin = User::factory()->adult()->create();
    $organization->admins()->attach($admin->id, ['role' => OrganizationAdminRoleEnum::owner->value]);
    $member = OrganizationMember::factory()->create(['organization_id' => $organization->id, 'user_id' => User::factory()->adult()->create()->id]);
    $store = fn (array $data) => $this->actingAs($admin)->postJson(route('organization_members.billing_configs.store', ['organizationMemberId' => $member->id]), [
        'mode' => 'PAY_PER_USE', 'per' => 'PER_SESSION', 'includeGroupTherapies' => true, ...$data,
    ]);

    $store(['groupPlaceCap' => '1,500.50', 'groupPlaceCapCurrency' => 'GHS'])->assertOk()
        ->assertJsonPath('billingConfig.groupPlaceCapAmount', 150050)->assertJsonPath('billingConfig.groupPlaceCapCurrency', 'GHS');
    $store(['groupPlaceCap' => '12'])->assertStatus(422)->assertJsonValidationErrors('groupPlaceCapCurrency');
    $store(['groupPlaceCap' => '-5', 'groupPlaceCapCurrency' => 'GHS'])->assertStatus(422)->assertJsonValidationErrors('groupPlaceCap');
    $store([])->assertOk()->assertJsonPath('billingConfig.groupPlaceCapAmount', null);
    $store(['mode' => 'RETAINER', 'per' => null, 'groupPlaceCap' => '50', 'groupPlaceCapCurrency' => 'GHS'])->assertOk()
        ->assertJsonPath('billingConfig.includeGroupTherapies', true)
        ->assertJsonPath('billingConfig.groupPlaceCapAmount', 5000)->assertJsonPath('billingConfig.groupPlaceCapCurrency', 'GHS');
});

// --- C: no active counsellor ------------------------------------------------------------------------------------

test('a group place can\'t be paid for -- by the member or an organisation -- while no counsellor would share it', function () {
    [$payer, $payingOrganisation] = gpcrMember();
    $group = gpcrGroup([], [$payer], paymentData: ['per' => 'PER_THERAPY']);
    Http::fake();

    $this->actingAs($payer)->postJson(route('transactions.initiate.group_therapy', ['groupTherapyId' => $group->id]))
        ->assertStatus(422)->assertJsonFragment(['message' => __('payments.errors.group_no_counsellor')]);
    gpcrPayViaOrganisation($this, $payer, $payingOrganisation, $group)
        ->assertStatus(422)->assertJsonFragment(['message' => __('payments.errors.group_no_counsellor')]);
    Http::assertNothingSent();

    $this->actingAs($payer)->get(route('group.therapies.get', ['groupTherapyId' => $group->id]))
        ->assertOk()->assertInertia(fn ($page) => $page->where('therapy.paymentWaitsForCounsellor', true)->where('therapy.organizationPayers', []));
});

// --- D and fix 4: who makes the one-off choice, and where it applies ----------------------------------------------

test('once the creator\'s account is gone an administrator makes the one-off choice, audited -- only then, only once', function () {
    $admin = User::factory()->adult()->has(Administrator::factory()->state(['type' => 'SUPER']))->create();
    $creator = User::factory()->adult()->create();
    $group = gpcrGroup([gpcrCounsellor()], overrides: ['addedby_id' => $creator->id, 'accepts_sponsored_members' => null, 'sponsored_members_decided_at' => null]);
    $decide = fn (bool $accepts) => $this->actingAs($admin)->patchJson(route('group.therapies.organization_sponsorship', ['groupTherapyId' => $group->id]), ['accepts' => $accepts]);

    $decide(true)->assertStatus(422);
    expect(AdminContentAccess::query()->count())->toBe(0);

    $creator->delete();

    $this->actingAs($admin)->get(route('group.therapies.get', ['groupTherapyId' => $group->id]))
        ->assertOk()->assertInertia(fn ($page) => $page->where('therapy.canDecideSponsoredMembers', true)->where('therapy.decidesSponsoredMembersAsAdministrator', true));
    $decide(true)->assertOk();
    $decide(false)->assertStatus(409);

    expect($group->fresh()->accepts_sponsored_members)->toBeTrue()
        ->and(AdminContentAccess::query()->sole()->only(['admin_user_id', 'resource', 'subject_id']))
        ->toBe(['admin_user_id' => $admin->id, 'resource' => AdminContentAccess::SPONSORED_MEMBERS_DECIDED, 'subject_id' => $group->id]);
});

test('the one-off choice is refused for an ended or a free group', function (array $overrides) {
    $creator = User::factory()->adult()->create();
    $group = gpcrGroup([], overrides: ['addedby_id' => $creator->id, 'accepts_sponsored_members' => null, 'sponsored_members_decided_at' => null, ...$overrides]);

    $this->actingAs($creator)->patchJson(route('group.therapies.organization_sponsorship', ['groupTherapyId' => $group->id]), ['accepts' => true])
        ->assertStatus(422)->assertJsonFragment(['message' => __('therapy.sponsored_members.not_open')]);
    expect($group->fresh()->accepts_sponsored_members)->toBeNull();
})->with([
    'ended' => [['status' => TherapyStatusEnum::ended->value]],
    'free' => [['payment_type' => TherapyPaymentTypeEnum::free->value, 'payment_data' => null]],
]);

test('creating a free group ignores a sponsored-members choice sent with it', function () {
    $creator = User::factory()->adult()->create(['email_verified_at' => now()]);

    $this->actingAs($creator)->postJson(route('group.therapies.create'), [
        'name' => 'Gpcr free', 'about' => 'About it', 'anonymous' => false, 'allowInPerson' => false, 'allowAnyone' => true,
        'public' => true, 'sessionType' => 'ONCE', 'paymentType' => 'FREE', 'acceptsSponsoredMembers' => true,
    ])->assertOk();

    expect(GroupTherapy::query()->where('name', 'Gpcr free')->sole()->accepts_sponsored_members)->toBeNull();
});

// --- fix 1: one resolver for who shares a place -----------------------------------------------------------------

test('a counsellor who joined after a past session ended shares in no payment for it, whoever pays', function () {
    $first = gpcrCounsellor();
    $self = User::factory()->adult()->create();
    [$payer, $payingOrganisation] = gpcrMember();
    [$retained] = gpcrMember('RETAINER');
    $group = gpcrGroup([$first], [$self, $payer, $retained]);
    $session = gpcrSession($group, ['start_time' => now()->subDays(3), 'end_time' => now()->subDays(3)->addHour()]);
    $group->counsellors()->attach(gpcrCounsellor()->id, ['state' => CounsellorGroupTherapyStateEnum::active->value, 'role' => 'NORMAL', 'created_at' => now()->subDay()]);

    $own = Transaction::factory()->create(['for_type' => Session::class, 'for_id' => $session->id, 'user_id' => $self->id, 'amount' => 10000, 'currency' => 'GHS', 'status' => TransactionStatusEnum::success->value]);
    GenerateCounsellorEarningsAction::new()->execute($own);
    gpcrFakeCharge(10000);
    $charge = ChargeOrganizationForModelAction::new()->execute(TransactionDTO::new()->fromArray(['user' => $payer, 'for' => $session, 'organization' => $payingOrganisation]));
    RecordOrganizationInvoiceLineForSessionAction::new()->execute($session);

    expect(CounsellorEarning::query()->where('transaction_id', $own->id)->pluck('counsellor_id')->all())->toBe([$first->id])
        ->and(collect($charge->fresh()->breakdown['lines'])->pluck('counsellor_id')->all())->toBe([$first->id])
        // SCRUM-616: a retainer bills no group session (it was the third payer here).
        ->and(OrganizationInvoiceLine::query()->where('user_id', $retained->id)->count())->toBe(0);
});

// --- fix 2: one price for a place -------------------------------------------------------------------------------

// SCRUM-616: was checked through the retainer's line; the price itself (what the card charge and the cap read) is the rule.
test('a per-therapy group\'s place costs the group\'s price, even for an in-person session', function () {
    $group = gpcrGroup([gpcrCounsellor()], [], ['allow_in_person' => true], ['per' => 'PER_THERAPY', 'amount' => 100, 'inPersonAmount' => 300]);

    expect(GroupPlacePrice::minorFor(gpcrSession($group, ['type' => 'IN_PERSON'])))->toBe(10000);
});

test('a blank in-person price means the online price -- no zero, no error', function () {
    $group = gpcrGroup([gpcrCounsellor()], [], ['allow_in_person' => true], ['inPersonAmount' => '']);

    expect(ResolveCounsellorListedAmountAction::new()->execute(gpcrSession($group, ['type' => 'IN_PERSON'])))->toBe(10000);
});

test('a group place with no price bills no retainer line', function () {
    [$retained] = gpcrMember('RETAINER');
    $group = gpcrGroup([gpcrCounsellor()], [$retained], paymentData: ['amount' => null]);

    RecordOrganizationInvoiceLineForSessionAction::new()->execute(gpcrSession($group));

    $this->assertDatabaseCount('organization_invoice_lines', 0);
});

// --- fix 3: never one place paid twice ---------------------------------------------------------------------------

test('an organisation charge waits while the member\'s own checkout holds the price -- past the old 30 minutes', function () {
    [$payer, $payingOrganisation] = gpcrMember();
    $group = gpcrGroup([gpcrCounsellor()], [$payer], paymentData: ['per' => 'PER_THERAPY']);
    Transaction::factory()->create([
        'for_type' => GroupTherapy::class, 'for_id' => $group->id, 'user_id' => $payer->id, 'reference' => 'gpcr-own',
        'amount' => 10000, 'currency' => 'GHS', 'status' => TransactionStatusEnum::pending->value, 'created_at' => now()->subMinutes(40),
    ]);
    Http::fake();

    expect(fn () => ChargeOrganizationForModelAction::new()->execute(TransactionDTO::new()->fromArray(['user' => $payer, 'for' => $group, 'organization' => $payingOrganisation])))
        ->toThrow(TransactionException::class, 'still open');
    Http::assertNothingSent();
});

test('a member\'s own payment that succeeds after their organisation paid for the place is refused and refunded', function () {
    Notification::fake();
    Bus::fake();
    [$payer, $payingOrganisation] = gpcrMember();
    $group = gpcrGroup([gpcrCounsellor()], [$payer], paymentData: ['per' => 'PER_THERAPY']);
    // Their own checkout, started past its hold -- so the organisation's charge may go ahead.
    $own = Transaction::factory()->create([
        'for_type' => GroupTherapy::class, 'for_id' => $group->id, 'user_id' => $payer->id, 'reference' => 'gpcr-own-late',
        'amount' => 10000, 'currency' => 'GHS', 'status' => TransactionStatusEnum::pending->value, 'created_at' => now()->subMinutes(90),
    ]);
    gpcrFakeCharge(10000);
    $charge = ChargeOrganizationForModelAction::new()->execute(TransactionDTO::new()->fromArray(['user' => $payer, 'for' => $group, 'organization' => $payingOrganisation]));
    expect($charge->status)->toBe(TransactionStatusEnum::success->value);

    $recorded = RecordTransactionStatusAction::new()->execute($own, TransactionStatusEnum::success->value, TransactionStatusSourceEnum::webhook->value);

    expect($recorded->status)->toBe(TransactionStatusEnum::alreadyPaid->value)
        ->and(CounsellorEarning::query()->where('transaction_id', $own->id)->count())->toBe(0)
        ->and(Refund::query()->where('transaction_id', $own->id)->sole()->only(['amount', 'status']))->toBe(['amount' => 10000, 'status' => RefundStatusEnum::pending->value]);
    Notification::assertSentTo($payer, PaymentRefundedAfterPriceChangeNotification::class, fn ($notification) => $notification->toArray($payer)['reason'] === 'already_paid');

    // The place stays paid, by the organisation.
    $this->actingAs($payer)->get(route('group.therapies.get', ['groupTherapyId' => $group->id]))
        ->assertOk()->assertInertia(fn ($page) => $page->where('therapy.viewerPaymentStatus', TransactionStatusEnum::success->value));
});

// --- fix 6: the report -------------------------------------------------------------------------------------------

test('the report lists a session payment, counts only earnings still standing, and a refunded payment doesn\'t fail it', function () {
    $counsellor = gpcrCounsellor();
    $group = gpcrGroup([$counsellor]);
    $session = gpcrSession($group);
    $refunded = Transaction::factory()->create(['for_type' => Session::class, 'for_id' => $session->id, 'amount' => 10000, 'currency' => 'GHS', 'status' => TransactionStatusEnum::success->value]);
    CounsellorEarning::factory()->create([
        'transaction_id' => $refunded->id, 'counsellor_id' => $counsellor->id, 'gross_amount' => 10000, 'fee_amount' => 1000, 'net_amount' => 9000,
        'currency' => 'GHS', 'status' => CounsellorEarningStatusEnum::reversed->value,
    ]);
    Refund::factory()->create(['transaction_id' => $refunded->id, 'status' => RefundStatusEnum::success->value, 'amount' => 10000]);

    $rows = FindUnallocatedGroupPaymentsAction::new()->execute();
    expect($rows->sole()['transaction']->id)->toBe($refunded->id)
        ->and($rows->sole()['group_id'])->toBe($group->id)
        ->and($rows->sole()['unallocated'])->toBe(10000)
        ->and($rows->sole()['refunded'])->toBeTrue();

    $this->artisan('group-payments:report-unallocated')->assertExitCode(0);
});

// --- final re-checks ------------------------------------------------------------------------------------------------

// Security re-check NEW-2: the charge asks the cover rule again under the price's lock, whatever the gate answered.
test('an organisation charge re-checks the cap under the price lock -- a place priced above it is refused', function () {
    [$payer, $payingOrganisation] = gpcrMember(cap: [10000, 'GHS']);
    $group = gpcrGroup([gpcrCounsellor()], [$payer], paymentData: ['per' => 'PER_THERAPY', 'amount' => 150]);
    Http::fake();

    expect(fn () => ChargeOrganizationForModelAction::new()->execute(TransactionDTO::new()->fromArray(['user' => $payer, 'for' => $group, 'organization' => $payingOrganisation])))
        ->toThrow(TransactionException::class, __('payments.organisation_pays.over_cap'));
    expect(Transaction::query()->count())->toBe(0);
    Http::assertNothingSent();
});

// Review (b): a member whose later duplicate was refused as ALREADY_PAID still shows as paid to the counsellors.
test('the counsellors\' group roster ignores a refused ALREADY_PAID payment -- the member shows as paid', function () {
    $counsellor = gpcrCounsellor();
    $member = User::factory()->adult()->create();
    $group = gpcrGroup([$counsellor], [$member], paymentData: ['per' => 'PER_THERAPY']);
    Transaction::factory()->create(['for_type' => GroupTherapy::class, 'for_id' => $group->id, 'user_id' => $member->id, 'amount' => 10000, 'currency' => 'GHS', 'status' => TransactionStatusEnum::success->value, 'created_at' => now()->subHour()]);
    Transaction::factory()->create(['for_type' => GroupTherapy::class, 'for_id' => $group->id, 'user_id' => $member->id, 'amount' => 10000, 'currency' => 'GHS', 'status' => TransactionStatusEnum::alreadyPaid->value]);

    $row = collect(GetGroupTherapyPaymentRosterAction::new()->execute($group->fresh()))->firstWhere('id', $member->id);

    expect($row['paymentStatus'])->toBe(TransactionStatusEnum::success->value);
});
