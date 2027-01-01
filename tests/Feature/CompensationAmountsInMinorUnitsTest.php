<?php

use App\Actions\Organization\ComputeOrganizationChargeBreakdownAction;
use App\Actions\Transaction\GenerateCounsellorEarningsAction;
use App\Actions\Transaction\ResolvePlatformFeePolicyAction;
use App\DTOs\RequestResponseDTO;
use App\Enums\OrganizationAdminRoleEnum;
use App\Enums\OrganizationCounsellorCompensationBasisEnum;
use App\Enums\OrganizationCounsellorStatusEnum;
use App\Enums\RequestStatusEnum;
use App\Enums\RequestTypeEnum;
use App\Enums\TherapyPaymentTypeEnum;
use App\Enums\TransactionStatusEnum;
use App\Http\Resources\OrganizationCounsellorCompensationResource;
use App\Models\Counsellor;
use App\Models\Organization;
use App\Models\OrganizationCounsellor;
use App\Models\Request;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use App\Notifications\OrganizationCounsellorCompensationChangeAcceptedNotification;
use App\Notifications\OrganizationCounsellorCompensationChangeProposedNotification;
use App\Services\RequestService;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

// SCRUM-607: compensation terms are typed in major units (the organisation types "500" for GHS 500), saved in minor
// units like every other money column, and used as such by the charge breakdown and counsellor earnings -- they were
// saved as typed and read as pesewas, so the counsellor was paid a hundredth of what was agreed.

/** @return array{0: OrganizationCounsellor, 1: Organization, 2: User, 3: Counsellor, 4: User} */
function cmuAffiliation(): array
{
    $organization = Organization::factory()->create(['is_provider' => true, 'verified_at' => now()]);
    $owner = User::factory()->adult()->create();
    $organization->admins()->attach($owner->id, ['role' => OrganizationAdminRoleEnum::owner->value]);
    $counsellorUser = User::factory()->adult()->create();
    $counsellor = Counsellor::factory()->create(['user_id' => $counsellorUser->id]);

    $affiliation = OrganizationCounsellor::factory()->create([
        'organization_id' => $organization->id,
        'counsellor_id' => $counsellor->id,
        'status' => OrganizationCounsellorStatusEnum::active->value,
    ]);

    return [$affiliation, $organization, $owner, $counsellor, $counsellorUser];
}

function cmuPropose(User $owner, OrganizationCounsellor $affiliation, array $terms)
{
    return test()->actingAs($owner)->postJson(
        route('organization_counsellors.compensations.store', ['organizationCounsellorId' => $affiliation->id]),
        $terms,
    );
}

function cmuAccept(User $counsellorUser, OrganizationCounsellor $affiliation): void
{
    $request = Request::query()
        ->where('type', RequestTypeEnum::organizationCounsellorCompensationChange->value)
        ->where('for_id', $affiliation->id)
        ->latest('id')
        ->firstOrFail();

    RequestService::new()->respondToRequest(RequestResponseDTO::new()->fromArray([
        'user' => $counsellorUser,
        'request' => $request,
        'response' => 'accepted',
    ]));
}

test('fixed terms typed as "500" are saved as 50000, billed and earned as GHS 500, and shown as GHS 500.00', function () {
    Notification::fake();
    config(['settings.platform_fee_percentage' => 10]);
    [$affiliation, $organization, $owner, $counsellor, $counsellorUser] = cmuAffiliation();

    cmuPropose($owner, $affiliation, ['type' => 'FIXED', 'amount' => '500', 'currency' => 'GHS'])->assertOk();

    $proposal = Request::query()->where('for_id', $affiliation->id)->sole();
    expect($proposal->data['amount'])->toBe(50000);

    // The email shows what was typed.
    Notification::assertSentTo($counsellor, OrganizationCounsellorCompensationChangeProposedNotification::class, function ($notification) use ($counsellor) {
        return collect($notification->toMail($counsellor)->introLines)->contains('Proposed terms: GHS 500.00.');
    });

    cmuAccept($counsellorUser, $affiliation);

    $terms = $affiliation->refresh()->latestCompensation;
    expect($terms->amount)->toBe(50000);

    Notification::assertSentTo($owner, OrganizationCounsellorCompensationChangeAcceptedNotification::class, function ($notification) use ($owner) {
        return collect($notification->toMail($owner)->introLines)->contains('Accepted terms: GHS 500.00.');
    });

    // The page gets minor units (formatMoney / formatMoneyOrDash show 50000 GHS as "GHS 500.00" -- tests/js).
    expect((new OrganizationCounsellorCompensationResource($terms))->resolve()['amount'])->toBe(50000)
        ->and(Money::format($terms->amount, $terms->currency))->toBe('GHS 500.00');

    // The organisation's bill for a GHS 100 session: the counsellor's GHS 500, plus the fee on the price.
    $breakdown = ComputeOrganizationChargeBreakdownAction::new()->execute(
        collect([$counsellor]), fn () => $terms, 10000, [0, 1], ResolvePlatformFeePolicyAction::new()->execute(now()),
    );
    expect($breakdown['lines'][0]['net'])->toBe(50000)
        ->and($breakdown['lines'][0]['fee'])->toBe(1000);

    // The counsellor's earning from the organisation's charge is GHS 500 too.
    $therapy = Therapy::factory()->create([
        'addedby_type' => User::class,
        'addedby_id' => User::factory()->adult(),
        'counsellor_id' => $counsellor->id,
        'payment_type' => TherapyPaymentTypeEnum::paid->value,
        'payment_data' => ['per' => 'PER_THERAPY', 'amount' => 100, 'currency' => 'GHS'],
    ]);
    $transaction = Transaction::factory()->create([
        'status' => TransactionStatusEnum::success->value,
        'for_type' => Therapy::class,
        'for_id' => $therapy->id,
        'organization_id' => $organization->id,
        'amount' => 51000,
        'currency' => 'GHS',
    ]);

    GenerateCounsellorEarningsAction::new()->execute($transaction);

    $earning = $transaction->earnings()->sole();
    expect($earning->net_amount)->toBe(50000)
        ->and($earning->fee_amount)->toBe(1000);
});

