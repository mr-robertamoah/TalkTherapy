<?php

use App\Actions\GroupTherapy\GetOrganizationsPayingForGroupPlaceAction;
use App\Actions\Organization\GetRetainerCoveringOrganizationAction;
use App\Actions\Organization\RecordOrganizationInvoiceLineForSessionAction;
use App\Actions\Session\GetGatedSessionIdsForViewerAction;
use App\Actions\Therapy\DeclineTherapyOrganizationCoverAction;
use App\Actions\Transaction\EnsureStrictPaymentGateSatisfiedAction;
use App\Enums\CounsellorGroupTherapyStateEnum;
use App\Enums\OrganizationCounsellorCompensationTypeEnum;
use App\Enums\OrganizationCounsellorStatusEnum;
use App\Enums\OrganizationMemberBillingModeEnum;
use App\Enums\OrganizationMemberStatusEnum;
use App\Enums\SessionStatusEnum;
use App\Enums\TherapyPaymentTypeEnum;
use App\Enums\TherapyStatusEnum;
use App\Exceptions\PaymentRequiredException;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\Organization;
use App\Models\OrganizationCounsellor;
use App\Models\OrganizationCounsellorCompensation;
use App\Models\OrganizationInvoice;
use App\Models\OrganizationInvoiceLine;
use App\Models\OrganizationMember;
use App\Models\OrganizationMemberBillingConfig;
use App\Models\OrganizationPaymentInstrument;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\User;
use App\Services\SessionService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

// SCRUM-616 (the product owner's decisions, 2027-01-01): a retainer covers one-to-one therapy only, and its client can turn
// that cover down for one therapy ("I'll pay for this therapy myself") -- for good, unseen by the organisation beyond not
// being billed. Group places are paid per use only, and for a group paid per session "Paid by <organisation>" is worked
// out per session, at that session's price. Helpers are file-local, r616-prefixed (the suite runs --parallel).

beforeEach(fn () => config(['settings.platform_fee_percentage' => 10]));

function r616Counsellor(): Counsellor
{
    return Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
}

// A verified consumer organisation with a member ($user) on $mode billing: [user, organisation]. With $counsellor, the
// organisation has terms with them (a retainer covers one-to-one therapy with them). $cap: [minor units, currency].
function r616Member(string $mode = 'RETAINER', ?Counsellor $counsellor = null, ?array $cap = [100000, 'GHS'], ?User $user = null, string $name = 'R616 Org'): array
{
    $organization = Organization::factory()->create(['is_consumer' => true, 'verified_at' => now(), 'name' => $name]);
    $user ??= User::factory()->adult()->create();
    $member = OrganizationMember::factory()->create(['organization_id' => $organization->id, 'user_id' => $user->id]);
    OrganizationMemberBillingConfig::factory()->create([
        'organization_member_id' => $member->id,
        'mode' => $mode === 'RETAINER' ? OrganizationMemberBillingModeEnum::retainer->value : OrganizationMemberBillingModeEnum::payPerUse->value,
        'per' => $mode === 'RETAINER' ? null : 'PER_SESSION',
        'include_group_therapies' => true,
        'group_place_cap_amount' => $cap[0] ?? null,
        'group_place_cap_currency' => $cap[1] ?? null,
        'effective_from' => now()->subMonth(),
    ]);
    OrganizationPaymentInstrument::factory()->create(['organization_id' => $organization->id]);

    if ($counsellor) {
        $affiliation = OrganizationCounsellor::factory()->create([
            'organization_id' => $organization->id, 'counsellor_id' => $counsellor->id, 'status' => OrganizationCounsellorStatusEnum::active->value,
        ]);
        OrganizationCounsellorCompensation::factory()->create([
            'organization_counsellor_id' => $affiliation->id, 'type' => OrganizationCounsellorCompensationTypeEnum::fixed->value, 'amount' => 2000, 'currency' => 'GHS',
        ]);
    }

    return [$user, $organization];
}

function r616Therapy(User $client, Counsellor $counsellor, string $per = 'PER_SESSION', array $overrides = []): Therapy
{
    return Therapy::factory()->create([
        'addedby_type' => User::class, 'addedby_id' => $client->id, 'counsellor_id' => $counsellor->id,
        'status' => TherapyStatusEnum::in_session->value, 'payment_type' => TherapyPaymentTypeEnum::paid->value,
        'payment_data' => ['per' => $per, 'amount' => 50, 'currency' => 'GHS', 'strictPaymentGate' => true],
        ...$overrides,
    ]);
}

