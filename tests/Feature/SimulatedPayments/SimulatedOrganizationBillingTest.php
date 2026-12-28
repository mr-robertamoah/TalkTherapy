<?php

use App\Actions\Organization\CaptureOrganizationPaymentInstrumentAction;
use App\Actions\Organization\RecordOrganizationInvoiceLineForSessionAction;
use App\Actions\Organization\SettleDueOrganizationInvoicesAction;
use App\Actions\Organization\SettleOrganizationInvoiceAction;
use App\Actions\Organization\UpdateOrganizationInvoiceStatusAction;
use App\Actions\Transaction\ChargeOrganizationForModelAction;
use App\Actions\Transaction\GenerateCounsellorEarningsAction;
use App\Actions\Transaction\ReconcileStalePendingOrganizationChargesAction;
use App\DTOs\TransactionDTO;
use App\Enums\OrganizationAdminRoleEnum;
use App\Enums\OrganizationCounsellorCompensationTypeEnum;
use App\Enums\OrganizationCounsellorStatusEnum;
use App\Enums\OrganizationInvoiceStatusEnum;
use App\Enums\OrganizationMemberBillingModeEnum;
use App\Enums\TherapyPaymentTypeEnum;
use App\Enums\TherapyPerPaymentEnum;
use App\Enums\TherapySessionTypeEnum;
use App\Enums\TherapyStatusEnum;
use App\Enums\TransactionStatusEnum;
use App\Exceptions\TransactionException;
use App\Jobs\ProcessOrganizationInvoiceSettlementJob;
use App\Models\Counsellor;
use App\Models\CounsellorEarning;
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
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use App\Support\OrganizationReconciliationCsv;
use App\Support\SimulatedPayments;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;

// SCRUM-566 (SCRUM-561 M4): organisation billing while payments are simulated -- card registration, pay-per-use
// charges, retainer invoices and their settlement, the stale-charge sweep, and the reconciliation page, CSV and PDF.
// Every flow makes zero Paystack calls with the switch on, and every simulated identifier carries the marker (security
// L3). Helpers are file-local and sob-prefixed (--parallel).

beforeEach(function () {
    config([
        'payments.simulated' => false,
        'services.paystack.secret_key' => 'sk_test_sob',
        'services.paystack.public_key' => 'pk_test_sob',
        'settings.platform_fee_percentage' => 10,
    ]);
    // Recorded (assertNothingSent), and any request no test stubs throws instead of leaving the app.
    Http::preventStrayRequests();
    Http::fake([]);
});

function sobSwitch(bool $on): void
{
    config(['payments.simulated' => $on]);
}

/** @return array{0: Organization, 1: User} a verified consumer organisation and its owner */
function sobOrganization(): array
{
    $organization = Organization::factory()->create(['is_consumer' => true, 'verified_at' => now()]);
    $owner = User::factory()->create();
    $organization->admins()->attach($owner->id, ['role' => OrganizationAdminRoleEnum::owner->value]);

    return [$organization, $owner];
}

// A counsellor working for $organization at a fixed GHS 50 a unit.
function sobCounsellor(Organization $organization): Counsellor
{
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()]);
    $affiliation = OrganizationCounsellor::factory()->create([
        'organization_id' => $organization->id, 'counsellor_id' => $counsellor->id, 'status' => OrganizationCounsellorStatusEnum::active->value,
    ]);
    OrganizationCounsellorCompensation::factory()->create([
        'organization_counsellor_id' => $affiliation->id, 'type' => OrganizationCounsellorCompensationTypeEnum::fixed->value,
        'amount' => 5000, 'currency' => 'GHS',
    ]);

    return $counsellor;
}

function sobMember(Organization $organization, OrganizationMemberBillingModeEnum $mode): User
{
    $member = User::factory()->create();
    $membership = OrganizationMember::factory()->create(['organization_id' => $organization->id, 'user_id' => $member->id]);
    OrganizationMemberBillingConfig::factory()->create(['organization_member_id' => $membership->id, 'mode' => $mode->value]);

    return $member;
}