test('a negotiated rate typed as "1,000" is saved as 100000 and a 10% share of it is GHS 100', function () {
    Notification::fake();
    config(['settings.platform_fee_percentage' => 10]);
    [$affiliation, , $owner, $counsellor, $counsellorUser] = cmuAffiliation();

    cmuPropose($owner, $affiliation, [
        'type' => 'PERCENTAGE',
        'percentage' => 10,
        'basis' => OrganizationCounsellorCompensationBasisEnum::negotiatedRate->value,
        'negotiatedRateAmount' => '1,000',
    ])->assertOk();

    expect(Request::query()->where('for_id', $affiliation->id)->sole()->data['negotiatedRateAmount'])->toBe(100000);

    cmuAccept($counsellorUser, $affiliation);

    $terms = $affiliation->refresh()->latestCompensation;
    expect($terms->negotiated_rate_amount)->toBe(100000);

    $breakdown = ComputeOrganizationChargeBreakdownAction::new()->execute(
        collect([$counsellor]), fn () => $terms, 20000, [0, 1], ResolvePlatformFeePolicyAction::new()->execute(now()),
    );
    expect($breakdown['lines'][0]['net'])->toBe(10000);
});

test('an amount with pesewas is kept to the pesewa', function () {
    Notification::fake();
    [$affiliation, , $owner] = cmuAffiliation();

    cmuPropose($owner, $affiliation, ['type' => 'FIXED', 'amount' => '1,500.50', 'currency' => 'GHS'])->assertOk();

    expect(Request::query()->where('for_id', $affiliation->id)->sole()->data['amount'])->toBe(150050);
});

test('a counter-offer is typed and saved the same way', function () {
    Notification::fake();
    [$affiliation, , $owner, , $counsellorUser] = cmuAffiliation();
    cmuPropose($owner, $affiliation, ['type' => 'FIXED', 'amount' => '500', 'currency' => 'GHS'])->assertOk();
    $proposal = Request::query()->where('for_id', $affiliation->id)->sole();

    $this->actingAs($counsellorUser)
        ->postJson(route('requests.compensation_counter_offer', ['requestId' => $proposal->id]), ['type' => 'FIXED', 'amount' => '650', 'currency' => 'GHS'])
        ->assertOk();

    $counter = Request::query()->where('for_id', $affiliation->id)->where('status', RequestStatusEnum::pending->value)->sole();
    expect($counter->data['amount'])->toBe(65000);
});

