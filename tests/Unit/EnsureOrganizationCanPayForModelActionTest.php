<?php

use App\DTOs\TransactionDTO;
use App\Enums\CounsellorGroupTherapyStateEnum;
use App\Enums\OrganizationCounsellorCompensationTypeEnum;
use App\Enums\OrganizationCounsellorStatusEnum;
use App\Enums\OrganizationMemberBillingModeEnum;
use App\Enums\OrganizationMemberStatusEnum;
use App\Enums\TherapyPaymentTypeEnum;
use App\Enums\TherapyPerPaymentEnum;
use App\Enums\TherapySessionTypeEnum;
use App\Enums\TherapyStatusEnum;
use App\Exceptions\TransactionException;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\Organization;
use App\Models\OrganizationCounsellor;
use App\Models\OrganizationCounsellorCompensation;
use App\Models\OrganizationMember;
use App\Models\OrganizationMemberBillingConfig;
use App\Models\OrganizationPaymentInstrument;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use App\Services\TransactionService;
use Illuminate\Support\Facades\Http;

// SCRUM-48 (TT-7.3a): org-as-payer charge initiation. These tests exercise the full
// TransactionService::initiateCharge() pipeline (Paystack faked), not the gate action in
// isolation, so the wiring in TransactionService is proven too, not just the action's own logic.

function fakesPaystackForOrgPayer(string $reference = 'org_payer_ref'): void
{
    Http::fake([
        '*/transaction/initialize' => Http::response([
            'status' => true,
            'data' => ['authorization_url' => 'https://checkout.paystack.com/'.$reference, 'reference' => $reference],
        ], 200),
    ]);
}

function aPaidTherapyForOrgPayer(Counsellor $counsellor, array $overrides = []): Therapy
{
    return Therapy::factory()->create(array_merge([
        'addedby_type' => User::class,
        'addedby_id' => User::factory()->adult(),
        'counsellor_id' => $counsellor->id,
        'session_type' => TherapySessionTypeEnum::once->value,
        'status' => TherapyStatusEnum::in_session->value,
        'payment_type' => TherapyPaymentTypeEnum::paid->value,
        'payment_data' => ['per' => TherapyPerPaymentEnum::therapy->value, 'amount' => 150, 'currency' => 'GHS'],
    ], $overrides));
}

function aPaidGroupTherapyForOrgPayer(array $overrides = []): GroupTherapy
{
    return GroupTherapy::factory()->create(array_merge([
        'addedby_type' => User::class,
        'addedby_id' => User::factory()->adult(),
        'session_type' => TherapySessionTypeEnum::once->value,
        'status' => TherapyStatusEnum::in_session->value,
        'payment_type' => TherapyPaymentTypeEnum::paid->value,
        'payment_data' => ['per' => TherapyPerPaymentEnum::therapy->value, 'amount' => 150, 'currency' => 'GHS'],
        // SCRUM-595: its creator accepts members whose organisation pays for them.
        'accepts_sponsored_members' => true,
    ], $overrides));
}

// SCRUM-595: $payer as a member of $group -- not its creator (an organisation never pays for a group its member made).
function orgPayerJoins(GroupTherapy $group, User $payer): GroupTherapy
{
    $group->users()->attach($payer->id, ['background_story' => null, 'anonymous' => false]);

    return $group->fresh();
}

// Verified consumer org, an active member (PAY_PER_USE, group therapies included by default) and
// an active counsellor affiliation -- the fully-eligible baseline every rejection test starts
// from and deviates from in exactly one way.
function anEligibleOrgPayerSetup(array $organizationOverrides = [], array $billingConfigOverrides = []): array
{
    $organization = Organization::factory()->create(array_merge([
        'is_provider' => true,
        'is_consumer' => true,
        'verified_at' => now(),
    ], $organizationOverrides));

    $payer = User::factory()->adult()->create();
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()]);

    $member = OrganizationMember::factory()->create([
        'organization_id' => $organization->id,
        'user_id' => $payer->id,
        'status' => OrganizationMemberStatusEnum::active->value,
    ]);

    OrganizationMemberBillingConfig::factory()->create(array_merge(['group_place_cap_amount' => 100000000, 'group_place_cap_currency' => 'GHS',
        'organization_member_id' => $member->id,
        'mode' => OrganizationMemberBillingModeEnum::payPerUse->value,
        'include_group_therapies' => true,
    ], $billingConfigOverrides));

    OrganizationCounsellor::factory()->create([
        'organization_id' => $organization->id,
        'counsellor_id' => $counsellor->id,
        'status' => OrganizationCounsellorStatusEnum::active->value,
    ]);

    return [$organization, $payer, $counsellor];
}

