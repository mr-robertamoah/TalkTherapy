<?php

use App\Actions\GroupTherapy\FindUnallocatedGroupPaymentsAction;
use App\Actions\Organization\RecordOrganizationInvoiceLineForSessionAction;
use App\Actions\Transaction\ChargeOrganizationForModelAction;
use App\Actions\Transaction\GenerateCounsellorEarningsAction;
use App\DTOs\TransactionDTO;
use App\Enums\CounsellorEarningShareBasisEnum;
use App\Enums\CounsellorGroupTherapyStateEnum;
use App\Enums\LinkStateEnum;
use App\Enums\LinkTypeEnum;
use App\Enums\OrganizationCounsellorCompensationTypeEnum;
use App\Enums\OrganizationCounsellorStatusEnum;
use App\Enums\OrganizationMemberBillingModeEnum;
use App\Enums\TherapyPaymentTypeEnum;
use App\Enums\TransactionStatusEnum;
use App\Models\Counsellor;
use App\Models\CounsellorEarning;
use App\Models\GroupTherapy;
use App\Models\Link;
use App\Models\Organization;
use App\Models\OrganizationCounsellor;
use App\Models\OrganizationCounsellorCompensation;
use App\Models\OrganizationEarning;
use App\Models\OrganizationInvoice;
use App\Models\OrganizationInvoiceLine;
use App\Models\OrganizationMember;
use App\Models\OrganizationMemberBillingConfig;
use App\Models\OrganizationPaymentInstrument;
use App\Models\Session;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

// SCRUM-594: every group payment goes wholly to the group's counsellors (less the platform fee), split equally among
// those active when it is paid, and never re-split. SCRUM-595: an organisation pays a group's LISTED price for a
// member's place (retainer or pay-per-use, one calculation), only where the group's creator accepts organisation-
// sponsored members -- a one-off choice -- and no counsellor's terms come into it. Helpers are file-local, gpoc-prefixed.

beforeEach(fn () => config(['settings.platform_fee_percentage' => 10]));

function gpocCounsellor(): Counsellor
{
    return Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
}

// A paid group (GHS 100.01, so parts don't divide evenly) created by a user, run by $counsellors, with $members.
function gpocGroup(array $counsellors, array $members = [], ?bool $accepts = true, string $per = 'PER_THERAPY', ?User $creator = null): GroupTherapy
{
    $group = GroupTherapy::factory()->create([
        'addedby_type' => User::class,
        'addedby_id' => ($creator ?? User::factory()->adult()->create())->id,
        'payment_type' => TherapyPaymentTypeEnum::paid->value,
        'payment_data' => ['per' => $per, 'amount' => 100.01, 'currency' => 'GHS'],
        'accepts_sponsored_members' => $accepts,
        'sponsored_members_decided_at' => $accepts === null ? null : now(),
        'anonymous' => false,
    ]);

    foreach ($counsellors as $counsellor) {
        $group->counsellors()->attach($counsellor->id, ['state' => CounsellorGroupTherapyStateEnum::active->value, 'role' => 'NORMAL', 'created_at' => now()->subWeek()]);
    }

    foreach ($members as $member) {
        $group->users()->attach($member->id, ['anonymous' => false, 'was_minor_at_join' => false, 'created_at' => now()->subWeek()]);
    }

    return $group->fresh();
}

// A member of a verified consumer organisation, billed by $mode (group therapy included); pay-per-use gets a card.
function gpocMember(string $mode = 'PAY_PER_USE', ?Organization $organization = null): array
{
    $organization ??= Organization::factory()->create(['is_consumer' => true, 'verified_at' => now(), 'name' => 'Gpoc Org']);
    $user = User::factory()->adult()->create();
    $member = OrganizationMember::factory()->create(['organization_id' => $organization->id, 'user_id' => $user->id]);
    OrganizationMemberBillingConfig::factory()->create(['group_place_cap_amount' => 100000000, 'group_place_cap_currency' => 'GHS',
        'organization_member_id' => $member->id,
        'mode' => $mode === 'RETAINER' ? OrganizationMemberBillingModeEnum::retainer->value : OrganizationMemberBillingModeEnum::payPerUse->value,
        'include_group_therapies' => true,
    ]);

    if ($mode !== 'RETAINER' && ! $organization->paymentInstrument) {
        OrganizationPaymentInstrument::factory()->create(['organization_id' => $organization->id]);
    }

    return [$user, $organization->fresh()];
}