// A paid GHS 100 therapy -- one started while payments were simulated if $startedSimulated.
function sobTherapy(User $member, Counsellor $counsellor, bool $startedSimulated = false): Therapy
{
    return Therapy::factory()->create([
        'addedby_type' => User::class, 'addedby_id' => $member->id, 'counsellor_id' => $counsellor->id,
        'session_type' => TherapySessionTypeEnum::once->value, 'status' => TherapyStatusEnum::in_session->value,
        'payment_type' => TherapyPaymentTypeEnum::paid->value,
        'payment_data' => ['per' => TherapyPerPaymentEnum::therapy->value, 'amount' => 100, 'currency' => 'GHS'],
        'payments_simulated_at' => $startedSimulated ? now()->subDay() : null,
    ]);
}

function sobSession(Therapy $therapy): Session
{
    return Session::factory()->create(['for_id' => $therapy->id, 'for_type' => Therapy::class]);
}

function sobCard(Organization $organization, bool $simulated): OrganizationPaymentInstrument
{
    return OrganizationPaymentInstrument::factory()->create([
        'organization_id' => $organization->id, 'currency' => 'GHS', 'is_simulated' => $simulated,
        ...($simulated ? ['authorization_code' => SimulatedPayments::identifier('AUTH_')] : []),
    ]);
}

function sobCharge(Organization $organization, User $member, Therapy $therapy): Transaction
{
    return ChargeOrganizationForModelAction::new()->execute(TransactionDTO::new()->fromArray([
        'user' => $member, 'for' => $therapy, 'organization' => $organization,
    ]));
}

// A closed, still-open retainer invoice (real or simulated) with one GHS 60 line.
function sobClosedInvoice(Organization $organization, bool $simulated, int $monthsAgo = 1): OrganizationInvoice
{
    $start = now()->subMonthsNoOverflow($monthsAgo)->startOfMonth();
    $invoice = OrganizationInvoice::factory()->create([
        'organization_id' => $organization->id, 'currency' => 'GHS', 'status' => OrganizationInvoiceStatusEnum::open->value,
        'period_start' => $start->toDateString(), 'period_end' => $start->copy()->endOfMonth()->toDateString(), 'is_simulated' => $simulated,
    ]);
    OrganizationInvoiceLine::factory()->create([
        'organization_invoice_id' => $invoice->id, 'net_amount' => 5000, 'fee_amount' => 1000, 'currency' => 'GHS',
        'counsellor_id' => sobCounsellor($organization)->id,
    ]);

    return $invoice;
}

// --- Card registration ---------------------------------------------------------------------------------------------

test('with the switch on, a card is registered as simulated without any Paystack call', function () {
    sobSwitch(true);
    [$organization, $owner] = sobOrganization();
    $this->actingAs($owner);

    $started = $this->postJson(route('organizations.payment_instrument.initiate', ['organizationId' => $organization->id]), ['currency' => 'GHS'])
        ->assertOk();

    $transaction = Transaction::query()->where('for_type', Organization::class)->sole();
    expect($transaction->is_simulated)->toBeTrue()
        ->and(SimulatedPayments::isSimulatedIdentifier($transaction->reference))->toBeTrue()
        // No checkout page: straight back to the app's own callback.
        ->and($started->json('authorizationUrl'))->toStartWith(route('transactions.callback'));

    $this->get($started->json('authorizationUrl'))
        ->assertRedirect(route('organizations.payment_instrument', ['organizationId' => $organization->id]));

    $card = $organization->fresh()->paymentInstrument;
    expect($transaction->fresh()->status)->toBe(TransactionStatusEnum::success->value)
        ->and($card->is_simulated)->toBeTrue()
        ->and($card->card_type)->toBe('Simulated')
        ->and(SimulatedPayments::isSimulatedIdentifier($card->authorization_code))->toBeTrue();
    Http::assertNothingSent();

    // The page labels it.
    $this->get(route('organizations.payment_instrument', ['organizationId' => $organization->id]))
        ->assertInertia(fn ($page) => $page->where('paymentInstrument.isSimulated', true)->where('paymentsSimulated', true));
});