// SCRUM-420: a group is charged to the organisation's card. SCRUM-595: at the group's listed price (GHS 150) -- no
// counsellor's terms needed; the fake answers the card charge.
function orgPayerGivesCard(Organization $organization): void
{
    OrganizationPaymentInstrument::factory()->create(['organization_id' => $organization->id]);

    Http::fake(['*/transaction/charge_authorization' => Http::response([
        'status' => true,
        'data' => ['status' => 'success', 'amount' => 15000, 'currency' => 'GHS', 'gateway_response' => 'Approved'],
    ], 200)]);
}

test('personal-pay (no organizationId) is completely unaffected by the org-as-payer gate', function () {
    fakesPaystackForOrgPayer('personal_pay_ref');

    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()]);
    $therapy = aPaidTherapyForOrgPayer($counsellor);

    $result = TransactionService::new()->initiateCharge(
        TransactionDTO::new()->fromArray(['user' => $therapy->addedby, 'for' => $therapy])
    );

    expect($result['transaction'])->toBeInstanceOf(Transaction::class);
    expect($result['transaction']->organization_id)->toBeNull();
});

// TT-7.3b-c/SCRUM-234: a valid individual-Therapy org charge now goes through
// ChargeOrganizationForModelAction (the org's own saved instrument, at actual cost) -- so this
// fixture also needs compensation terms and a payment instrument, and the fake targets
// charge_authorization instead of initialize.
test('a valid org-as-payer charge succeeds and records which organization financed it', function () {
    // FREE compensation -- share = 0, so the whole charge is the platform fee: 10% (config
    // default) of the therapy's GHS 150 (15000 minor units) listed rate = 1500.
    Http::fake(['*/transaction/charge_authorization' => Http::response([
        'status' => true,
        'data' => ['reference' => 'org_pay_success_ref', 'status' => 'success', 'amount' => 1500, 'currency' => 'GHS', 'gateway_response' => 'Approved'],
    ], 200)]);

    [$organization, $payer, $counsellor] = anEligibleOrgPayerSetup();
    OrganizationPaymentInstrument::factory()->create(['organization_id' => $organization->id]);
    OrganizationCounsellorCompensation::factory()->create([
        'organization_counsellor_id' => OrganizationCounsellor::query()
            ->where('organization_id', $organization->id)
            ->where('counsellor_id', $counsellor->id)
            ->first()->id,
        'type' => OrganizationCounsellorCompensationTypeEnum::free->value,
    ]);
    $therapy = aPaidTherapyForOrgPayer($counsellor, ['addedby_id' => $payer->id]);

    $result = TransactionService::new()->initiateCharge(
        TransactionDTO::new()->fromArray(['user' => $payer, 'for' => $therapy, 'organizationId' => $organization->id, 'organization' => $organization])
    );

    expect($result['transaction'])->toBeInstanceOf(Transaction::class);
    expect($result['transaction']->organization_id)->toBe($organization->id);
    expect($result['authorizationUrl'])->toBeNull();
});

test('a valid org-as-payer charge with no payment instrument on file is rejected, not silently charged personally', function () {
    [$organization, $payer, $counsellor] = anEligibleOrgPayerSetup();
    OrganizationCounsellorCompensation::factory()->create([
        'organization_counsellor_id' => OrganizationCounsellor::query()
            ->where('organization_id', $organization->id)
            ->where('counsellor_id', $counsellor->id)
            ->first()->id,
        'type' => OrganizationCounsellorCompensationTypeEnum::free->value,
    ]);
    $therapy = aPaidTherapyForOrgPayer($counsellor, ['addedby_id' => $payer->id]);

    expect(fn () => TransactionService::new()->initiateCharge(
        TransactionDTO::new()->fromArray(['user' => $payer, 'for' => $therapy, 'organizationId' => $organization->id, 'organization' => $organization])
    ))->toThrow(TransactionException::class, 'This organization has no payment instrument on file.');

    $this->assertDatabaseMissing('transactions', ['for_type' => Therapy::class, 'for_id' => $therapy->id]);
});