function r616Held(Therapy|GroupTherapy $for, array $attributes = []): Session
{
    $session = Session::factory()->create([
        'for_type' => $for::class, 'for_id' => $for->id, 'payment_type' => TherapyPaymentTypeEnum::paid->value, 'type' => 'ONLINE',
        'start_time' => now()->subHours(2), 'end_time' => now()->subHour(), ...$attributes,
    ]);
    RecordOrganizationInvoiceLineForSessionAction::new()->execute($session);

    return $session;
}

function r616Decline($test, User $user, Therapy $therapy)
{
    return $test->actingAs($user)->postJson(route('therapies.organization_cover.decline', ['therapyId' => $therapy->id]));
}

// A paid group, per session (GHS 100 online, 300 in person unless said otherwise), accepting organisation-sponsored members.
function r616Group(array $members, array $paymentData = []): GroupTherapy
{
    $group = GroupTherapy::factory()->create([
        'addedby_type' => User::class, 'addedby_id' => User::factory()->adult()->create()->id,
        'status' => TherapyStatusEnum::in_session->value, 'payment_type' => TherapyPaymentTypeEnum::paid->value,
        'allow_in_person' => true, 'anonymous' => false,
        'payment_data' => ['per' => 'PER_SESSION', 'amount' => 100, 'inPersonAmount' => 300, 'currency' => 'GHS', ...$paymentData],
        'accepts_sponsored_members' => true, 'sponsored_members_decided_at' => now(),
    ]);
    $group->counsellors()->attach(r616Counsellor()->id, ['state' => CounsellorGroupTherapyStateEnum::active->value, 'role' => 'NORMAL', 'created_at' => now()->subMonth()]);

    foreach ($members as $member) {
        $group->users()->attach($member->id, ['anonymous' => false, 'was_minor_at_join' => false, 'created_at' => now()->subMonth()]);
    }

    return $group->fresh();
}

// --- The opt-out ------------------------------------------------------------------------------------------------------

test('a covered client turns the cover down for one therapy: they pay for it themselves, and later sessions bill no one', function () {
    Notification::fake();
    $counsellor = r616Counsellor();
    [$client, $organization] = r616Member(counsellor: $counsellor);
    $therapy = r616Therapy($client, $counsellor);
    $other = r616Therapy($client, $counsellor);
    $before = r616Held($therapy);
    expect(OrganizationInvoiceLine::query()->where('session_id', $before->id)->count())->toBe(1);

    $this->actingAs($client)->get(route('therapies.get', ['therapyId' => $therapy->id]))
        ->assertOk()->assertInertia(fn ($page) => $page
        ->where('therapy.orgRetainerCoverage', ['organizationName' => 'R616 Org'])
        ->where('therapy.orgCoverOptOut', ['declined' => false, 'canDecline' => true]));

    r616Decline($this, $client, $therapy)->assertOk();

    $this->travel(1)->minutes();
    $after = r616Held($therapy, ['start_time' => now(), 'end_time' => now()->addMinutes(50)]);
    expect($therapy->fresh()->organizationCoverDeclined())->toBeTrue()
        // Sessions already held stay billed; one starting after the choice bills no one.
        ->and(OrganizationInvoiceLine::query()->where('session_id', $before->id)->count())->toBe(1)
        ->and(OrganizationInvoiceLine::query()->where('session_id', $after->id)->count())->toBe(0)
        ->and(GetRetainerCoveringOrganizationAction::new()->execute($therapy->fresh(), $client))->toBeNull()
        // Only this therapy: another with the same counsellor stays covered.
        ->and(GetRetainerCoveringOrganizationAction::new()->execute($other, $client)?->id)->toBe($organization->id);

    // The strict gate now asks them to pay for a session, as anyone paying for themselves.
    $next = Session::factory()->create(['for_type' => Therapy::class, 'for_id' => $therapy->id, 'payment_type' => 'PAID']);
    expect(fn () => EnsureStrictPaymentGateSatisfiedAction::new()->execute($therapy->fresh(), $client, $next))->toThrow(PaymentRequiredException::class);

    $this->actingAs($client)->get(route('therapies.get', ['therapyId' => $therapy->id]))
        ->assertOk()->assertInertia(fn ($page) => $page
        ->where('therapy.orgRetainerCoverage', null)
        ->where('therapy.orgCoverOptOut.declined', true)
        ->where('therapy.orgCoverOptOut.canDecline', false));

    // Nobody is told -- not the organisation's admins, not the counsellor.
    Notification::assertNothingSent();
});