test('a real card re-registered while simulated becomes simulated, and back again -- the credit never crosses over', function () {
    [$organization, $owner] = sobOrganization();
    $real = sobCard($organization, false);
    $real->update(['pending_credit_amount' => 700]);
    $verification = fn (bool $simulated, int $amount) => Transaction::factory()->create([
        'for_type' => Organization::class, 'for_id' => $organization->id, 'user_id' => $owner->id, 'amount' => $amount, 'currency' => 'GHS',
        'status' => TransactionStatusEnum::success->value, 'is_simulated' => $simulated,
        'reference' => $simulated ? SimulatedPayments::identifier() : 'sob_'.Str::uuid(),
    ]);

    CaptureOrganizationPaymentInstrumentAction::new()->execute($verification(true, 100), [
        'authorization_code' => SimulatedPayments::identifier('AUTH_'), 'reusable' => true, 'last4' => '0000', 'card_type' => 'Simulated',
    ]);

    $card = $real->fresh();
    expect($card->is_simulated)->toBeTrue()
        ->and(SimulatedPayments::isSimulatedIdentifier($card->authorization_code))->toBeTrue()
        // A simulated verification took no money: no credit -- and the real card's 700 isn't folded into it.
        ->and($card->pending_credit_amount)->toBe(0);

    CaptureOrganizationPaymentInstrumentAction::new()->execute($verification(false, 300), [
        'authorization_code' => 'AUTH_sobreal', 'reusable' => true, 'last4' => '4242', 'card_type' => 'visa',
    ]);

    $card = $real->fresh();
    expect($card->is_simulated)->toBeFalse()
        ->and($card->authorization_code)->toBe('AUTH_sobreal')
        // Only this real verification's credit: nothing simulated carried over.
        ->and($card->pending_credit_amount)->toBe(300)
        ->and(OrganizationPaymentInstrument::query()->count())->toBe(1);
});

test('with the switch off, card registration still goes to Paystack and saves a real card', function () {
    [$organization, $owner] = sobOrganization();
    Http::fake([
        '*/transaction/initialize' => Http::response(['status' => true, 'data' => ['reference' => 'sob_real_reg', 'authorization_url' => 'https://checkout.paystack.com/sob']], 200),
        '*/transaction/verify/*' => Http::response(['status' => true, 'data' => [
            'status' => 'success', 'reference' => 'sob_real_reg', 'amount' => 100, 'currency' => 'GHS', 'gateway_response' => 'Approved',
            'authorization' => ['authorization_code' => 'AUTH_sob_real', 'reusable' => true, 'last4' => '4242'],
        ]], 200),
    ]);
    $this->actingAs($owner);

    $this->postJson(route('organizations.payment_instrument.initiate', ['organizationId' => $organization->id]), ['currency' => 'GHS'])
        ->assertJson(['authorizationUrl' => 'https://checkout.paystack.com/sob']);
    $this->get(route('transactions.callback', ['reference' => 'sob_real_reg']));

    expect(Transaction::query()->where('reference', 'sob_real_reg')->sole()->is_simulated)->toBeFalse()
        ->and($organization->fresh()->paymentInstrument->is_simulated)->toBeFalse();
    Http::assertSentCount(2);
});

// --- Pay-per-use ---------------------------------------------------------------------------------------------------

test('with the switch on, a pay-per-use charge is simulated: no Paystack call, simulated earnings', function (bool $simulatedCard) {
    sobSwitch(true);
    [$organization] = sobOrganization();
    sobCard($organization, $simulatedCard);
    $member = sobMember($organization, OrganizationMemberBillingModeEnum::payPerUse);

    $transaction = sobCharge($organization, $member, sobTherapy($member, sobCounsellor($organization)));

    expect($transaction->status)->toBe(TransactionStatusEnum::success->value)
        ->and($transaction->is_simulated)->toBeTrue()
        ->and($transaction->amount)->toBe(6000)
        // The sweep's and the "still being confirmed" check's prefix search still matches.
        ->and($transaction->reference)->toStartWith(ChargeOrganizationForModelAction::REFERENCE_PREFIX)
        ->and(SimulatedPayments::isSimulatedIdentifier($transaction->reference))->toBeTrue()
        ->and(CounsellorEarning::query()->where('transaction_id', $transaction->id)->sole()->is_simulated)->toBeTrue();
    Http::assertNothingSent();
})->with(['a simulated card' => true, 'a real card' => false]);

test('a therapy started while simulated is still charged as simulated after the switch goes off', function () {
    [$organization] = sobOrganization();
    sobCard($organization, false);
    $member = sobMember($organization, OrganizationMemberBillingModeEnum::payPerUse);

    $transaction = sobCharge($organization, $member, sobTherapy($member, sobCounsellor($organization), startedSimulated: true));

    expect($transaction->is_simulated)->toBeTrue()
        ->and($transaction->status)->toBe(TransactionStatusEnum::success->value);
    Http::assertNothingSent();
});