test('a valid org-as-payer charge with no compensation terms set is rejected, not silently charged personally', function () {
    [$organization, $payer, $counsellor] = anEligibleOrgPayerSetup();
    OrganizationPaymentInstrument::factory()->create(['organization_id' => $organization->id]);
    $therapy = aPaidTherapyForOrgPayer($counsellor, ['addedby_id' => $payer->id]);

    expect(fn () => TransactionService::new()->initiateCharge(
        TransactionDTO::new()->fromArray(['user' => $payer, 'for' => $therapy, 'organizationId' => $organization->id, 'organization' => $organization])
    ))->toThrow(TransactionException::class, 'This counsellor has no active compensation terms with this organization.');
});

test('an organizationId that does not resolve to a real organization is rejected, not silently charged personally', function () {
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()]);
    $therapy = aPaidTherapyForOrgPayer($counsellor);

    expect(fn () => TransactionService::new()->initiateCharge(
        TransactionDTO::new()->fromArray(['user' => $therapy->addedby, 'for' => $therapy, 'organizationId' => 999999])
    ))->toThrow(TransactionException::class, 'You are not authorised to pay for this through this organisation.');

    $this->assertDatabaseMissing('transactions', ['for_type' => Therapy::class, 'for_id' => $therapy->id]);
});

test('a member with no affiliation to the named organization is rejected', function () {
    $organization = Organization::factory()->create(['is_provider' => true, 'is_consumer' => true, 'verified_at' => now()]);
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()]);
    $therapy = aPaidTherapyForOrgPayer($counsellor);

    expect(fn () => TransactionService::new()->initiateCharge(
        TransactionDTO::new()->fromArray(['user' => $therapy->addedby, 'for' => $therapy, 'organizationId' => $organization->id, 'organization' => $organization])
    ))->toThrow(TransactionException::class, 'You are not authorised to pay for this through this organisation.');
});

test('a member whose affiliation to the organization has ended is rejected', function () {
    [$organization, $payer, $counsellor] = anEligibleOrgPayerSetup();
    OrganizationMember::query()->where('organization_id', $organization->id)->where('user_id', $payer->id)
        ->update(['status' => OrganizationMemberStatusEnum::ended->value]);
    $therapy = aPaidTherapyForOrgPayer($counsellor, ['addedby_id' => $payer->id]);

    expect(fn () => TransactionService::new()->initiateCharge(
        TransactionDTO::new()->fromArray(['user' => $payer, 'for' => $therapy, 'organizationId' => $organization->id, 'organization' => $organization])
    ))->toThrow(TransactionException::class, 'You are not authorised to pay for this through this organisation.');
});

test('an unverified organization is rejected even with an otherwise-eligible member and counsellor', function () {
    [$organization, $payer, $counsellor] = anEligibleOrgPayerSetup(['verified_at' => null]);
    $therapy = aPaidTherapyForOrgPayer($counsellor, ['addedby_id' => $payer->id]);

    expect(fn () => TransactionService::new()->initiateCharge(
        TransactionDTO::new()->fromArray(['user' => $payer, 'for' => $therapy, 'organizationId' => $organization->id, 'organization' => $organization])
    ))->toThrow(TransactionException::class, 'You are not authorised to pay for this through this organisation.');
});

test('an organization that is no longer consumer-capable is rejected even if it was when membership was created', function () {
    [$organization, $payer, $counsellor] = anEligibleOrgPayerSetup();
    // Simulates is_consumer being toggled off after membership already exists -- UpdateOrganizationAction
    // doesn't retroactively remove existing members, so this must be re-checked here, not only at
    // membership-creation time.
    $organization->update(['is_consumer' => false]);
    $therapy = aPaidTherapyForOrgPayer($counsellor, ['addedby_id' => $payer->id]);

    expect(fn () => TransactionService::new()->initiateCharge(
        TransactionDTO::new()->fromArray(['user' => $payer, 'for' => $therapy, 'organizationId' => $organization->id, 'organization' => $organization])
    ))->toThrow(TransactionException::class, 'You are not authorised to pay for this through this organisation.');
});

