<?php

use App\Actions\Transaction\ChargeOrganizationForModelAction;
use App\DTOs\TransactionDTO;
use App\Enums\OrganizationCounsellorCompensationBasisEnum;
use App\Enums\OrganizationCounsellorCompensationTypeEnum;
use App\Enums\OrganizationCounsellorStatusEnum;
use App\Enums\TherapyPaymentTypeEnum;
use App\Enums\TherapyPerPaymentEnum;
use App\Enums\TherapySessionTypeEnum;
use App\Enums\TherapyStatusEnum;
use App\Enums\TransactionStatusEnum;
use App\Exceptions\TransactionException;
use App\Models\Counsellor;
use App\Models\CounsellorEarning;
use App\Models\GroupTherapy;
use App\Models\Organization;
use App\Models\OrganizationCounsellor;
use App\Models\OrganizationCounsellorCompensation;
use App\Models\OrganizationPaymentInstrument;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

// TT-7.3b-b/SCRUM-233: the ONE shared mechanism TT-7.3b-c/-e will both call into. This test file
// pins down the "compute actual cost, charge the saved instrument, record a Transaction" contract
// directly (mirrors TT-7.6a/b's own pattern of unit-testing the shared action ahead of its callers).

function anOrgWithCounsellorAndInstrument(array $compensationOverrides = []): array
{
    $organization = Organization::factory()->create();
    OrganizationPaymentInstrument::factory()->create(['organization_id' => $organization->id]);

    $counsellorUser = User::factory()->create();
    $counsellor = Counsellor::factory()->create(['user_id' => $counsellorUser->id]);

    $affiliation = OrganizationCounsellor::factory()->create([
        'organization_id' => $organization->id,
        'counsellor_id' => $counsellor->id,
        'status' => OrganizationCounsellorStatusEnum::active->value,
    ]);

    OrganizationCounsellorCompensation::factory()->create(array_merge([
        'organization_counsellor_id' => $affiliation->id,
    ], $compensationOverrides));

    $member = User::factory()->create();

    $therapy = Therapy::factory()->create([
        'addedby_type' => User::class,
        'addedby_id' => $member->id,
        'counsellor_id' => $counsellor->id,
        'session_type' => TherapySessionTypeEnum::once->value,
        'status' => TherapyStatusEnum::in_session->value,
        'payment_type' => TherapyPaymentTypeEnum::paid->value,
        'payment_data' => ['per' => TherapyPerPaymentEnum::therapy->value, 'amount' => 100, 'currency' => 'GHS'],
    ]);

    return [$organization, $counsellor, $therapy, $member];
}

test('charges a FIXED compensation counsellor the fixed share plus a fee on the listed rate', function () {
    [$organization, , $therapy, $member] = anOrgWithCounsellorAndInstrument([
        'type' => OrganizationCounsellorCompensationTypeEnum::fixed->value,
        'amount' => 5000,
        'currency' => 'GHS',
    ]);
    config(['settings.platform_fee_percentage' => 10]);
    // Listed rate is GHS 100 (10000 minor units) -- fee = 10% of 10000 = 1000. Share = 5000 fixed.
    // Total = 6000.
    Http::fake(['*/transaction/charge_authorization' => Http::response([
        'status' => true,
        'data' => ['reference' => 'ref_fixed', 'status' => 'success', 'amount' => 6000, 'currency' => 'GHS', 'gateway_response' => 'Approved'],
    ], 200)]);

    $transaction = ChargeOrganizationForModelAction::new()->execute(TransactionDTO::new()->fromArray([
        'user' => $member,
        'for' => $therapy,
        'organization' => $organization,
    ]));

    expect($transaction->amount)->toBe(6000);
    expect($transaction->currency)->toBe('GHS');
    expect($transaction->organization_id)->toBe($organization->id);
    expect($transaction->user_id)->toBe($member->id);
    expect($transaction->for_type)->toBe(Therapy::class);
    expect($transaction->status)->toBe(TransactionStatusEnum::success->value);
});