test('a simulated card is no card for a real charge', function () {
    [$organization] = sobOrganization();
    sobCard($organization, true);
    $member = sobMember($organization, OrganizationMemberBillingModeEnum::payPerUse);

    expect(fn () => sobCharge($organization, $member, sobTherapy($member, sobCounsellor($organization))))
        ->toThrow(TransactionException::class, 'This organization has no payment instrument on file.');

    expect(Transaction::query()->count())->toBe(0);
    Http::assertNothingSent();
});

test('with the switch off, a real pay-per-use charge still goes to Paystack', function () {
    [$organization] = sobOrganization();
    sobCard($organization, false);
    $member = sobMember($organization, OrganizationMemberBillingModeEnum::payPerUse);
    Http::fake(['*/transaction/charge_authorization' => Http::response([
        'status' => true, 'data' => ['status' => 'success', 'amount' => 6000, 'currency' => 'GHS', 'gateway_response' => 'Approved'],
    ], 200)]);

    $transaction = sobCharge($organization, $member, sobTherapy($member, sobCounsellor($organization)));

    expect($transaction->is_simulated)->toBeFalse()
        ->and(SimulatedPayments::isSimulatedIdentifier($transaction->reference))->toBeFalse()
        ->and($transaction->status)->toBe(TransactionStatusEnum::success->value);
    Http::assertSentCount(1);
});

test('the stale organisation-charge sweep skips simulated charges', function () {
    [$organization] = sobOrganization();
    $member = sobMember($organization, OrganizationMemberBillingModeEnum::payPerUse);
    $charge = Transaction::factory()->create([
        'for_type' => Therapy::class, 'for_id' => sobTherapy($member, sobCounsellor($organization))->id, 'user_id' => $member->id,
        'organization_id' => $organization->id, 'reference' => SimulatedPayments::identifier(ChargeOrganizationForModelAction::REFERENCE_PREFIX),
        'status' => TransactionStatusEnum::pending->value, 'is_simulated' => true, 'created_at' => now()->subDay(),
    ]);

    ReconcileStalePendingOrganizationChargesAction::new()->execute();

    expect($charge->fresh()->status)->toBe(TransactionStatusEnum::pending->value);
    Http::assertNothingSent();
});

// --- Retainer invoice lines ----------------------------------------------------------------------------------------

test('with the switch on, a held session\'s line goes on the period\'s simulated invoice', function () {
    sobSwitch(true);
    [$organization] = sobOrganization();
    $member = sobMember($organization, OrganizationMemberBillingModeEnum::retainer);

    RecordOrganizationInvoiceLineForSessionAction::new()->execute(sobSession(sobTherapy($member, sobCounsellor($organization))));

    expect(OrganizationInvoice::query()->sole()->is_simulated)->toBeTrue()
        ->and(OrganizationInvoiceLine::query()->count())->toBe(1);
});

test('a therapy started while simulated goes on a separate simulated invoice under a real retainer -- never mixed', function () {
    [$organization] = sobOrganization();
    $member = sobMember($organization, OrganizationMemberBillingModeEnum::retainer);
    $counsellor = sobCounsellor($organization);

    RecordOrganizationInvoiceLineForSessionAction::new()->execute(sobSession(sobTherapy($member, $counsellor)));
    RecordOrganizationInvoiceLineForSessionAction::new()->execute(sobSession(sobTherapy($member, $counsellor, startedSimulated: true)));

    $real = OrganizationInvoice::query()->whereReal()->sole();
    $simulated = OrganizationInvoice::query()->whereSimulated()->sole();
    expect($real->period_start->toDateString())->toBe($simulated->period_start->toDateString())
        ->and($real->lines()->count())->toBe(1)
        ->and($simulated->lines()->count())->toBe(1)
        ->and($real->lines()->sole()->session->for->payments_simulated_at)->toBeNull()
        ->and($simulated->lines()->sole()->session->for->payments_simulated_at)->not->toBeNull();
});