test('the choice is made once: a second attempt is refused and nothing changes', function () {
    $counsellor = r616Counsellor();
    [$client] = r616Member(counsellor: $counsellor);
    $therapy = r616Therapy($client, $counsellor);

    r616Decline($this, $client, $therapy)->assertOk();
    $at = $therapy->fresh()->organization_cover_declined_at;
    $this->travel(5)->minutes();

    r616Decline($this, $client, $therapy)->assertStatus(409)->assertJsonFragment(['message' => __('therapy.org_cover.opt_out.already')]);
    expect($therapy->fresh()->organization_cover_declined_at->equalTo($at))->toBeTrue();
});

test('only the therapy\'s client may turn the cover down, and only while a retainer covers a therapy still running', function (string $case) {
    $counsellor = r616Counsellor();
    [$client] = r616Member(counsellor: $counsellor);
    $therapy = r616Therapy($client, $counsellor);

    [$actor, $status, $message] = match ($case) {
        'its counsellor' => [$counsellor->user, 422, null],
        'someone else' => [User::factory()->adult()->create(), 422, null],
        'not covered' => [tap($client, fn () => $therapy->update(['counsellor_id' => r616Counsellor()->id])), 422, __('therapy.org_cover.opt_out.closed_not_covered')],
        'ended' => [tap($client, fn () => $therapy->update(['status' => TherapyStatusEnum::ended->value])), 422, __('therapy.org_cover.opt_out.closed_ended')],
        'paid per therapy, already billed' => [tap($client, function () use ($therapy) {
            $therapy->update(['payment_data' => [...$therapy->payment_data, 'per' => 'PER_THERAPY']]);
            r616Held($therapy->fresh());
        }), 422, __('therapy.org_cover.opt_out.closed_already_started')],
    };

    $response = r616Decline($this, $actor, $therapy)->assertStatus($status);
    if ($message) {
        $response->assertJsonFragment(['message' => $message]);
    }
    expect($therapy->fresh()->organizationCoverDeclined())->toBeFalse();
})->with(['its counsellor', 'someone else', 'not covered', 'ended', 'paid per therapy, already billed']);

test('a therapy paid per therapy can be turned down before any session is billed', function () {
    $counsellor = r616Counsellor();
    [$client] = r616Member(counsellor: $counsellor);
    $therapy = r616Therapy($client, $counsellor, 'PER_THERAPY');

    r616Decline($this, $client, $therapy)->assertOk();
    r616Held($therapy);

    expect(OrganizationInvoiceLine::query()->count())->toBe(0);
});

test('the choice is the client\'s own: never sent to the counsellor, never in a raw model dump, and a 404 while organisations are off', function () {
    $counsellor = r616Counsellor();
    [$client] = r616Member(counsellor: $counsellor);
    $therapy = r616Therapy($client, $counsellor);
    r616Decline($this, $client, $therapy)->assertOk();

    $this->actingAs($counsellor->user)->get(route('therapies.get', ['therapyId' => $therapy->id]))
        ->assertOk()->assertInertia(fn ($page) => $page->where('therapy.orgCoverOptOut', null));
    expect($therapy->fresh()->toArray())->not->toHaveKey('organization_cover_declined_at');

    config(['organization.enabled' => false]);
    $fresh = r616Therapy($client, $counsellor);
    r616Decline($this, $client, $fresh)->assertNotFound();
    $this->actingAs($client)->get(route('therapies.get', ['therapyId' => $therapy->id]))
        ->assertOk()->assertInertia(fn ($page) => $page->where('therapy.orgCoverOptOut', null));
});

// --- Groups: never the retainer, per use only ---------------------------------------------------------------------