function gpocFakeCharge(int $amount): void
{
    Http::fake(['*/transaction/charge_authorization' => Http::response([
        'status' => true,
        'data' => ['status' => 'success', 'amount' => $amount, 'currency' => 'GHS', 'gateway_response' => 'Approved'],
    ], 200)]);
}

function gpocOrganisationCharge(User $user, Organization $organization, $for): Transaction
{
    return ChargeOrganizationForModelAction::new()->execute(TransactionDTO::new()->fromArray([
        'user' => $user, 'for' => $for, 'organization' => $organization,
    ]));
}

function gpocHeldSession(GroupTherapy $group): Session
{
    return Session::factory()->create([
        'for_type' => GroupTherapy::class, 'for_id' => $group->id, 'payment_type' => TherapyPaymentTypeEnum::paid->value,
        'start_time' => now()->subHours(2), 'end_time' => now()->subHour(),
    ]);
}

// --- SCRUM-594: every unit of a group payment belongs to someone ---------------------------------------------------

test('every unit of a member\'s group payment is a counsellor\'s earning, the platform fee or an organisation\'s share', function (bool $revenueShare) {
    config(['payments.organization_revenue_share.enabled' => $revenueShare]);
    $counsellors = [gpocCounsellor(), gpocCounsellor(), gpocCounsellor()];

    // The first counsellor practises with a provider organisation that takes 20% of their earnings.
    $provider = Organization::factory()->create(['is_provider' => true, 'is_consumer' => false, 'verified_at' => now()->subMonth()]);
    OrganizationCounsellorCompensation::factory()->create([
        'organization_counsellor_id' => OrganizationCounsellor::factory()->create([
            'organization_id' => $provider->id, 'counsellor_id' => $counsellors[0]->id, 'status' => OrganizationCounsellorStatusEnum::active->value,
        ])->id,
        'type' => OrganizationCounsellorCompensationTypeEnum::free->value,
        'revenue_share_bps' => 2000,
        'effective_from' => now()->subWeek(),
    ]);

    $transaction = Transaction::factory()->create([
        'for_type' => GroupTherapy::class, 'for_id' => gpocGroup($counsellors)->id,
        'amount' => 10001, 'currency' => 'GHS', 'status' => TransactionStatusEnum::success->value,
    ]);

    GenerateCounsellorEarningsAction::new()->execute($transaction);

    $earnings = CounsellorEarning::query()->where('transaction_id', $transaction->id)->get();
    $organisationShares = (int) OrganizationEarning::query()->where('transaction_id', $transaction->id)->sum('amount');

    expect($earnings)->toHaveCount(3)
        ->and($earnings->sum('gross_amount'))->toBe(10001)
        ->and($earnings->sum('net_amount') + $earnings->sum('fee_amount') + $earnings->sum('organization_share_amount'))->toBe(10001)
        ->and($organisationShares)->toBe($earnings->sum('organization_share_amount'))
        ->and($organisationShares > 0)->toBe($revenueShare)
        ->and($earnings->pluck('share_basis')->unique()->all())->toBe([CounsellorEarningShareBasisEnum::equal->value]);
})->with(['without a provider organisation\'s revenue share' => [false], 'with one' => [true]]);

test('a payment is split among the counsellors active when it was paid -- one who joins later gets no part of it', function () {
    $first = gpocCounsellor();
    $group = gpocGroup([$first]);
    $transaction = Transaction::factory()->create([
        'for_type' => GroupTherapy::class, 'for_id' => $group->id, 'amount' => 10000, 'currency' => 'GHS',
        'status' => TransactionStatusEnum::success->value,
    ]);
    GenerateCounsellorEarningsAction::new()->execute($transaction);

    $group->counsellors()->attach(gpocCounsellor()->id, ['state' => CounsellorGroupTherapyStateEnum::active->value, 'role' => 'NORMAL']);
    GenerateCounsellorEarningsAction::new()->execute($transaction->fresh());

    expect(CounsellorEarning::query()->get()->map->only(['counsellor_id', 'gross_amount'])->all())
        ->toBe([['counsellor_id' => $first->id, 'gross_amount' => 10000]]);
});