test('after the switch goes off mid-period, the rest of the period stays on its simulated invoice', function () {
    [$organization] = sobOrganization();
    $member = sobMember($organization, OrganizationMemberBillingModeEnum::retainer);
    $counsellor = sobCounsellor($organization);

    sobSwitch(true);
    RecordOrganizationInvoiceLineForSessionAction::new()->execute(sobSession(sobTherapy($member, $counsellor)));
    sobSwitch(false);
    RecordOrganizationInvoiceLineForSessionAction::new()->execute(sobSession(sobTherapy($member, $counsellor)));

    expect(OrganizationInvoice::query()->sole()->is_simulated)->toBeTrue()
        ->and(OrganizationInvoice::query()->sole()->opened_while_simulated)->toBeTrue()
        ->and(OrganizationInvoiceLine::query()->count())->toBe(2);

    // The next period is real again.
    $this->travel(1)->months();
    RecordOrganizationInvoiceLineForSessionAction::new()->execute(sobSession(sobTherapy($member, $counsellor)));

    expect(OrganizationInvoice::query()->whereReal()->sole()->lines()->count())->toBe(1);
});

test('a session from an older simulated therapy after the switch is off doesn\'t pull the period\'s real sessions onto its simulated invoice', function () {
    [$organization] = sobOrganization();
    sobCard($organization, false);
    $member = sobMember($organization, OrganizationMemberBillingModeEnum::retainer);
    $counsellor = sobCounsellor($organization);

    // Switch off: a therapy started while it was on comes first in the period, then a real one.
    RecordOrganizationInvoiceLineForSessionAction::new()->execute(sobSession(sobTherapy($member, $counsellor, startedSimulated: true)));
    RecordOrganizationInvoiceLineForSessionAction::new()->execute(sobSession(sobTherapy($member, $counsellor)));

    $simulated = OrganizationInvoice::query()->whereSimulated()->sole();
    $real = OrganizationInvoice::query()->whereReal()->sole();
    expect($simulated->opened_while_simulated)->toBeFalse()
        ->and($simulated->lines()->count())->toBe(1)
        ->and($real->lines()->count())->toBe(1);

    // After the period, the real invoice is charged; the simulated one settles with nothing to pay.
    $this->travel(1)->months();
    Http::fake(['*/transaction/charge_authorization' => Http::response([
        'status' => true, 'data' => ['status' => 'success', 'amount' => 6000, 'currency' => 'GHS', 'gateway_response' => 'Approved'],
    ], 200)]);
    SettleDueOrganizationInvoicesAction::new()->execute();

    expect($real->fresh()->status)->toBe(OrganizationInvoiceStatusEnum::settled->value)
        ->and($simulated->fresh()->status)->toBe(OrganizationInvoiceStatusEnum::settled->value);
    Http::assertSentCount(1);
    Http::assertSent(fn ($request) => (int) $request['amount'] === 6000 && ! SimulatedPayments::isSimulatedIdentifier($request['reference']));
});

test('a period that opened real stays real after the switch is on and off again mid-period', function () {
    [$organization] = sobOrganization();
    $member = sobMember($organization, OrganizationMemberBillingModeEnum::retainer);
    $counsellor = sobCounsellor($organization);

    RecordOrganizationInvoiceLineForSessionAction::new()->execute(sobSession(sobTherapy($member, $counsellor)));
    sobSwitch(true);
    RecordOrganizationInvoiceLineForSessionAction::new()->execute(sobSession(sobTherapy($member, $counsellor)));
    sobSwitch(false);
    RecordOrganizationInvoiceLineForSessionAction::new()->execute(sobSession(sobTherapy($member, $counsellor)));

    $simulated = OrganizationInvoice::query()->whereSimulated()->sole();
    expect($simulated->opened_while_simulated)->toBeFalse()
        ->and($simulated->lines()->count())->toBe(1)
        ->and(OrganizationInvoice::query()->whereReal()->sole()->lines()->count())->toBe(2);
});

// --- Settlement ----------------------------------------------------------------------------------------------------