test('a FREE compensation counsellor still charges the org the platform fee alone', function () {
    [$organization, , $therapy, $member] = anOrgWithCounsellorAndInstrument([
        'type' => OrganizationCounsellorCompensationTypeEnum::free->value,
    ]);
    config(['settings.platform_fee_percentage' => 10]);
    // Listed rate GHS 100 (10000 minor units) -- fee = 1000, share = 0. Total = 1000.
    Http::fake(['*/transaction/charge_authorization' => Http::response([
        'status' => true,
        'data' => ['reference' => 'ref_free', 'status' => 'success', 'amount' => 1000, 'currency' => 'GHS', 'gateway_response' => 'Approved'],
    ], 200)]);

    $transaction = ChargeOrganizationForModelAction::new()->execute(TransactionDTO::new()->fromArray([
        'user' => $member,
        'for' => $therapy,
        'organization' => $organization,
    ]));

    expect($transaction->amount)->toBe(1000);
});

test('a PERCENTAGE counsellorRate compensation charges a percentage of the listed rate plus the fee', function () {
    [$organization, , $therapy, $member] = anOrgWithCounsellorAndInstrument([
        'type' => OrganizationCounsellorCompensationTypeEnum::percentage->value,
        'basis' => OrganizationCounsellorCompensationBasisEnum::counsellorRate->value,
        'percentage' => 70,
    ]);
    config(['settings.platform_fee_percentage' => 10]);
    // Listed rate GHS 100 (10000 minor units) -- share = 70% = 7000, fee = 10% of 10000 = 1000.
    // Total = 8000.
    Http::fake(['*/transaction/charge_authorization' => Http::response([
        'status' => true,
        'data' => ['reference' => 'ref_pct', 'status' => 'success', 'amount' => 8000, 'currency' => 'GHS', 'gateway_response' => 'Approved'],
    ], 200)]);

    $transaction = ChargeOrganizationForModelAction::new()->execute(TransactionDTO::new()->fromArray([
        'user' => $member,
        'for' => $therapy,
        'organization' => $organization,
    ]));

    expect($transaction->amount)->toBe(8000);
});

// Architect finding: this is the one branch where "fee is on the listed rate, never the
// compensation basis" is least self-evident -- a negotiated rate can differ substantially from
// the counsellor's own listed price, so this pins down that the fee still uses the LISTED rate
// (GHS 100), not the negotiated one (GHS 300), even though the share itself uses the negotiated
// figure.
test('a PERCENTAGE negotiatedRate compensation charges the fee on the listed rate, not the negotiated rate', function () {
    [$organization, , $therapy, $member] = anOrgWithCounsellorAndInstrument([
        'type' => OrganizationCounsellorCompensationTypeEnum::percentage->value,
        'basis' => OrganizationCounsellorCompensationBasisEnum::negotiatedRate->value,
        'percentage' => 50,
        'negotiated_rate_amount' => 30000,
    ]);
    config(['settings.platform_fee_percentage' => 10]);
    // Share = 50% of the NEGOTIATED 30000 = 15000. Fee = 10% of the LISTED rate (GHS 100 =
    // 10000 minor units) = 1000, never 10% of the negotiated amount. Total = 16000.
    Http::fake(['*/transaction/charge_authorization' => Http::response([
        'status' => true,
        'data' => ['reference' => 'ref_negotiated', 'status' => 'success', 'amount' => 16000, 'currency' => 'GHS', 'gateway_response' => 'Approved'],
    ], 200)]);

    $transaction = ChargeOrganizationForModelAction::new()->execute(TransactionDTO::new()->fromArray([
        'user' => $member,
        'for' => $therapy,
        'organization' => $organization,
    ]));

    expect($transaction->amount)->toBe(16000);
});

test('a PER_SESSION-payable session resolves its counsellor and listed amount through its parent therapy', function () {
    [$organization, $counsellor, $therapy, $member] = anOrgWithCounsellorAndInstrument([
        'type' => OrganizationCounsellorCompensationTypeEnum::fixed->value,
        'amount' => 2000,
        'currency' => 'GHS',
    ]);
    $therapy->update(['payment_data' => ['per' => TherapyPerPaymentEnum::session->value, 'amount' => 50, 'currency' => 'GHS']]);
    // SCRUM-605: a PAID session (the factory's default is FREE, which has nothing to pay).
    $session = Session::factory()->create(['for_id' => $therapy->id, 'for_type' => Therapy::class, 'payment_type' => 'PAID']);
    config(['settings.platform_fee_percentage' => 10]);
    // Listed rate GHS 50 (5000 minor units) -- fee = 500, share = 2000 fixed. Total = 2500.
    Http::fake(['*/transaction/charge_authorization' => Http::response([
        'status' => true,
        'data' => ['reference' => 'ref_session', 'status' => 'success', 'amount' => 2500, 'currency' => 'GHS', 'gateway_response' => 'Approved'],
    ], 200)]);

    $transaction = ChargeOrganizationForModelAction::new()->execute(TransactionDTO::new()->fromArray([
        'user' => $member,
        'for' => $session,
        'organization' => $organization,
    ]));

    expect($transaction->amount)->toBe(2500);
    expect($transaction->for_type)->toBe(Session::class);
    expect($transaction->for_id)->toBe($session->id);
});