test('a counsellor with only a pending (not active) affiliation to the organization is rejected', function () {
    [$organization, $payer, $counsellor] = anEligibleOrgPayerSetup();
    OrganizationCounsellor::query()->where('organization_id', $organization->id)->where('counsellor_id', $counsellor->id)
        ->update(['status' => OrganizationCounsellorStatusEnum::pending->value]);
    $therapy = aPaidTherapyForOrgPayer($counsellor, ['addedby_id' => $payer->id]);

    expect(fn () => TransactionService::new()->initiateCharge(
        TransactionDTO::new()->fromArray(['user' => $payer, 'for' => $therapy, 'organizationId' => $organization->id, 'organization' => $organization])
    ))->toThrow(TransactionException::class, 'You are not authorised to pay for this through this organisation.');
});

test('a member on retainer billing is rejected with a specific, own-status message', function () {
    [$organization, $payer, $counsellor] = anEligibleOrgPayerSetup([], ['mode' => OrganizationMemberBillingModeEnum::retainer->value]);
    $therapy = aPaidTherapyForOrgPayer($counsellor, ['addedby_id' => $payer->id]);

    expect(fn () => TransactionService::new()->initiateCharge(
        TransactionDTO::new()->fromArray(['user' => $payer, 'for' => $therapy, 'organizationId' => $organization->id, 'organization' => $organization])
    ))->toThrow(TransactionException::class, 'Your organisation covers this on a retainer basis -- no per-transaction payment is needed here.');
});

test('a member whose billing config excludes group therapies is rejected when paying for a GroupTherapy', function () {
    [$organization, $payer, $counsellor] = anEligibleOrgPayerSetup([], ['include_group_therapies' => false]);
    $groupTherapy = orgPayerJoins(aPaidGroupTherapyForOrgPayer(), $payer);
    $groupTherapy->counsellors()->attach($counsellor->id, ['state' => CounsellorGroupTherapyStateEnum::active->value, 'role' => 'NORMAL']);

    expect(fn () => TransactionService::new()->initiateCharge(
        TransactionDTO::new()->fromArray(['user' => $payer, 'for' => $groupTherapy, 'organizationId' => $organization->id, 'organization' => $organization])
    ))->toThrow(TransactionException::class, "Your organisation's billing doesn't cover group therapies.");
});

// SCRUM-595: a group's place is charged at its listed price and split among its counsellors -- no counsellor's terms
// with the organisation come into it. Covered iff the member's organisation pays per use (group therapy included) and
// the group accepts members whose organisation pays for them.
test('a GroupTherapy is charged to the organisation\'s card whatever its counsellors\' terms -- none, or no link at all', function () {
    [$organization, $payer, $linkedCounsellor] = anEligibleOrgPayerSetup();
    orgPayerGivesCard($organization);
    $outsider = Counsellor::factory()->create(['user_id' => User::factory()->adult()]);

    $groupTherapy = orgPayerJoins(aPaidGroupTherapyForOrgPayer(), $payer);
    $groupTherapy->counsellors()->attach([$linkedCounsellor->id, $outsider->id], [
        'state' => CounsellorGroupTherapyStateEnum::active->value, 'role' => 'NORMAL',
    ]);

    $result = TransactionService::new()->initiateCharge(
        TransactionDTO::new()->fromArray(['user' => $payer, 'for' => $groupTherapy, 'organizationId' => $organization->id, 'organization' => $organization])
    );

    expect($result['authorizationUrl'])->toBeNull()
        ->and($result['transaction']->organization_id)->toBe($organization->id)
        ->and($result['transaction']->amount)->toBe(15000)
        ->and($result['transaction']->reference)->toStartWith('org_charge_');
    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'transaction/initialize'));
});

test('a GroupTherapy made by a counsellor with no link to the organisation can still be paid for', function () {
    [$organization, $payer] = anEligibleOrgPayerSetup();
    orgPayerGivesCard($organization);
    $creatorCounsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()]);

    $groupTherapy = aPaidGroupTherapyForOrgPayer(['addedby_type' => Counsellor::class, 'addedby_id' => $creatorCounsellor->id]);
    $groupTherapy->users()->attach($payer->id, ['background_story' => null, 'anonymous' => false]);

    $result = TransactionService::new()->initiateCharge(
        TransactionDTO::new()->fromArray(['user' => $payer, 'for' => $groupTherapy, 'organizationId' => $organization->id, 'organization' => $organization])
    );

    expect($result['transaction']->organization_id)->toBe($organization->id);
});