// SCRUM-616 (the product owner's decision A): a retainer never covers a group place itself, but its group setting and cap
// let the member choose "Paid by" it per use, as a pay-per-use membership does.
test('a retainer member in a paid group is not covered, and may choose "Paid by" their retainer organisation per use, within its cap', function () {
    $counsellor = r616Counsellor();
    [$member, $retainerOrg] = r616Member(counsellor: $counsellor, name: 'R616 Retainer');
    [, $perUseOrg] = r616Member('PAY_PER_USE', user: $member, name: 'R616 Per Use');
    $group = r616Group([$member]);
    $group->counsellors()->attach($counsellor->id, ['state' => CounsellorGroupTherapyStateEnum::active->value, 'role' => 'NORMAL', 'created_at' => now()->subMonth()]);

    r616Held($group);

    expect(OrganizationInvoiceLine::query()->count())->toBe(0);
    $this->actingAs($member)->get(route('group.therapies.get', ['groupTherapyId' => $group->id]))
        ->assertOk()->assertInertia(fn ($page) => $page
        ->missing('therapy.orgRetainerCoverage')
        ->where('therapy.organizationPayers', [['id' => $retainerOrg->id, 'name' => 'R616 Retainer'], ['id' => $perUseOrg->id, 'name' => 'R616 Per Use']]));

    // Charged to the retainer organisation's card, per use, at the listed price -- no invoice line.
    Http::fake(['*/transaction/charge_authorization' => Http::response([
        'status' => true, 'data' => ['status' => 'success', 'amount' => 10000, 'currency' => 'GHS', 'gateway_response' => 'Approved'],
    ], 200)]);
    $session = Session::factory()->create(['for_type' => GroupTherapy::class, 'for_id' => $group->id, 'payment_type' => 'PAID', 'type' => 'ONLINE', 'start_time' => now()->addDay(), 'end_time' => now()->addDay()->addHour()]);
    $this->actingAs($member)->postJson(route('transactions.initiate.session', ['sessionId' => $session->id]), ['organizationId' => $retainerOrg->id])
        ->assertOk()->assertJsonPath('transaction.status', 'SUCCESS');
    expect(OrganizationInvoiceLine::query()->count())->toBe(0);
});

test('a retainer member whose billing leaves group therapy out, or sets no cap, is offered nothing by it', function (bool $includeGroups, ?array $cap) {
    $counsellor = r616Counsellor();
    [$member] = r616Member(counsellor: $counsellor, cap: $cap);
    OrganizationMemberBillingConfig::query()->update(['include_group_therapies' => $includeGroups]);
    $group = r616Group([$member]);

    expect(GetOrganizationsPayingForGroupPlaceAction::new()->execute($group, $member))->toBeEmpty();
})->with([
    'groups left out' => [false, [100000, 'GHS']],
    'no cap' => [true, null],
]);

// --- The per-session offer ------------------------------------------------------------------------------------------

test('for a group paid per session, "Paid by" is offered per session type at its price -- an in-person session above the cap is told why', function () {
    [$payer, $organization] = r616Member('PAY_PER_USE', cap: [20000, 'GHS']);
    $group = r616Group([$payer]);

    $this->actingAs($payer)->get(route('group.therapies.get', ['groupTherapyId' => $group->id]))
        ->assertOk()->assertInertia(fn ($page) => $page
        ->where('therapy.organizationPayers', [['id' => $organization->id, 'name' => 'R616 Org']])
        ->where('therapy.organizationCoverRefusal', null)
        ->where('therapy.sessionOrganizationCover.ONLINE', ['payers' => [['id' => $organization->id, 'name' => 'R616 Org']], 'refusal' => null])
        ->where('therapy.sessionOrganizationCover.IN_PERSON', ['payers' => [], 'refusal' => 'over_cap']));

    // The charge agrees with the offer: in person refused, online paid.
    Http::fake(['*/transaction/charge_authorization' => Http::response([
        'status' => true, 'data' => ['status' => 'success', 'amount' => 10000, 'currency' => 'GHS', 'gateway_response' => 'Approved'],
    ], 200)]);
    $inPerson = Session::factory()->create(['for_type' => GroupTherapy::class, 'for_id' => $group->id, 'payment_type' => 'PAID', 'type' => 'IN_PERSON', 'start_time' => now()->addDay(), 'end_time' => now()->addDay()->addHour()]);
    $online = Session::factory()->create(['for_type' => GroupTherapy::class, 'for_id' => $group->id, 'payment_type' => 'PAID', 'type' => 'ONLINE', 'start_time' => now()->addDays(2), 'end_time' => now()->addDays(2)->addHour()]);

    $this->actingAs($payer)->postJson(route('transactions.initiate.session', ['sessionId' => $inPerson->id]), ['organizationId' => $organization->id])
        ->assertStatus(422)->assertJsonFragment(['message' => __('payments.organisation_pays.over_cap')]);
    $this->actingAs($payer)->postJson(route('transactions.initiate.session', ['sessionId' => $online->id]), ['organizationId' => $organization->id])
        ->assertOk();
});