test('no organization throws', function () {
    [, , $therapy, $member] = anOrgWithCounsellorAndInstrument();

    ChargeOrganizationForModelAction::new()->execute(TransactionDTO::new()->fromArray([
        'user' => $member,
        'for' => $therapy,
    ]));
})->throws(TransactionException::class);

// SCRUM-420: groups are charged now (ChargeOrganizationForGroupTest) -- but never one nobody runs (SCRUM-595: told that
// payment opens once a counsellor has joined).
test('a group therapy with no active counsellor throws', function () {
    $organization = Organization::factory()->create();
    OrganizationPaymentInstrument::factory()->create(['organization_id' => $organization->id]);
    $groupTherapy = GroupTherapy::factory()->create([
        'addedby_type' => User::class,
        'addedby_id' => User::factory(),
    ]);

    ChargeOrganizationForModelAction::new()->execute(TransactionDTO::new()->fromArray([
        'user' => User::factory()->create(),
        'for' => $groupTherapy,
        'organization' => $organization,
    ]));
})->throws(TransactionException::class, 'Payment opens once a counsellor has joined this group.');

test('a session of a group therapy with no active counsellor throws', function () {
    $organization = Organization::factory()->create();
    OrganizationPaymentInstrument::factory()->create(['organization_id' => $organization->id]);
    $groupTherapy = GroupTherapy::factory()->create([
        'addedby_type' => User::class,
        'addedby_id' => User::factory(),
    ]);
    $session = Session::factory()->create(['for_id' => $groupTherapy->id, 'for_type' => GroupTherapy::class]);

    ChargeOrganizationForModelAction::new()->execute(TransactionDTO::new()->fromArray([
        'user' => User::factory()->create(),
        'for' => $session,
        'organization' => $organization,
    ]));
})->throws(TransactionException::class, 'Payment opens once a counsellor has joined this group.');

test('a therapy with no assigned counsellor throws', function () {
    $organization = Organization::factory()->create();
    OrganizationPaymentInstrument::factory()->create(['organization_id' => $organization->id]);
    $therapy = Therapy::factory()->create([
        'addedby_type' => User::class,
        'addedby_id' => User::factory(),
        'counsellor_id' => null,
    ]);

    ChargeOrganizationForModelAction::new()->execute(TransactionDTO::new()->fromArray([
        'user' => User::factory()->create(),
        'for' => $therapy,
        'organization' => $organization,
    ]));
})->throws(TransactionException::class);

test('a counsellor with no active compensation terms with the organization throws', function () {
    $organization = Organization::factory()->create();
    OrganizationPaymentInstrument::factory()->create(['organization_id' => $organization->id]);
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()]);
    $therapy = Therapy::factory()->create([
        'addedby_type' => User::class,
        'addedby_id' => User::factory(),
        'counsellor_id' => $counsellor->id,
        'payment_data' => ['per' => TherapyPerPaymentEnum::therapy->value, 'amount' => 100, 'currency' => 'GHS'],
    ]);

    ChargeOrganizationForModelAction::new()->execute(TransactionDTO::new()->fromArray([
        'user' => User::factory()->create(),
        'for' => $therapy,
        'organization' => $organization,
    ]));
})->throws(TransactionException::class);

// Security-engineer finding: a counsellor's affiliation with a DIFFERENT organization must never
// be treated as covering the one actually being billed.
test('a counsellor affiliated only with a different organization throws', function () {
    $billingOrganization = Organization::factory()->create();
    OrganizationPaymentInstrument::factory()->create(['organization_id' => $billingOrganization->id]);

    $otherOrganization = Organization::factory()->create();
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()]);
    $affiliation = OrganizationCounsellor::factory()->create([
        'organization_id' => $otherOrganization->id,
        'counsellor_id' => $counsellor->id,
        'status' => OrganizationCounsellorStatusEnum::active->value,
    ]);
    OrganizationCounsellorCompensation::factory()->create(['organization_counsellor_id' => $affiliation->id]);

    $therapy = Therapy::factory()->create([
        'addedby_type' => User::class,
        'addedby_id' => User::factory(),
        'counsellor_id' => $counsellor->id,
        'payment_data' => ['per' => TherapyPerPaymentEnum::therapy->value, 'amount' => 100, 'currency' => 'GHS'],
    ]);

    ChargeOrganizationForModelAction::new()->execute(TransactionDTO::new()->fromArray([
        'user' => User::factory()->create(),
        'for' => $therapy,
        'organization' => $billingOrganization,
    ]));
})->throws(TransactionException::class);