// SCRUM-595 (decision B and the architect's "one split"): the member's own payment, the organisation's card charge and a
// retainer's settled invoice give every counsellor the same gross, fee, provider share and net for one place -- and on
// each, counsellor net + fee + the provider organisation's share = the payment.
test('the member, the organisation\'s card and the retainer give identical per-counsellor earnings for a place, every unit accounted for', function () {
    config(['payments.organization_revenue_share.enabled' => true]);
    $counsellors = [gpocCounsellor(), gpocCounsellor(), gpocCounsellor()];
    $provider = Organization::factory()->create(['is_provider' => true, 'is_consumer' => false, 'verified_at' => now()->subMonth()]);
    OrganizationCounsellorCompensation::factory()->create([
        'organization_counsellor_id' => OrganizationCounsellor::factory()->create([
            'organization_id' => $provider->id, 'counsellor_id' => $counsellors[0]->id, 'status' => OrganizationCounsellorStatusEnum::active->value,
        ])->id,
        'type' => OrganizationCounsellorCompensationTypeEnum::free->value,
        'revenue_share_bps' => 2000,
        'effective_from' => now()->subWeek(),
    ]);
    $self = User::factory()->adult()->create();
    [$payer, $payingOrganisation] = gpocMember();
    [$retained] = gpocMember('RETAINER');
    $group = gpocGroup($counsellors, [$self, $payer, $retained]);

    $own = Transaction::factory()->create([
        'for_type' => GroupTherapy::class, 'for_id' => $group->id, 'user_id' => $self->id,
        'amount' => 10001, 'currency' => 'GHS', 'status' => TransactionStatusEnum::success->value,
    ]);
    GenerateCounsellorEarningsAction::new()->execute($own);
    gpocFakeCharge(10001);
    $charge = gpocOrganisationCharge($payer, $payingOrganisation, $group);
    RecordOrganizationInvoiceLineForSessionAction::new()->execute(gpocHeldSession($group));
    $lines = OrganizationInvoiceLine::query()->where('user_id', $retained->id)->get();
    $settlement = Transaction::factory()->create([
        'for_type' => OrganizationInvoice::class, 'for_id' => $lines->first()->organization_invoice_id, 'organization_id' => $lines->first()->organizationInvoice->organization_id,
        'amount' => $lines->sum('net_amount') + $lines->sum('fee_amount'), 'currency' => 'GHS', 'status' => TransactionStatusEnum::success->value,
    ]);
    GenerateCounsellorEarningsAction::new()->execute($settlement);

    $view = fn (Transaction $transaction) => CounsellorEarning::query()->where('transaction_id', $transaction->id)->orderBy('counsellor_id')->get()
        ->map->only(['counsellor_id', 'gross_amount', 'fee_amount', 'organization_share_amount', 'net_amount'])->values()->all();

    expect($view($charge))->toBe($view($own))
        ->and($view($settlement))->toBe($view($own))
        ->and(collect($view($own))->firstWhere('counsellor_id', $counsellors[0]->id)['organization_share_amount'])->toBeGreaterThan(0);

    foreach ([$own, $charge, $settlement] as $transaction) {
        $earnings = CounsellorEarning::query()->where('transaction_id', $transaction->id)->get();
        expect($earnings->sum('net_amount') + $earnings->sum('fee_amount') + $earnings->sum('organization_share_amount'))->toBe(10001)
            ->and((int) OrganizationEarning::query()->where('transaction_id', $transaction->id)->sum('amount'))->toBe($earnings->sum('organization_share_amount'));
    }
});

// --- SCRUM-595: the creator's one-off choice ---------------------------------------------------------------------

function gpocCreatePayload(array $overrides = []): array
{
    return [
        'name' => 'Gpoc group', 'about' => 'About it', 'anonymous' => false, 'allowInPerson' => false, 'allowAnyone' => true,
        'public' => false, 'sessionType' => 'ONCE', 'paymentType' => 'PAID', 'per' => 'PER_THERAPY', 'amount' => 100,
        'currency' => 'GHS', ...$overrides,
    ];
}