test('the settlement sweep settles a simulated invoice with no Paystack call and no card, and a real one with Paystack -- apart', function () {
    [$organization] = sobOrganization();
    sobCard($organization, false);
    $simulated = sobClosedInvoice($organization, true);
    $real = sobClosedInvoice($organization, false);
    Http::fake(['*/transaction/charge_authorization' => Http::response([
        'status' => true, 'data' => ['status' => 'success', 'amount' => 6000, 'currency' => 'GHS', 'gateway_response' => 'Approved'],
    ], 200)]);

    SettleDueOrganizationInvoicesAction::new()->execute();

    $simulatedSettlement = Transaction::query()->where('for_type', OrganizationInvoice::class)->where('for_id', $simulated->id)->sole();
    $realSettlement = Transaction::query()->where('for_type', OrganizationInvoice::class)->where('for_id', $real->id)->sole();

    expect($simulated->fresh()->status)->toBe(OrganizationInvoiceStatusEnum::settled->value)
        ->and($simulatedSettlement->is_simulated)->toBeTrue()
        ->and(SimulatedPayments::isSimulatedIdentifier($simulatedSettlement->reference))->toBeTrue()
        ->and($simulatedSettlement->statusHistories()->oldest('id')->first()->message)->toBe(SettleOrganizationInvoiceAction::SIMULATED_MESSAGE)
        ->and(CounsellorEarning::query()->where('transaction_id', $simulatedSettlement->id)->sole()->is_simulated)->toBeTrue()
        ->and($real->fresh()->status)->toBe(OrganizationInvoiceStatusEnum::settled->value)
        ->and($realSettlement->is_simulated)->toBeFalse()
        ->and(CounsellorEarning::query()->where('transaction_id', $realSettlement->id)->sole()->is_simulated)->toBeFalse();

    // One Paystack call -- the real invoice's, for its own reference.
    Http::assertSentCount(1);
    Http::assertSent(fn ($request) => $request['reference'] === $realSettlement->reference);
});

test('with the switch on and no card at all, a simulated invoice still settles and never suspends the organisation', function () {
    sobSwitch(true);
    [$organization] = sobOrganization();
    $invoice = sobClosedInvoice($organization, true);

    SettleDueOrganizationInvoicesAction::new()->execute();

    expect($invoice->fresh()->status)->toBe(OrganizationInvoiceStatusEnum::settled->value)
        ->and($organization->fresh()->isBillingSuspended())->toBeFalse();
    Http::assertNothingSent();
});

test('a simulated invoice never suspends the organisation, even if its settlement were to fail', function () {
    [$organization, $owner] = sobOrganization();
    $invoice = sobClosedInvoice($organization, true);
    $settlement = Transaction::factory()->create([
        'for_type' => OrganizationInvoice::class, 'for_id' => $invoice->id, 'organization_id' => $organization->id, 'user_id' => $owner->id,
        'reference' => SimulatedPayments::identifier('org_settlement_'), 'is_simulated' => true, 'status' => TransactionStatusEnum::failed->value,
    ]);

    UpdateOrganizationInvoiceStatusAction::new()->execute($settlement, TransactionStatusEnum::failed->value);

    expect($organization->fresh()->isBillingSuspended())->toBeFalse();
});

test('after the switch goes off, a due real invoice with only a simulated card fails and suspends billing -- never charged', function () {
    [$organization] = sobOrganization();
    sobCard($organization, true);
    $invoice = sobClosedInvoice($organization, false);

    SettleDueOrganizationInvoicesAction::new()->execute();

    $settlement = Transaction::query()->where('for_type', OrganizationInvoice::class)->sole();
    expect($invoice->fresh()->status)->toBe(OrganizationInvoiceStatusEnum::failed->value)
        ->and($settlement->is_simulated)->toBeFalse()
        ->and($settlement->status)->toBe(TransactionStatusEnum::failed->value)
        ->and($organization->fresh()->isBillingSuspended())->toBeTrue();
    Http::assertNothingSent();
});

test('a real settlement whose card was replaced by a simulated one before the job ran is recorded failed', function () {
    [$organization] = sobOrganization();
    $card = sobCard($organization, false);
    $invoice = sobClosedInvoice($organization, false);
    Bus::fake();
    $settlement = SettleOrganizationInvoiceAction::new()->execute($invoice);
    $card->update(['is_simulated' => true, 'authorization_code' => SimulatedPayments::identifier('AUTH_')]);

    (new ProcessOrganizationInvoiceSettlementJob($settlement->id))->handle();

    expect($settlement->fresh()->status)->toBe(TransactionStatusEnum::failed->value)
        ->and($settlement->statusHistories()->latest('id')->first()->message)->toBe('This organization has no payment instrument on file.')
        ->and($invoice->fresh()->status)->toBe(OrganizationInvoiceStatusEnum::failed->value);
    Http::assertNothingSent();
});