test('an organization with no payment instrument on file throws', function () {
    $organization = Organization::factory()->create();
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()]);
    $affiliation = OrganizationCounsellor::factory()->create([
        'organization_id' => $organization->id,
        'counsellor_id' => $counsellor->id,
        'status' => OrganizationCounsellorStatusEnum::active->value,
    ]);
    OrganizationCounsellorCompensation::factory()->create(['organization_counsellor_id' => $affiliation->id]);
    $therapy = Therapy::factory()->create([
        'addedby_type' => User::class,
        'addedby_id' => User::factory(),
        'counsellor_id' => $counsellor->id,
        'payment_data' => ['per' => TherapyPerPaymentEnum::therapy->value, 'amount' => 100, 'currency' => 'GHS'],
    ]);

    ChargeOrganizationForModelAction::new()->execute(TransactionDTO::new()->fromArray([
        'user' => User::factory()->create(),
        'for' => $therapy,
        'organization' => $organization,
    ]));
})->throws(TransactionException::class);

test('a failed Paystack charge_authorization call is surfaced as a clean TransactionException', function () {
    [$organization, , $therapy, $member] = anOrgWithCounsellorAndInstrument([
        'type' => OrganizationCounsellorCompensationTypeEnum::fixed->value,
        'amount' => 5000,
        'currency' => 'GHS',
    ]);
    Http::fake(['*/transaction/charge_authorization' => Http::response(['status' => false], 502)]);

    ChargeOrganizationForModelAction::new()->execute(TransactionDTO::new()->fromArray([
        'user' => $member,
        'for' => $therapy,
        'organization' => $organization,
    ]));
})->throws(TransactionException::class);

// SCRUM-243: the whole point of the fix -- a Transaction row now exists (as `pending`) even when
// the Paystack call itself fails, since it's created BEFORE that call, not after. Previously, a
// failure here left no record at all; now the row survives to be resolved by a later webhook, or
// investigated manually if one never arrives.
test('a Transaction row exists as pending even when the Paystack call itself fails, closing the ordering gap', function () {
    [$organization, , $therapy, $member] = anOrgWithCounsellorAndInstrument([
        'type' => OrganizationCounsellorCompensationTypeEnum::fixed->value,
        'amount' => 5000,
        'currency' => 'GHS',
    ]);
    config(['settings.platform_fee_percentage' => 10]);
    Http::fake(['*/transaction/charge_authorization' => Http::response(['status' => false], 502)]);

    try {
        ChargeOrganizationForModelAction::new()->execute(TransactionDTO::new()->fromArray([
            'user' => $member,
            'for' => $therapy,
            'organization' => $organization,
        ]));
    } catch (TransactionException) {
        //
    }

    $transaction = Transaction::query()->where('for_type', Therapy::class)->where('for_id', $therapy->id)->first();
    expect($transaction)->not->toBeNull();
    expect($transaction->status)->toBe(TransactionStatusEnum::pending->value);
    expect($transaction->amount)->toBe(6000);
    expect($transaction->organization_id)->toBe($organization->id);
});

// SCRUM-243: confirms the reference passed to Paystack is the same one persisted locally (a
// caller-generated reference, not one taken from Paystack's own response) -- required for
// Paystack's own idempotency-on-reference guarantee to actually apply to this local row.
test('the reference sent to Paystack matches the one persisted on the Transaction row', function () {
    [$organization, , $therapy, $member] = anOrgWithCounsellorAndInstrument([
        'type' => OrganizationCounsellorCompensationTypeEnum::fixed->value,
        'amount' => 5000,
        'currency' => 'GHS',
    ]);
    config(['settings.platform_fee_percentage' => 10]);
    Http::fake(['*/transaction/charge_authorization' => Http::response([
        'status' => true,
        'data' => ['reference' => 'paystack_generated_ref_should_be_ignored', 'status' => 'success', 'amount' => 6000, 'currency' => 'GHS', 'gateway_response' => 'Approved'],
    ], 200)]);

    $transaction = ChargeOrganizationForModelAction::new()->execute(TransactionDTO::new()->fromArray([
        'user' => $member,
        'for' => $therapy,
        'organization' => $organization,
    ]));

    expect($transaction->reference)->not->toBe('paystack_generated_ref_should_be_ignored');
    Http::assertSent(function ($request) use ($transaction) {
        return $request['reference'] === $transaction->reference;
    });
});