test('the per-session offer agrees with the charge for each session type, and a group paid per therapy gets none', function () {
    [$payer, $organization] = r616Member('PAY_PER_USE', cap: [30000, 'GHS']);
    $group = r616Group([$payer]);

    $byType = GetOrganizationsPayingForGroupPlaceAction::new()->bySessionType($group, $payer);
    expect($byType['ONLINE']['payers']->pluck('id')->all())->toBe([$organization->id])
        ->and($byType['IN_PERSON']['payers']->pluck('id')->all())->toBe([$organization->id]);

    $perTherapy = r616Group([$payer], ['per' => 'PER_THERAPY']);
    $this->actingAs($payer)->get(route('group.therapies.get', ['groupTherapyId' => $perTherapy->id]))
        ->assertOk()->assertInertia(fn ($page) => $page
        ->where('therapy.sessionOrganizationCover', null)
        ->where('therapy.organizationPayers', [['id' => $organization->id, 'name' => 'R616 Org']]));

    // Nothing is stored for the stand-in sessions the offer is priced through.
    expect(Session::query()->count())->toBe(0);
});

test('the per-session offer has no in-person answer when the group doesn\'t allow in-person sessions or prices them the same', function (array $overrides) {
    [$payer] = r616Member('PAY_PER_USE', cap: [20000, 'GHS']);
    $group = r616Group([$payer]);
    $group->forceFill($overrides)->save();

    expect(array_keys(GetOrganizationsPayingForGroupPlaceAction::new()->bySessionType($group->fresh(), $payer)))->toBe(['ONLINE']);
})->with([
    'in person not allowed' => [['allow_in_person' => false]],
    'no separate in-person price' => [['payment_data' => ['per' => 'PER_SESSION', 'amount' => 100, 'inPersonAmount' => '', 'currency' => 'GHS']]],
]);

// --- The opt-out is time-aware (review) ------------------------------------------------------------------------------

test('after the opt-out, sessions billed to the organisation stay readable and can\'t be charged; one starting later is the client\'s', function () {
    $counsellor = r616Counsellor();
    [$client] = r616Member(counsellor: $counsellor);
    $therapy = r616Therapy($client, $counsellor);
    $billed = r616Held($therapy);
    expect(OrganizationInvoiceLine::query()->where('session_id', $billed->id)->count())->toBe(1);

    r616Decline($this, $client, $therapy)->assertOk();
    $therapy->refresh();
    $this->travel(1)->minutes();
    $later = Session::factory()->create(['for_type' => Therapy::class, 'for_id' => $therapy->id, 'payment_type' => 'PAID', 'type' => 'ONLINE', 'start_time' => now()->addDay(), 'end_time' => now()->addDay()->addHour()]);
    $gate = EnsureStrictPaymentGateSatisfiedAction::new();

    expect(fn () => $gate->execute($therapy, $client, $billed))->not->toThrow(PaymentRequiredException::class)
        ->and(fn () => $gate->execute($therapy, $client, $later))->toThrow(PaymentRequiredException::class)
        ->and(GetGatedSessionIdsForViewerAction::new()->execute($therapy, $client, collect([$billed, $later])))->toBe([$later->id]);

    Http::fake();
    $this->actingAs($client)->postJson(route('transactions.initiate.session', ['sessionId' => $billed->id]))
        ->assertStatus(422)->assertJsonFragment(['message' => __('payments.errors.already_billed_to_organisation')]);
    Http::assertNothingSent();
});