test('a GroupTherapy that doesn\'t accept organisation-sponsored members -- or hasn\'t chosen yet -- is refused', function (?bool $accepts) {
    [$organization, $payer, $counsellor] = anEligibleOrgPayerSetup();
    orgPayerGivesCard($organization);
    $groupTherapy = orgPayerJoins(aPaidGroupTherapyForOrgPayer(['accepts_sponsored_members' => $accepts]), $payer);
    $groupTherapy->counsellors()->attach($counsellor->id, ['state' => CounsellorGroupTherapyStateEnum::active->value, 'role' => 'NORMAL']);

    expect(fn () => TransactionService::new()->initiateCharge(
        TransactionDTO::new()->fromArray(['user' => $payer, 'for' => $groupTherapy, 'organizationId' => $organization->id, 'organization' => $organization])
    ))->toThrow(TransactionException::class, __('payments.organisation_pays.group_not_accepting'));

    $this->assertDatabaseMissing('transactions', ['for_type' => GroupTherapy::class, 'for_id' => $groupTherapy->id]);
    Http::assertNothingSent();
})->with(['not accepted' => [false], 'not chosen yet' => [null]]);

// SCRUM-248/272 (security review): an org charge that timed out may still have gone through, so
// charging again with a new reference could take the money twice.
function orgPayerChargeSetupForRetry(): array
{
    [$organization, $payer, $counsellor] = anEligibleOrgPayerSetup();
    OrganizationPaymentInstrument::factory()->create(['organization_id' => $organization->id]);
    OrganizationCounsellorCompensation::factory()->create([
        'organization_counsellor_id' => OrganizationCounsellor::query()
            ->where('organization_id', $organization->id)->where('counsellor_id', $counsellor->id)->first()->id,
        'type' => OrganizationCounsellorCompensationTypeEnum::free->value,
    ]);
    $therapy = aPaidTherapyForOrgPayer($counsellor, ['addedby_id' => $payer->id]);

    return [$organization, $payer, $therapy];
}

test('a new org charge is refused while a recent one for the same therapy is still being confirmed', function () {
    Http::fake();
    [$organization, $payer, $therapy] = orgPayerChargeSetupForRetry();
    Transaction::factory()->create([
        'for_type' => Therapy::class, 'for_id' => $therapy->id, 'user_id' => $payer->id, 'organization_id' => $organization->id,
        'reference' => 'org_charge_earlier', 'status' => 'PENDING', 'created_at' => now()->subMinutes(2),
    ]);

    expect(fn () => TransactionService::new()->initiateCharge(
        TransactionDTO::new()->fromArray(['user' => $payer, 'for' => $therapy, 'organizationId' => $organization->id, 'organization' => $organization])
    ))->toThrow(TransactionException::class, 'A previous charge for this is still being confirmed.');

    Http::assertNothingSent();
});

test('an old pending org charge Paystack never received is failed first, then a new charge goes ahead', function () {
    Http::fake([
        '*/transaction/verify/*' => Http::response(['status' => false, 'message' => 'Transaction reference not found'], 400),
        '*/transaction/charge_authorization' => Http::response(['status' => true, 'data' => [
            'reference' => 'x', 'status' => 'success', 'amount' => 1500, 'currency' => 'GHS', 'gateway_response' => 'Approved',
        ]], 200),
    ]);
    [$organization, $payer, $therapy] = orgPayerChargeSetupForRetry();
    $earlier = Transaction::factory()->create([
        'for_type' => Therapy::class, 'for_id' => $therapy->id, 'user_id' => $payer->id, 'organization_id' => $organization->id,
        'reference' => 'org_charge_earlier', 'status' => 'PENDING', 'created_at' => now()->subHour(),
    ]);

    $result = TransactionService::new()->initiateCharge(
        TransactionDTO::new()->fromArray(['user' => $payer, 'for' => $therapy, 'organizationId' => $organization->id, 'organization' => $organization])
    );

    expect($earlier->fresh()->status)->toBe('FAILED')
        ->and($result['transaction']->id)->not->toBe($earlier->id);
});