test('with the switch on, a due real invoice is left open, then settled once the switch is off', function () {
    [$organization] = sobOrganization();
    sobCard($organization, false);
    $invoice = sobClosedInvoice($organization, false);

    sobSwitch(true);
    SettleDueOrganizationInvoicesAction::new()->execute();

    expect($invoice->fresh()->status)->toBe(OrganizationInvoiceStatusEnum::open->value)
        ->and(Transaction::query()->count())->toBe(0);
    Http::assertNothingSent();

    sobSwitch(false);
    Http::fake(['*/transaction/charge_authorization' => Http::response([
        'status' => true, 'data' => ['status' => 'success', 'amount' => 6000, 'currency' => 'GHS', 'gateway_response' => 'Approved'],
    ], 200)]);
    SettleDueOrganizationInvoicesAction::new()->execute();

    expect($invoice->fresh()->status)->toBe(OrganizationInvoiceStatusEnum::settled->value)
        ->and(Transaction::query()->sole()->is_simulated)->toBeFalse();
    Http::assertSentCount(1);
});

// Settlement and pay-per-use charges are paid by the organisation, so they carry no revenue share (only a client's own
// payment does); the flag copy to the organisation's share is checked on one of those.
test('earnings copy the flag from their payment, and the organisation\'s revenue share from the earning', function (bool $simulated) {
    config(['payments.organization_revenue_share.enabled' => true]);
    $provider = Organization::factory()->create(['is_provider' => true, 'verified_at' => now()->subMonth()]);
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()]);
    $affiliation = OrganizationCounsellor::query()->create([
        'organization_id' => $provider->id, 'counsellor_id' => $counsellor->id,
        'status' => OrganizationCounsellorStatusEnum::active->value, 'source' => 'INVITED',
    ]);
    OrganizationCounsellorCompensation::factory()->create([
        'organization_counsellor_id' => $affiliation->id, 'type' => OrganizationCounsellorCompensationTypeEnum::free->value,
        'revenue_share_bps' => 2000, 'effective_from' => now()->subWeek(),
    ]);
    $client = User::factory()->adult()->create();
    $payment = Transaction::factory()->create([
        'for_type' => Therapy::class, 'for_id' => sobTherapy($client, $counsellor)->id, 'user_id' => $client->id,
        'amount' => 10000, 'currency' => 'GHS', 'status' => TransactionStatusEnum::success->value, 'is_simulated' => $simulated,
        'reference' => $simulated ? SimulatedPayments::identifier() : 'sob_'.Str::uuid(),
    ]);

    GenerateCounsellorEarningsAction::new()->execute($payment);

    $earning = CounsellorEarning::query()->where('transaction_id', $payment->id)->sole();
    expect($earning->is_simulated)->toBe($simulated)
        ->and(OrganizationEarning::query()->where('counsellor_earning_id', $earning->id)->sole()->is_simulated)->toBe($simulated);
})->with(['simulated' => true, 'real' => false]);

// --- Reconciliation ------------------------------------------------------------------------------------------------

// A paid pay-per-use charge of $amount for $organization, real or simulated.
function sobPaidCharge(Organization $organization, bool $simulated, int $amount): Transaction
{
    $member = sobMember($organization, OrganizationMemberBillingModeEnum::payPerUse);

    return Transaction::factory()->create([
        'for_type' => Therapy::class, 'for_id' => sobTherapy($member, sobCounsellor($organization))->id, 'user_id' => $member->id,
        'organization_id' => $organization->id, 'amount' => $amount, 'currency' => 'GHS', 'status' => TransactionStatusEnum::success->value,
        'is_simulated' => $simulated,
        'reference' => $simulated ? SimulatedPayments::identifier(ChargeOrganizationForModelAction::REFERENCE_PREFIX) : 'sob_'.Str::uuid(),
    ]);
}

function sobSettled(OrganizationInvoice $invoice): OrganizationInvoice
{
    $invoice->update(['status' => OrganizationInvoiceStatusEnum::settled->value, 'amount' => 6000]);

    return $invoice;
}