test('a new paid group needs its creator\'s choice while organisations are on, and keeps it', function (bool $accepts) {
    $creator = User::factory()->adult()->create(['email_verified_at' => now()]);

    $this->actingAs($creator)->postJson(route('group.therapies.create'), gpocCreatePayload())
        ->assertStatus(422)->assertJsonFragment(['message' => __('therapy_forms.group.sponsored_members_required')]);

    $this->actingAs($creator)->postJson(route('group.therapies.create'), gpocCreatePayload(['acceptsSponsoredMembers' => $accepts]))
        ->assertOk();

    $group = GroupTherapy::query()->where('name', 'Gpoc group')->sole();
    expect($group->accepts_sponsored_members)->toBe($accepts)
        ->and($group->sponsored_members_decided_at)->not->toBeNull();
})->with(['accepted' => [true], 'not accepted' => [false]]);

test('while organisations are off the choice isn\'t needed, nor recorded', function () {
    config(['organization.enabled' => false]);
    $creator = User::factory()->adult()->create(['email_verified_at' => now()]);

    $this->actingAs($creator)->postJson(route('group.therapies.create'), gpocCreatePayload(['acceptsSponsoredMembers' => true]))->assertOk();

    expect(GroupTherapy::query()->where('name', 'Gpoc group')->sole()->accepts_sponsored_members)->toBeNull();
});

test('an edit never changes the choice', function () {
    $creator = User::factory()->adult()->create(['email_verified_at' => now()]);
    $group = gpocGroup([], accepts: false, creator: $creator);

    $this->actingAs($creator)->patchJson(route('api.group.therapies.update', ['groupTherapyId' => $group->id]), ['name' => 'Renamed', 'acceptsSponsoredMembers' => true])
        ->assertOk();

    expect($group->fresh()->accepts_sponsored_members)->toBeFalse();
});

test('the creator of a group without a choice makes it once, on its page -- and only they, only once', function () {
    $creator = User::factory()->adult()->create();
    $member = User::factory()->adult()->create();
    $group = gpocGroup([], [$member], accepts: null, creator: $creator);
    $decide = fn (User $user, bool $accepts) => $this->actingAs($user)
        ->patchJson(route('group.therapies.organization_sponsorship', ['groupTherapyId' => $group->id]), ['accepts' => $accepts]);

    $decide($member, true)->assertStatus(422);
    expect($group->fresh()->accepts_sponsored_members)->toBeNull();

    $decide($creator, true)->assertOk();
    expect($group->fresh()->accepts_sponsored_members)->toBeTrue()
        ->and($group->fresh()->sponsored_members_decided_at)->not->toBeNull();

    $decide($creator, false)->assertStatus(409)->assertJsonFragment(['message' => __('therapy.sponsored_members.already_decided')]);
    expect($group->fresh()->accepts_sponsored_members)->toBeTrue();
});

test('the one-off choice is a 404 while organisations are off', function () {
    config(['organization.enabled' => false]);
    $creator = User::factory()->adult()->create();
    $group = gpocGroup([], accepts: null, creator: $creator);

    $this->actingAs($creator)->patchJson(route('group.therapies.organization_sponsorship', ['groupTherapyId' => $group->id]), ['accepts' => true])
        ->assertNotFound();
});

// --- SCRUM-595: who is covered ----------------------------------------------------------------------------------

test('a counsellor who joins later is covered without any terms -- through the retainer and pay-per-use alike', function () {
    $first = gpocCounsellor();
    [$retained] = gpocMember('RETAINER');
    [$payer, $payingOrganisation] = gpocMember();
    $group = gpocGroup([$first], [$retained, $payer], per: 'PER_SESSION');
    $session = gpocHeldSession($group);

    // Joins before the session ends, with no link to either organisation.
    $later = gpocCounsellor();
    $group->counsellors()->attach($later->id, ['state' => CounsellorGroupTherapyStateEnum::active->value, 'role' => 'NORMAL', 'created_at' => now()->subHours(3)]);

    RecordOrganizationInvoiceLineForSessionAction::new()->execute($session);
    gpocFakeCharge(10001);
    $charge = gpocOrganisationCharge($payer, $payingOrganisation, $session);

    expect(OrganizationInvoiceLine::query()->where('user_id', $retained->id)->pluck('counsellor_id')->sort()->values()->all())
        ->toBe(collect([$first->id, $later->id])->sort()->values()->all())
        ->and(collect($charge->fresh()->breakdown['lines'])->pluck('counsellor_id')->sort()->values()->all())
        ->toBe(collect([$first->id, $later->id])->sort()->values()->all());
});