test('an amount that is not above 0, has more than two decimals, or is above the ceiling is refused', function (mixed $amount, string $message) {
    Notification::fake();
    config(['limits.max_price_major' => 1000000]);
    [$affiliation, , $owner] = cmuAffiliation();

    cmuPropose($owner, $affiliation, ['type' => 'FIXED', 'amount' => $amount, 'currency' => 'GHS'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['amount' => $message]);

    cmuPropose($owner, $affiliation, [
        'type' => 'PERCENTAGE', 'percentage' => 10, 'basis' => 'NEGOTIATED_RATE', 'negotiatedRateAmount' => $amount,
    ])->assertUnprocessable()->assertJsonValidationErrors(['negotiatedRateAmount' => $message]);

    expect(Request::query()->where('for_id', $affiliation->id)->exists())->toBeFalse();
})->with([
    'negative' => [-5, 'Enter an amount above 0.'],
    'zero' => [0, 'Enter an amount above 0.'],
    'too many decimals' => ['10.555', 'Use at most two decimal places.'],
    'above the ceiling' => [1000001, 'Enter an amount of 1,000,000 or less.'],
]);

test('an amount at the ceiling is accepted', function () {
    Notification::fake();
    config(['limits.max_price_major' => 1000000]);
    [$affiliation, , $owner] = cmuAffiliation();

    cmuPropose($owner, $affiliation, ['type' => 'FIXED', 'amount' => '1,000,000', 'currency' => 'GHS'])->assertOk();

    expect(Request::query()->where('for_id', $affiliation->id)->sole()->data['amount'])->toBe(100000000);
});

test('the migration converts saved fixed amounts and negotiated rates, and their negotiations, to minor units and back', function () {
    [$affiliation] = cmuAffiliation();
    $fixed = $affiliation->compensations()->create(['type' => 'FIXED', 'amount' => 500, 'currency' => 'GHS', 'effective_from' => now()]);
    $negotiated = $affiliation->compensations()->create(['type' => 'PERCENTAGE', 'percentage' => 10, 'basis' => 'NEGOTIATED_RATE', 'negotiated_rate_amount' => 1000, 'effective_from' => now()]);
    $ofRate = $affiliation->compensations()->create(['type' => 'PERCENTAGE', 'percentage' => 10, 'basis' => 'COUNSELLOR_RATE', 'effective_from' => now()]);
    $free = $affiliation->compensations()->create(['type' => 'FREE', 'effective_from' => now()]);

    $negotiation = fn (array $data) => DB::table('requests')->insertGetId([
        'type' => RequestTypeEnum::organizationCounsellorCompensationChange->value,
        'status' => RequestStatusEnum::pending->value,
        'data' => json_encode($data),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $fixedRequest = $negotiation(['type' => 'FIXED', 'amount' => 2500, 'currency' => 'USD', 'negotiatedRateAmount' => null, 'proposedById' => 7]);
    $negotiatedRequest = $negotiation(['type' => 'PERCENTAGE', 'percentage' => 20, 'basis' => 'NEGOTIATED_RATE', 'negotiatedRateAmount' => 300, 'amount' => null]);
    $fixedWithStrayRate = $negotiation(['type' => 'FIXED', 'amount' => 100, 'negotiatedRateAmount' => 999]);
    $otherRequest = DB::table('requests')->insertGetId([
        'type' => RequestTypeEnum::refund->value, 'status' => 'PENDING', 'data' => json_encode(['type' => 'FIXED', 'amount' => 40]),
        'created_at' => now(), 'updated_at' => now(),
    ]);

    $migration = require database_path('migrations/2027_01_06_000001_convert_compensation_amounts_to_minor_units.php');
    $migration->up();

    $data = fn (int $id) => json_decode(DB::table('requests')->where('id', $id)->value('data'), true);

    expect($fixed->refresh()->amount)->toBe(50000)
        ->and($negotiated->refresh()->negotiated_rate_amount)->toBe(100000)
        ->and($ofRate->refresh()->amount)->toBeNull()
        ->and($ofRate->negotiated_rate_amount)->toBeNull()
        ->and($free->refresh()->amount)->toBeNull()
        ->and($data($fixedRequest))->toMatchArray(['amount' => 250000, 'currency' => 'USD', 'negotiatedRateAmount' => null, 'proposedById' => 7])
        ->and($data($negotiatedRequest))->toMatchArray(['negotiatedRateAmount' => 30000, 'amount' => null])
        ->and($data($fixedWithStrayRate))->toMatchArray(['amount' => 10000, 'negotiatedRateAmount' => 999])
        ->and($data($otherRequest)['amount'])->toBe(40);

    $migration->down();

    expect($fixed->refresh()->amount)->toBe(500)
        ->and($negotiated->refresh()->negotiated_rate_amount)->toBe(1000)
        ->and($data($fixedRequest)['amount'])->toBe(2500)
        ->and($data($negotiatedRequest)['negotiatedRateAmount'])->toBe(300)
        ->and($data($otherRequest)['amount'])->toBe(40);
});

test('the migration refuses, naming the rows and changing nothing, when an amount is too large to convert', function () {
    [$affiliation] = cmuAffiliation();
    $tooLarge = intdiv(PHP_INT_MAX, 100) + 1;
    $fixed = $affiliation->compensations()->create(['type' => 'FIXED', 'amount' => 500, 'currency' => 'GHS', 'effective_from' => now()]);
    $huge = $affiliation->compensations()->create(['type' => 'FIXED', 'amount' => $tooLarge, 'currency' => 'GHS', 'effective_from' => now()]);
    $hugeRequest = DB::table('requests')->insertGetId([
        'type' => RequestTypeEnum::organizationCounsellorCompensationChange->value,
        'status' => RequestStatusEnum::pending->value,
        'data' => json_encode(['type' => 'PERCENTAGE', 'percentage' => 10, 'basis' => 'NEGOTIATED_RATE', 'negotiatedRateAmount' => $tooLarge]),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $migration = require database_path('migrations/2027_01_06_000001_convert_compensation_amounts_to_minor_units.php');

    expect(fn () => $migration->up())->toThrow(RuntimeException::class, "organization_counsellor_compensations ids [{$huge->id}], requests ids [{$hugeRequest}]");
    expect($fixed->refresh()->amount)->toBe(500)
        ->and($huge->refresh()->amount)->toBe($tooLarge)
        ->and(json_decode(DB::table('requests')->where('id', $hugeRequest)->value('data'), true)['negotiatedRateAmount'])->toBe($tooLarge);
});