test('a session in progress at the opt-out is billed to the organisation when held, and the client isn\'t gated or charged in it', function () {
    $counsellor = r616Counsellor();
    [$client] = r616Member(counsellor: $counsellor);
    $therapy = r616Therapy($client, $counsellor);
    $running = Session::factory()->create(['for_type' => Therapy::class, 'for_id' => $therapy->id, 'payment_type' => 'PAID', 'type' => 'ONLINE', 'start_time' => now()->subMinutes(30), 'end_time' => now()->addMinutes(30)]);

    r616Decline($this, $client, $therapy)->assertOk();
    $therapy->refresh();

    expect(fn () => EnsureStrictPaymentGateSatisfiedAction::new()->execute($therapy, $client, $running))->not->toThrow(PaymentRequiredException::class)
        ->and(GetGatedSessionIdsForViewerAction::new()->execute($therapy, $client, collect([$running])))->toBe([]);
    Http::fake();
    $this->actingAs($client)->postJson(route('transactions.initiate.session', ['sessionId' => $running->id]))
        ->assertStatus(422)->assertJsonFragment(['message' => __('payments.errors.already_billed_to_organisation')]);

    RecordOrganizationInvoiceLineForSessionAction::new()->execute($running);
    expect(OrganizationInvoiceLine::query()->where('session_id', $running->id)->where('user_id', $client->id)->count())->toBe(1);
});

test('a therapy paid per therapy can\'t be turned down once a session of it has actually started -- a failed or only scheduled one doesn\'t count', function () {
    $counsellor = r616Counsellor();
    [$client] = r616Member(counsellor: $counsellor);
    $therapy = r616Therapy($client, $counsellor, 'PER_THERAPY');
    $session = Session::factory()->create(['for_type' => Therapy::class, 'for_id' => $therapy->id, 'payment_type' => 'PAID', 'status' => SessionStatusEnum::failed->value, 'start_time' => now()->subHours(3), 'end_time' => now()->subHours(2)]);
    Session::factory()->create(['for_type' => Therapy::class, 'for_id' => $therapy->id, 'payment_type' => 'PAID', 'status' => SessionStatusEnum::pending->value, 'start_time' => now()->subMinutes(5), 'end_time' => now()->addMinutes(55)]);

    expect(DeclineTherapyOrganizationCoverAction::closedBecause($therapy, $client))->toBeNull();

    $session->update(['status' => SessionStatusEnum::in_session->value]);
    r616Decline($this, $client, $therapy)->assertStatus(422)->assertJsonFragment(['message' => __('therapy.org_cover.opt_out.closed_already_started')]);
});

test('asking the retainer organisation to pay per use for a declined therapy says they chose to pay themselves', function () {
    $counsellor = r616Counsellor();
    [$client, $organization] = r616Member(counsellor: $counsellor);
    $therapy = r616Therapy($client, $counsellor);
    r616Decline($this, $client, $therapy)->assertOk();
    $this->travel(1)->minutes();
    $session = Session::factory()->create(['for_type' => Therapy::class, 'for_id' => $therapy->id, 'payment_type' => 'PAID', 'type' => 'ONLINE', 'start_time' => now()->addDay(), 'end_time' => now()->addDay()->addHour()]);
    Http::fake();

    $this->actingAs($client)->postJson(route('transactions.initiate.session', ['sessionId' => $session->id]), ['organizationId' => $organization->id])
        ->assertStatus(422)->assertJsonFragment(['message' => __('therapy.org_cover.opt_out.already')]);
    Http::assertNothingSent();
});

// --- Old retainer lines for group sessions (security L2) -------------------------------------------------------------

test('a group session already on a retainer invoice for a member counts as paid for them: readable, never charged again', function () {
    [$member, $organization] = r616Member();
    $group = r616Group([$member], ['strictPaymentGate' => true]);
    $billed = Session::factory()->create(['for_type' => GroupTherapy::class, 'for_id' => $group->id, 'payment_type' => 'PAID', 'type' => 'ONLINE', 'start_time' => now()->subDays(2), 'end_time' => now()->subDays(2)->addHour()]);
    $other = Session::factory()->create(['for_type' => GroupTherapy::class, 'for_id' => $group->id, 'payment_type' => 'PAID', 'type' => 'ONLINE', 'start_time' => now()->subDay(), 'end_time' => now()->subDay()->addHour()]);
    $invoice = OrganizationInvoice::factory()->create(['organization_id' => $organization->id, 'currency' => 'GHS', 'period_start' => now()->startOfMonth()->toDateString(), 'period_end' => now()->endOfMonth()->toDateString(), 'status' => 'OPEN']);
    OrganizationInvoiceLine::query()->create(['organization_invoice_id' => $invoice->id, 'session_id' => $billed->id, 'user_id' => $member->id,
        'counsellor_id' => $group->counsellors->first()->id, 'net_amount' => 9000, 'fee_amount' => 1000, 'currency' => 'GHS']);
    $gate = EnsureStrictPaymentGateSatisfiedAction::new();

    expect(fn () => $gate->execute($group, $member, $billed))->not->toThrow(PaymentRequiredException::class)
        ->and(fn () => $gate->execute($group, $member, $other))->toThrow(PaymentRequiredException::class)
        ->and($gate->paidSessionIds($member, [$billed->id, $other->id]))->toBe([$billed->id]);

    Http::fake();
    $this->actingAs($member)->postJson(route('transactions.initiate.session', ['sessionId' => $billed->id]))
        ->assertStatus(422)->assertJsonFragment(['message' => __('payments.errors.already_billed_to_organisation')]);
    Http::assertNothingSent();
});