test('a group that doesn\'t accept organisation-sponsored members -- or hasn\'t chosen -- covers no one', function (?bool $accepts) {
    [$retained] = gpocMember('RETAINER');
    [$payer, $payingOrganisation] = gpocMember();
    $group = gpocGroup([gpocCounsellor()], [$retained, $payer], accepts: $accepts);
    Http::fake();

    RecordOrganizationInvoiceLineForSessionAction::new()->execute(gpocHeldSession($group));

    $this->assertDatabaseCount('organization_invoice_lines', 0);
    $this->actingAs($payer)->postJson(route('transactions.initiate.group_therapy', ['groupTherapyId' => $group->id]), ['organizationId' => $payingOrganisation->id])
        ->assertStatus(422)->assertJsonFragment(['message' => __('payments.organisation_pays.group_not_accepting')]);
    Http::assertNothingSent();
})->with(['not accepted' => [false], 'not chosen yet' => [null]]);

test('a covered member can have their organisation pay for their place from the group\'s page', function () {
    [$payer, $payingOrganisation] = gpocMember();
    $group = gpocGroup([gpocCounsellor()], [$payer]);
    gpocFakeCharge(10001);

    $this->actingAs($payer)->get(route('group.therapies.get', ['groupTherapyId' => $group->id]))
        ->assertOk()->assertInertia(fn ($page) => $page
        ->where('therapy.sponsoredMembers', 'ACCEPTED')
        ->where('therapy.organizationPayers', [['id' => $payingOrganisation->id, 'name' => 'Gpoc Org']])
        ->where('therapy.orgRetainerCoverage', null));

    $this->actingAs($payer)->postJson(route('transactions.initiate.group_therapy', ['groupTherapyId' => $group->id]), ['organizationId' => $payingOrganisation->id])
        ->assertOk()->assertJsonPath('transaction.status', TransactionStatusEnum::success->value)->assertJsonPath('authorizationUrl', null);

    expect(Transaction::query()->sole()->only(['user_id', 'organization_id', 'amount']))
        ->toBe(['user_id' => $payer->id, 'organization_id' => $payingOrganisation->id, 'amount' => 10001]);
});

test('the group page offers no organisation payment where none applies, and shows a retainer\'s cover', function () {
    [$payer] = gpocMember();
    [$retained, $retainer] = gpocMember('RETAINER');
    $counsellor = gpocCounsellor();
    $notAccepting = gpocGroup([$counsellor], [$payer], accepts: false);
    $accepting = gpocGroup([$counsellor], [$retained]);

    $this->actingAs($payer)->get(route('group.therapies.get', ['groupTherapyId' => $notAccepting->id]))
        ->assertOk()->assertInertia(fn ($page) => $page->where('therapy.sponsoredMembers', 'NOT_ACCEPTED')->where('therapy.organizationPayers', []));
    $this->actingAs($retained)->get(route('group.therapies.get', ['groupTherapyId' => $accepting->id]))
        ->assertOk()->assertInertia(fn ($page) => $page
        ->where('therapy.orgRetainerCoverage', ['organizationName' => $retainer->name])
        ->where('therapy.organizationPayers', []));
    // A counsellor sees the setting, never a payment choice.
    $this->actingAs($counsellor->user)->get(route('group.therapies.get', ['groupTherapyId' => $accepting->id]))
        ->assertOk()->assertInertia(fn ($page) => $page
        ->where('therapy.sponsoredMembers', 'ACCEPTED')
        ->where('therapy.organizationPayers', [])
        ->where('therapy.canDecideSponsoredMembers', false));
});