test('a declined charge records the transaction as failed, not success', function () {
    [$organization, , $therapy, $member] = anOrgWithCounsellorAndInstrument([
        'type' => OrganizationCounsellorCompensationTypeEnum::fixed->value,
        'amount' => 5000,
        'currency' => 'GHS',
    ]);
    Http::fake(['*/transaction/charge_authorization' => Http::response([
        'status' => true,
        'data' => ['reference' => 'ref_declined', 'status' => 'failed', 'gateway_response' => 'Declined'],
    ], 200)]);

    $transaction = ChargeOrganizationForModelAction::new()->execute(TransactionDTO::new()->fromArray([
        'user' => $member,
        'for' => $therapy,
        'organization' => $organization,
    ]));

    expect($transaction->status)->toBe(TransactionStatusEnum::failed->value);
});

// SCRUM-244: 'abandoned' means Paystack is waiting on a further interactive step (an OTP
// challenge, say) -- meaningful for the checkout-redirect flow, where a human can still complete
// it via a fresh link, but this is a server-to-server charge with no human present at all.
// Treated as a real failure, not left non-terminal forever.
test('an abandoned charge is treated as a real failure, not left non-terminal forever', function () {
    [$organization, , $therapy, $member] = anOrgWithCounsellorAndInstrument([
        'type' => OrganizationCounsellorCompensationTypeEnum::fixed->value,
        'amount' => 5000,
        'currency' => 'GHS',
    ]);
    Http::fake(['*/transaction/charge_authorization' => Http::response([
        'status' => true,
        'data' => ['reference' => 'ref_abandoned', 'status' => 'abandoned', 'gateway_response' => 'Abandoned'],
    ], 200)]);

    $transaction = ChargeOrganizationForModelAction::new()->execute(TransactionDTO::new()->fromArray([
        'user' => $member,
        'for' => $therapy,
        'organization' => $organization,
    ]));

    expect($transaction->status)->toBe(TransactionStatusEnum::failed->value);
});

// Paystack's real API returns several non-terminal statuses too (e.g. "processing", "queued") --
// mirrors VerifyPaystackTransactionAction's own handling of this same case: leave the transaction
// pending rather than collapsing an unrecognized status into a terminal one.
test('an unrecognized status leaves the transaction pending for a later webhook to resolve', function () {
    [$organization, , $therapy, $member] = anOrgWithCounsellorAndInstrument([
        'type' => OrganizationCounsellorCompensationTypeEnum::fixed->value,
        'amount' => 5000,
        'currency' => 'GHS',
    ]);
    Http::fake(['*/transaction/charge_authorization' => Http::response([
        'status' => true,
        'data' => ['reference' => 'ref_processing', 'status' => 'processing', 'gateway_response' => null],
    ], 200)]);

    $transaction = ChargeOrganizationForModelAction::new()->execute(TransactionDTO::new()->fromArray([
        'user' => $member,
        'for' => $therapy,
        'organization' => $organization,
    ]));

    expect($transaction->status)->toBe(TransactionStatusEnum::pending->value);
});

test('a mismatched reported amount on an otherwise-successful charge throws rather than silently recording success', function () {
    [$organization, , $therapy, $member] = anOrgWithCounsellorAndInstrument([
        'type' => OrganizationCounsellorCompensationTypeEnum::fixed->value,
        'amount' => 5000,
        'currency' => 'GHS',
    ]);
    config(['settings.platform_fee_percentage' => 10]);
    Http::fake(['*/transaction/charge_authorization' => Http::response([
        'status' => true,
        'data' => ['reference' => 'ref_mismatch', 'status' => 'success', 'amount' => 1, 'currency' => 'GHS', 'gateway_response' => 'Approved'],
    ], 200)]);

    ChargeOrganizationForModelAction::new()->execute(TransactionDTO::new()->fromArray([
        'user' => $member,
        'for' => $therapy,
        'organization' => $organization,
    ]));
})->throws(TransactionException::class);