test('the reconciliation page lists and totals simulated records in their own section, never in the real one', function () {
    [$organization, $owner] = sobOrganization();
    $realCharge = sobPaidCharge($organization, false, 1000);
    $simulatedCharge = sobPaidCharge($organization, true, 777000);
    $realInvoice = sobSettled(sobClosedInvoice($organization, false));
    $simulatedInvoice = sobSettled(sobClosedInvoice($organization, true, 2));
    $this->actingAs($owner);

    $this->get(route('organizations.reconciliation', ['organizationId' => $organization->id]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('financedTransactions.data', fn ($rows) => collect($rows)->pluck('id')->all() === [$realCharge->id])
            ->where('retainerInvoices.data', fn ($rows) => collect($rows)->pluck('id')->all() === [$realInvoice->id])
            ->where('totals', [['currency' => 'GHS', 'payPerUse' => 1000, 'retainer' => 6000, 'refunded' => 0, 'net' => 7000]])
            ->where('simulatedRecords.financedTransactions.data', fn ($rows) => collect($rows)->pluck('id')->all() === [$simulatedCharge->id])
            ->where('simulatedRecords.financedTransactions.data.0.isSimulated', true)
            ->where('simulatedRecords.retainerInvoices.data', fn ($rows) => collect($rows)->pluck('id')->all() === [$simulatedInvoice->id])
            ->where('simulatedRecords.totals', [['currency' => 'GHS', 'payPerUse' => 777000, 'retainer' => 6000, 'refunded' => 0, 'net' => 783000]])
        );

    // Each section pages through its own rows (the simulated one with simulated=1).
    $route = ['organizationId' => $organization->id];
    expect(collect($this->getJson(route('organizations.reconciliation.transactions', $route))->json('data'))->pluck('id')->all())->toBe([$realCharge->id])
        ->and(collect($this->getJson(route('organizations.reconciliation.transactions', $route + ['simulated' => 1]))->json('data'))->pluck('id')->all())->toBe([$simulatedCharge->id])
        ->and(collect($this->getJson(route('organizations.reconciliation.invoices', $route + ['simulated' => 1]))->json('data'))->pluck('id')->all())->toBe([$simulatedInvoice->id]);
});

test('an organisation with no simulated records has no simulated section', function () {
    [$organization, $owner] = sobOrganization();
    sobPaidCharge($organization, false, 1000);

    $this->actingAs($owner)->get(route('organizations.reconciliation', ['organizationId' => $organization->id]))
        ->assertInertia(fn ($page) => $page->where('simulatedRecords', null));
});

test('each CSV has the real rows, then the simulated ones under their own label', function (string $section) {
    [$organization, $owner] = sobOrganization();
    sobPaidCharge($organization, false, 1000);
    sobPaidCharge($organization, true, 777000);
    sobSettled(sobClosedInvoice($organization, false));
    sobSettled(sobClosedInvoice($organization, true, 2));

    $body = $this->actingAs($owner)
        ->get(route('organizations.reconciliation.export', ['organizationId' => $organization->id, 'section' => $section]))
        ->assertOk()
        ->getContent();
    $rows = array_map(fn (string $line) => str_getcsv($line, ',', '"', ''), preg_split('/\r?\n/', trim(substr($body, 3))));
    $label = __('organizations.reconciliation.simulated.csv_section');
    $labelAt = collect($rows)->search(fn (array $row) => $row[0] === $label);

    expect($labelAt)->not->toBeFalse()
        // A blank row before the label; the real rows before that, the simulated after it.
        ->and(implode('', $rows[$labelAt - 1]))->toBe('');

    $real = implode("\n", array_map(fn ($row) => implode(',', $row), array_slice($rows, 0, $labelAt)));
    $simulated = implode("\n", array_map(fn ($row) => implode(',', $row), array_slice($rows, $labelAt + 1)));
    $simulatedAmount = $section === OrganizationReconciliationCsv::SECTION_CHARGES ? '7770.00' : '60.00';

    expect($simulated)->toContain($simulatedAmount);
    if ($section === OrganizationReconciliationCsv::SECTION_CHARGES) {
        expect($real)->toContain('10.00')->not->toContain('7770.00');
    }
})->with([OrganizationReconciliationCsv::SECTION_CHARGES, OrganizationReconciliationCsv::SECTION_INVOICES]);

test('a simulated invoice\'s PDF says it is a simulated invoice with nothing to pay', function () {
    [$organization, $owner] = sobOrganization();
    $invoice = sobSettled(sobClosedInvoice($organization, true));
    $data = null;
    View::composer('pdf.organization-invoice', function ($view) use (&$data) {
        $data = $view->getData();
    });

    $response = $this->actingAs($owner)
        ->get(route('organizations.reconciliation.invoice_pdf', ['organizationId' => $organization->id, 'invoiceId' => $invoice->id]))
        ->assertOk();

    expect($response->headers->get('Content-Disposition'))->toContain('-simulated.pdf');

    $html = view('pdf.organization-invoice', $data)->render();

    expect($html)->toContain(e(__('organizations.reconciliation.simulated.pdf_notice')))
        ->and($html)->toContain(e(__('organizations.reconciliation.simulated.nothing_to_pay')));
});