test('only the creator of a group without a choice is offered it; with organisations off nothing is shown', function () {
    $creator = User::factory()->adult()->create();
    $member = User::factory()->adult()->create();
    $group = gpocGroup([gpocCounsellor()], [$member], accepts: null, creator: $creator);

    $this->actingAs($creator)->get(route('group.therapies.get', ['groupTherapyId' => $group->id]))
        ->assertOk()->assertInertia(fn ($page) => $page->where('therapy.sponsoredMembers', 'UNDECIDED')->where('therapy.canDecideSponsoredMembers', true));
    $this->actingAs($member)->get(route('group.therapies.get', ['groupTherapyId' => $group->id]))
        ->assertOk()->assertInertia(fn ($page) => $page->where('therapy.canDecideSponsoredMembers', false));

    config(['organization.enabled' => false]);
    $this->actingAs($creator)->get(route('group.therapies.get', ['groupTherapyId' => $group->id]))
        ->assertOk()->assertInertia(fn ($page) => $page->where('therapy.sponsoredMembers', null)->where('therapy.canDecideSponsoredMembers', false));
});

test('a counsellor invited by link sees the setting before joining', function () {
    $invitee = gpocCounsellor();
    $group = gpocGroup([gpocCounsellor()]);
    $group->update(['max_counsellors' => 3]);
    $link = Link::query()->forceCreate([
        'uuid' => (string) Str::uuid(), 'type' => LinkTypeEnum::groupTherapyCounsellor->value, 'state' => LinkStateEnum::active->value,
        'addedby_type' => User::class, 'addedby_id' => $group->addedby_id,
        'for_type' => GroupTherapy::class, 'for_id' => $group->id,
    ]);

    $this->actingAs($invitee->user)->get(route('links.get', ['uuid' => $link->uuid]))
        ->assertOk()->assertInertia(fn ($page) => $page->where('summary.sponsoredMembers', 'ACCEPTED'));
});

// --- SCRUM-594: the one-off report ------------------------------------------------------------------------------

test('the report lists group payments that were left partly or wholly unrecorded, and changes nothing', function () {
    $counsellor = gpocCounsellor();
    $group = gpocGroup([$counsellor]);
    // An old member payment: only 80% became earnings.
    $old = Transaction::factory()->create(['for_type' => GroupTherapy::class, 'for_id' => $group->id, 'amount' => 10000, 'currency' => 'GHS', 'status' => TransactionStatusEnum::success->value]);
    CounsellorEarning::factory()->create(['transaction_id' => $old->id, 'counsellor_id' => $counsellor->id, 'gross_amount' => 8000, 'fee_amount' => 800, 'net_amount' => 7200, 'currency' => 'GHS']);
    // An old label-only "organisation pays": no earnings at all.
    $labelled = Transaction::factory()->create([
        'for_type' => GroupTherapy::class, 'for_id' => $group->id, 'amount' => 5000, 'currency' => 'GHS',
        'status' => TransactionStatusEnum::success->value, 'organization_id' => Organization::factory()->create()->id, 'reference' => 'old-label',
    ]);
    // A payment made now: fully recorded, not listed.
    $now = Transaction::factory()->create(['for_type' => GroupTherapy::class, 'for_id' => $group->id, 'amount' => 10000, 'currency' => 'GHS', 'status' => TransactionStatusEnum::success->value]);
    GenerateCounsellorEarningsAction::new()->execute($now);
    $earningsBefore = CounsellorEarning::query()->count();

    $this->artisan('group-payments:report-unallocated')
        ->expectsOutputToContain('organisation_label_only')
        ->expectsOutputToContain('member')
        ->assertExitCode(1);

    expect(CounsellorEarning::query()->count())->toBe($earningsBefore);
    $rows = FindUnallocatedGroupPaymentsAction::new()->execute();
    expect($rows->mapWithKeys(fn (array $row) => [$row['transaction']->id => $row['unallocated']])->all())
        ->toBe([$old->id => 2000, $labelled->id => 5000]);
});

test('the report says so when every group payment is fully recorded', function () {
    $this->artisan('group-payments:report-unallocated')
        ->expectsOutput('Every successful group payment is fully recorded as counsellor earnings.')
        ->assertExitCode(0);
});