// TT-7.3b-d/SCRUM-235: RecordTransactionStatusAction (called internally on success) now DOES
// generate a real counsellor earning for an org-financed transaction -- updated from this file's
// earlier "does not generate... that split is TT-7.3b-d's job" placeholder now that 'd' has
// shipped that split, proving TT-7.3b-b's own charge primitive and TT-7.3b-d's earnings logic
// agree on the same net/fee figures end to end.
test('generates a counsellor earning matching the charged amount once TT-7.3b-d exists', function () {
    [$organization, , $therapy, $member] = anOrgWithCounsellorAndInstrument([
        'type' => OrganizationCounsellorCompensationTypeEnum::fixed->value,
        'amount' => 5000,
        'currency' => 'GHS',
    ]);
    config(['settings.platform_fee_percentage' => 10]);
    Http::fake(['*/transaction/charge_authorization' => Http::response([
        'status' => true,
        'data' => ['reference' => 'ref_with_earning', 'status' => 'success', 'amount' => 6000, 'currency' => 'GHS', 'gateway_response' => 'Approved'],
    ], 200)]);

    ChargeOrganizationForModelAction::new()->execute(TransactionDTO::new()->fromArray([
        'user' => $member,
        'for' => $therapy,
        'organization' => $organization,
    ]));

    $this->assertDatabaseCount('counsellor_earnings', 1);
    $earning = CounsellorEarning::first();
    expect($earning->net_amount)->toBe(5000);
    expect($earning->fee_amount)->toBe(1000);
});

// Security-engineer finding: real money moves synchronously here (unlike the checkout-redirect
// flow), so a lock keyed on the exact subject being charged must close the window where two
// near-simultaneous calls could both pass a caller's own duplicate-charge check and charge the
// org's card twice for one engagement.
test('a second concurrent charge attempt for the same engagement is rejected while the first is in flight', function () {
    [$organization, , $therapy, $member] = anOrgWithCounsellorAndInstrument([
        'type' => OrganizationCounsellorCompensationTypeEnum::fixed->value,
        'amount' => 5000,
        'currency' => 'GHS',
    ]);

    $lock = Cache::lock('charge-organization-for:'.Therapy::class.':'.$therapy->id, 30);
    expect($lock->get())->toBeTrue();

    try {
        ChargeOrganizationForModelAction::new()->execute(TransactionDTO::new()->fromArray([
            'user' => $member,
            'for' => $therapy,
            'organization' => $organization,
        ]));
    } finally {
        $lock->release();
    }
})->throws(TransactionException::class, 'This is already being charged. Please wait a moment before trying again.');

test('a duplicate-charge check inside the lock rejects an engagement already successfully paid for', function () {
    [$organization, , $therapy, $member] = anOrgWithCounsellorAndInstrument([
        'type' => OrganizationCounsellorCompensationTypeEnum::fixed->value,
        'amount' => 5000,
        'currency' => 'GHS',
    ]);
    Transaction::factory()->create([
        'for_type' => Therapy::class,
        'for_id' => $therapy->id,
        'status' => TransactionStatusEnum::success->value,
    ]);

    ChargeOrganizationForModelAction::new()->execute(TransactionDTO::new()->fromArray([
        'user' => $member,
        'for' => $therapy,
        'organization' => $organization,
    ]));
})->throws(TransactionException::class, 'This has already been paid for.');

// SCRUM-535 (security S-M1): whether the member was anonymous in the therapy is kept on the charge, as it was then.
test('the charge snapshots whether the member was anonymous in the therapy', function (bool $anonymous) {
    [$organization, , $therapy, $member] = anOrgWithCounsellorAndInstrument(['type' => OrganizationCounsellorCompensationTypeEnum::free->value]);
    $therapy->forceFill(['anonymous' => $anonymous])->save();
    Http::fake(['*/transaction/charge_authorization' => Http::response([
        'status' => true,
        'data' => ['reference' => 'ref_snapshot', 'status' => 'success', 'amount' => 1000, 'currency' => 'GHS', 'gateway_response' => 'Approved'],
    ], 200)]);

    $transaction = ChargeOrganizationForModelAction::new()->execute(TransactionDTO::new()->fromArray([
        'user' => $member, 'for' => $therapy, 'organization' => $organization,
    ]));

    expect($transaction->fresh()->member_anonymous)->toBe($anonymous);
})->with([true, false]);