// Security N1: a one-to-one retainer bills session by session -- one line never pays for a whole therapy paid per therapy.
test('a per-therapy one-to-one with one session billed, once the membership ends, gates the client on the next session and lets them pay', function () {
    $counsellor = r616Counsellor();
    [$client, $organization] = r616Member(counsellor: $counsellor);
    $therapy = r616Therapy($client, $counsellor, 'PER_THERAPY');
    r616Held($therapy);
    expect(OrganizationInvoiceLine::query()->count())->toBe(1);

    OrganizationMember::query()->where('organization_id', $organization->id)->where('user_id', $client->id)
        ->update(['status' => OrganizationMemberStatusEnum::ended->value, 'ended_at' => now()]);
    $next = Session::factory()->create(['for_type' => Therapy::class, 'for_id' => $therapy->id, 'payment_type' => 'PAID', 'start_time' => now()->addDay(), 'end_time' => now()->addDay()->addHour()]);

    expect(fn () => EnsureStrictPaymentGateSatisfiedAction::new()->execute($therapy->fresh(), $client, $next))->toThrow(PaymentRequiredException::class);

    Http::fake(['*/transaction/initialize' => Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.com/r616', 'reference' => 'r616_'.uniqid()]], 200)]);
    $this->actingAs($client)->postJson(route('transactions.initiate.therapy', ['therapyId' => $therapy->id]))->assertOk();
});

// Security N2: an organisation with an overdue retainer invoice pays for no group place per use, and isn't offered.
test('a billing-suspended organisation is neither offered nor charged for a group place', function () {
    [$member, $organization] = r616Member('PAY_PER_USE');
    $organization->forceFill(['billing_suspended_at' => now()])->save();
    $group = r616Group([$member]);
    Http::fake();

    expect(GetOrganizationsPayingForGroupPlaceAction::new()->execute($group, $member))->toBeEmpty();
    $session = Session::factory()->create(['for_type' => GroupTherapy::class, 'for_id' => $group->id, 'payment_type' => 'PAID', 'type' => 'ONLINE', 'start_time' => now()->addDay(), 'end_time' => now()->addDay()->addHour()]);
    $this->actingAs($member)->postJson(route('transactions.initiate.session', ['sessionId' => $session->id]), ['organizationId' => $organization->id])
        ->assertStatus(403);
    Http::assertNothingSent();
});

// Reviewer test gap: through the real held transition (SessionService::withSessionLock), not the recorder directly.
test('a session running at the opt-out, confirmed held through the session service, is billed to the organisation', function () {
    $counsellor = r616Counsellor();
    [$client] = r616Member(counsellor: $counsellor);
    $therapy = r616Therapy($client, $counsellor);
    $running = Session::factory()->create(['for_type' => Therapy::class, 'for_id' => $therapy->id, 'payment_type' => 'PAID', 'type' => 'ONLINE',
        'status' => SessionStatusEnum::in_session->value, 'start_time' => now()->subMinutes(50), 'end_time' => now()->addMinutes(10)]);

    r616Decline($this, $client, $therapy)->assertOk();
    $this->travel(15)->minutes();
    $running->update(['status' => SessionStatusEnum::held_confirmation->value]);

    $held = SessionService::new()->confirmEndOnBehalfOfPlatform($running->fresh());

    expect($held?->status)->toBe(SessionStatusEnum::held->value)
        ->and(OrganizationInvoiceLine::query()->where('session_id', $running->id)->where('user_id', $client->id)->count())->toBe(1);
});
