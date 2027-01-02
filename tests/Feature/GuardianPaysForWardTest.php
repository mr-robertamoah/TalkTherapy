<?php

use App\Actions\GroupTherapy\GetGroupTherapyPaymentRosterAction;
use App\Actions\Organization\RecordOrganizationInvoiceLineForSessionAction;
use App\Actions\Transaction\AlertStuckRefundsAction;
use App\Actions\Transaction\ChargeOrganizationForModelAction;
use App\Actions\Transaction\EnsureCanPayForModelAction;
use App\Actions\Transaction\EnsureOrganizationCanPayForModelAction;
use App\Actions\Transaction\EnsureStrictPaymentGateSatisfiedAction;
use App\Actions\Transaction\RecordTransactionStatusAction;
use App\Actions\User\ExportYourDataAction;
use App\DTOs\TransactionDTO;
use App\Enums\CounsellorGroupTherapyStateEnum;
use App\Enums\OrganizationCounsellorCompensationTypeEnum;
use App\Enums\OrganizationCounsellorStatusEnum;
use App\Enums\OrganizationMemberBillingModeEnum;
use App\Enums\TransactionStatusEnum;
use App\Enums\TransactionStatusSourceEnum;
use App\Exceptions\PaymentRequiredException;
use App\Exceptions\TransactionException;
use App\Http\Resources\GroupTherapyResource;
use App\Http\Resources\SessionResource;
use App\Http\Resources\TherapyResource;
use App\Models\Administrator;
use App\Models\Counsellor;
use App\Models\CounsellorEarning;
use App\Models\GroupTherapy;
use App\Models\Guardianship;
use App\Models\Organization;
use App\Models\OrganizationCounsellor;
use App\Models\OrganizationCounsellorCompensation;
use App\Models\OrganizationEarning;
use App\Models\OrganizationInvoiceLine;
use App\Models\OrganizationMember;
use App\Models\OrganizationMemberBillingConfig;
use App\Models\PaymentAccessGrant;
use App\Models\Refund;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use App\Support\PaymentSubjectLabel;
use App\Support\TherapyPrice;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

// SCRUM-620 (SCRUM-593 M2): a guardian that counts pays for their minor ward's 1:1 therapy, session or group place, at
// the same price and with the same result for the ward as the ward paying -- and nothing for the guardian. The ward can
// still pay for themselves. EnsureCanPayForModelAction is the one gate; TransactionController takes the ward only from
// `wardId`. Helpers are file-local and gpw-prefixed (--parallel).

beforeEach(function () {
    Notification::fake();
    config(['services.paystack.secret_key' => 'gpw_secret', 'services.paystack.public_key' => 'pk_test_gpw', 'payments.simulated' => true]);
});

function gpwWard(): User
{
    return User::factory()->create(['dob' => now()->subYears(14)->toDateString()]);
}

function gpwGuardianOf(User $ward): User
{
    $guardian = User::factory()->adult()->create();
    Guardianship::query()->create(['guardian_id' => $guardian->id, 'ward_id' => $ward->id]);

    return $guardian;
}

// A counsellor with a provider organisation taking a 20% revenue share of their earnings.
function gpwCounsellor(): Counsellor
{
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
    $provider = Organization::factory()->create(['is_provider' => true, 'is_consumer' => false, 'verified_at' => now()->subMonth()]);
    OrganizationCounsellorCompensation::factory()->create([
        'organization_counsellor_id' => OrganizationCounsellor::query()->create([
            'organization_id' => $provider->id, 'counsellor_id' => $counsellor->id, 'status' => 'ACTIVE', 'source' => 'INVITED',
        ])->id,
        'type' => OrganizationCounsellorCompensationTypeEnum::free->value,
        'revenue_share_bps' => 2000,
        'effective_from' => now()->subWeek(),
    ]);

    return $counsellor;
}

function gpwTherapy(User $client, string $per = 'PER_THERAPY', ?Counsellor $counsellor = null): Therapy
{
    return Therapy::factory()->create([
        'addedby_type' => User::class, 'addedby_id' => $client->id, 'counsellor_id' => ($counsellor ?? gpwCounsellor())->id,
        'public' => false, 'payment_type' => 'PAID', 'session_type' => 'PERIODIC', 'status' => 'IN_SESSION', 'max_sessions' => 5,
        'payment_data' => ['per' => $per, 'amount' => 150, 'currency' => 'GHS', 'inPersonAmount' => 0, 'strictPaymentGate' => true],
    ]);
}

function gpwSession(Therapy $therapy): Session
{
    return Session::factory()->create([
        'for_type' => Therapy::class, 'for_id' => $therapy->id, 'addedby_type' => User::class, 'addedby_id' => $therapy->addedby_id,
        'payment_type' => 'PAID', 'type' => 'ONLINE',
    ]);
}

function gpwGroup(User ...$members): GroupTherapy
{
    $counsellor = gpwCounsellor();
    $group = GroupTherapy::factory()->create([
        'addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id, 'public' => true, 'payment_type' => 'PAID',
        'payment_data' => ['per' => 'PER_THERAPY', 'amount' => 100, 'currency' => 'GHS', 'shareEqually' => true, 'strictPaymentGate' => true],
    ]);
    $group->counsellors()->attach($counsellor->id, ['state' => CounsellorGroupTherapyStateEnum::active->value, 'role' => 'NORMAL']);
    foreach ($members as $member) {
        $group->users()->attach($member->id, ['anonymous' => false]);
    }

    return $group;
}

// [what is paid for (the payable), the therapy or group it belongs to, the route, its parameters] for $ward's place.
function gpwPlace(string $kind, User $ward): array
{
    if ($kind === 'group') {
        $group = gpwGroup($ward);

        return [$group, $group, 'transactions.initiate.group_therapy', ['groupTherapyId' => $group->id]];
    }

    if ($kind === 'session') {
        $therapy = gpwTherapy($ward, 'PER_SESSION');
        $session = gpwSession($therapy);

        return [$session, $therapy, 'transactions.initiate.session', ['sessionId' => $session->id]];
    }

    $therapy = gpwTherapy($ward);

    return [$therapy, $therapy, 'transactions.initiate.therapy', ['therapyId' => $therapy->id]];
}

// A simulated checkout through the real route, followed to its callback as the browser would. Returns the transaction
// and where the callback sent the payer.
function gpwCheckout(User $payer, string $route, array $parameters, ?User $ward = null): array
{
    $authorizationUrl = test()->actingAs($payer)->postJson(route($route, $parameters), $ward ? ['wardId' => $ward->id] : [])
        ->assertOk()
        ->json('authorizationUrl');

    $landing = test()->actingAs($payer)->get($authorizationUrl)->assertRedirect()->assertSessionHasNoErrors()->headers->get('Location');

    return [Transaction::query()->where('payer_id', $payer->id)->latest('id')->firstOrFail(), $landing];
}

// What a success left, without ids: the earnings and the organisation's revenue share from them.
function gpwMoneyOf(Transaction $transaction): array
{
    return [
        'earnings' => CounsellorEarning::query()->where('transaction_id', $transaction->id)->orderBy('id')->get()
            ->map(fn (CounsellorEarning $earning) => $earning->only(['gross_amount', 'fee_amount', 'organization_share_amount', 'net_amount', 'currency', 'status', 'is_simulated']))
            ->all(),
        'organisationShares' => OrganizationEarning::query()->where('transaction_id', $transaction->id)->orderBy('id')->get()
            ->map(fn (OrganizationEarning $share) => [(int) $share->amount, (int) $share->share_bps, $share->currency, (bool) $share->is_simulated])
            ->all(),
    ];
}

function gpwDto(User $payer, Therapy|GroupTherapy|Session $for, ?User $ward, array $extra = []): TransactionDTO
{
    return TransactionDTO::new()->fromArray(['user' => $payer, 'for' => $for, 'beneficiary' => $ward, ...$extra]);
}

function gpwRetainerFor(User $ward, Therapy $therapy): Organization
{
    $organization = Organization::factory()->create(['is_consumer' => true, 'verified_at' => now()]);
    $affiliation = OrganizationCounsellor::factory()->create([
        'organization_id' => $organization->id, 'counsellor_id' => $therapy->counsellor_id, 'status' => OrganizationCounsellorStatusEnum::active->value,
    ]);
    OrganizationCounsellorCompensation::factory()->create(['organization_counsellor_id' => $affiliation->id]);
    $member = OrganizationMember::factory()->create(['organization_id' => $organization->id, 'user_id' => $ward->id]);
    OrganizationMemberBillingConfig::factory()->create(['organization_member_id' => $member->id, 'mode' => OrganizationMemberBillingModeEnum::retainer->value]);

    return $organization;
}

function gpwRows(string $url, User $viewer): array
{
    return test()->actingAs($viewer)->get($url)->assertOk()->viewData('page')['props']['payments']['data'];
}

function gpwExport(User $user): array
{
    return json_decode(implode('', iterator_to_array(ExportYourDataAction::new()->execute($user->fresh()), false)), true);
}

// --- parity: the ward gets the same as if they had paid; the guardian nothing -------------------------------------------

test('a guardian paying gives the ward exactly what paying themselves would, and the guardian nothing', function (string $kind) {
    config(['settings.platform_fee_percentage' => 10, 'payments.organization_revenue_share.enabled' => true]);
    Http::fake();

    // The ward pays for their own place...
    $selfPayer = gpwWard();
    gpwGuardianOf($selfPayer);
    [$ownFor, $ownOwner, $ownRoute, $ownParameters] = gpwPlace($kind, $selfPayer);
    [$own, $ownLanding] = gpwCheckout($selfPayer, $ownRoute, $ownParameters);

    // ...and, for an identical place, another ward's guardian pays.
    $ward = gpwWard();
    $guardian = gpwGuardianOf($ward);
    [$for, $owner, $route, $parameters] = gpwPlace($kind, $ward);

    expect(fn () => EnsureStrictPaymentGateSatisfiedAction::new()->execute($owner, $ward, $for instanceof Session ? $for : null))->toThrow(PaymentRequiredException::class);

    [$paid, $landing] = gpwCheckout($guardian, $route, $parameters, $ward);

    Http::assertNothingSent();
    expect($paid->only(['user_id', 'payer_id', 'status', 'amount', 'currency', 'is_simulated', 'for_type']))
        ->toBe(['user_id' => $ward->id, 'payer_id' => $guardian->id, ...$own->fresh()->only(['status', 'amount', 'currency', 'is_simulated', 'for_type'])])
        ->and($paid->status)->toBe(TransactionStatusEnum::success->value)
        ->and(gpwMoneyOf($paid))->toBe(gpwMoneyOf($own))
        ->and(gpwMoneyOf($paid)['earnings'])->not->toBeEmpty()
        ->and(gpwMoneyOf($paid)['organisationShares'])->not->toBeEmpty()
        // The ward's callback lands on their therapy; the guardian's on the Guardian Hub.
        ->and($landing)->toBe(route('guardian.wards'))
        ->and($ownLanding)->not->toBe(route('guardian.wards'));

    // The strict gate opens for both wards the same way -- each gets their own access grant; the guardian gets none.
    EnsureStrictPaymentGateSatisfiedAction::new()->execute($ownOwner, $selfPayer, $ownFor instanceof Session ? $ownFor : null);
    EnsureStrictPaymentGateSatisfiedAction::new()->execute($owner, $ward, $for instanceof Session ? $for : null);

    expect(PaymentAccessGrant::query()->where('user_id', $ward->id)->where('transaction_id', $paid->id)->exists())->toBeTrue()
        ->and(PaymentAccessGrant::query()->where('user_id', $selfPayer->id)->where('transaction_id', $own->id)->exists())->toBeTrue()
        ->and(PaymentAccessGrant::query()->where('user_id', $guardian->id)->exists())->toBeFalse()
        ->and($owner->isParticipant($guardian))->toBeFalse();
})->with([
    'a 1:1 therapy paid per therapy' => ['therapy'],
    'a session of a 1:1 therapy paid per session' => ['session'],
    'a group place' => ['group'],
]);

test('a second success for a place a guardian already paid is refused and refunded, whoever it came from', function () {
    $ward = gpwWard();
    $guardian = gpwGuardianOf($ward);
    $therapy = gpwTherapy($ward);
    Http::fake();

    [$paid] = gpwCheckout($guardian, 'transactions.initiate.therapy', ['therapyId' => $therapy->id], $ward);

    // The ward can't start another once it is paid.
    $this->actingAs($ward)->postJson(route('transactions.initiate.therapy', ['therapyId' => $therapy->id]))->assertStatus(422);
    expect($paid->fresh()->status)->toBe(TransactionStatusEnum::success->value);
});

test('the ward\'s own checkout completing after their guardian\'s payment is refused as already paid and refunded to the ward', function () {
    Bus::fake();
    config(['payments.simulated' => false]);
    $ward = gpwWard();
    $guardian = gpwGuardianOf($ward);
    $therapy = gpwTherapy($ward);
    $pending = fn (User $payer) => Transaction::factory()->create([
        'for_type' => Therapy::class, 'for_id' => $therapy->id, 'user_id' => $ward->id, 'payer_id' => $payer->id,
        'status' => TransactionStatusEnum::pending->value, 'amount' => 15000, 'currency' => 'GHS',
    ]);
    // Both checkouts open at once (the race the 409 can't close: both started before either was recorded).
    $guardians = $pending($guardian);
    $wards = $pending($ward);
    $succeed = fn (Transaction $transaction) => RecordTransactionStatusAction::new()->execute($transaction, TransactionStatusEnum::success->value, TransactionStatusSourceEnum::webhook->value);

    expect($succeed($guardians)->status)->toBe(TransactionStatusEnum::success->value)
        ->and($succeed($wards)->status)->toBe(TransactionStatusEnum::alreadyPaid->value)
        ->and(CounsellorEarning::query()->where('transaction_id', $wards->id)->exists())->toBeFalse()
        ->and(Refund::query()->where('transaction_id', $wards->id)->sole()->requested_by_id)->toBe($ward->id)
        ->and(Refund::query()->where('transaction_id', $guardians->id)->exists())->toBeFalse();
});

test('the organisation isn\'t billed for a place the ward\'s guardian paid', function (string $per) {
    config(['payments.simulated' => false]);
    $ward = gpwWard();
    $guardian = gpwGuardianOf($ward);
    $therapy = gpwTherapy($ward, $per);
    $session = gpwSession($therapy);
    gpwRetainerFor($ward, $therapy);
    $payable = $per === 'PER_THERAPY' ? $therapy : $session;

    // Paid by the guardian (before the retainer covered the ward, say).
    Transaction::factory()->create([
        'for_type' => $payable::class, 'for_id' => $payable->id, 'user_id' => $ward->id, 'payer_id' => $guardian->id,
        'status' => TransactionStatusEnum::success->value, 'amount' => 15000, 'currency' => 'GHS',
    ]);

    RecordOrganizationInvoiceLineForSessionAction::new()->execute($session);

    expect(OrganizationInvoiceLine::query()->count())->toBe(0);
})->with(['per therapy' => ['PER_THERAPY'], 'per session' => ['PER_SESSION']]);

test('the ward and their guardian taking turns can\'t extend the one-hour price hold', function () {
    config(['payments.simulated' => false]);
    $ward = gpwWard();
    $guardian = gpwGuardianOf($ward);
    $therapy = gpwTherapy($ward);
    $attempt = function (User $payer, int $minutesAgo, string $status) use ($therapy, $ward) {
        Transaction::factory()->create([
            'for_type' => Therapy::class, 'for_id' => $therapy->id, 'user_id' => $ward->id, 'payer_id' => $payer->id,
            'status' => $status, 'amount' => 15000, 'currency' => 'GHS',
        ])->forceFill(['created_at' => now()->subMinutes($minutesAgo)])->save();
    };

    $attempt($ward, 50, TransactionStatusEnum::abandoned->value);
    $attempt($guardian, 5, TransactionStatusEnum::pending->value);

    expect(TherapyPrice::isLocked($therapy))->toBeTrue();

    $this->travel(11)->minutes();

    // The ward's first attempt is now 61 minutes old: the guardian's newer one doesn't hold the price.
    expect(TherapyPrice::isLocked($therapy))->toBeFalse();
});

test('another person\'s checkout for the place is refused with a message saying it holds the price for up to an hour', function () {
    config(['payments.simulated' => false]);
    $ward = gpwWard();
    $guardian = gpwGuardianOf($ward);
    $therapy = gpwTherapy($ward);
    Http::fake(['*/transaction/initialize' => fn () => Http::response([
        'status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.test/gpw', 'reference' => 'gpw_'.Str::random(12)],
    ])]);

    $this->actingAs($ward)->postJson(route('transactions.initiate.therapy', ['therapyId' => $therapy->id]))->assertOk();

    $this->actingAs($guardian)->postJson(route('transactions.initiate.therapy', ['therapyId' => $therapy->id]), ['wardId' => $ward->id])
        ->assertStatus(409)
        ->assertJsonPath('message', __('payments.errors.payment_in_progress'));

    expect(__('payments.errors.payment_in_progress'))->toContain('up to an hour')->not->toContain('sure');
});

test('a payment authorised when the checkout started still counts if the guardianship ends or the ward turns 18 before it completes', function (string $change) {
    config(['payments.simulated' => false]);
    $ward = gpwWard();
    $guardian = gpwGuardianOf($ward);
    $therapy = gpwTherapy($ward);
    Http::fake(['*/transaction/initialize' => Http::response([
        'status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.test/gpw', 'reference' => 'gpw_mid_checkout'],
    ])]);

    $this->actingAs($guardian)->postJson(route('transactions.initiate.therapy', ['therapyId' => $therapy->id]), ['wardId' => $ward->id])->assertOk();

    $change === 'guardianship ended'
        ? Guardianship::query()->where('guardian_id', $guardian->id)->delete()
        : $ward->forceFill(['dob' => now()->subYears(18)->subDay()->toDateString()])->save();

    $transaction = RecordTransactionStatusAction::new()->execute(
        Transaction::query()->where('reference', 'gpw_mid_checkout')->sole(),
        TransactionStatusEnum::success->value,
        TransactionStatusSourceEnum::webhook->value,
    );

    expect($transaction->status)->toBe(TransactionStatusEnum::success->value);
    EnsureStrictPaymentGateSatisfiedAction::new()->execute($therapy, $ward->fresh());
})->with(['guardianship ended' => ['guardianship ended'], 'ward turned 18' => ['ward turned 18']]);

// --- who may pay for a ward's place --------------------------------------------------------------------------------

test('only an active guardian of a minor ward who is a participant may pay for their place', function (Closure $setUp, int $code) {
    [$payer, $ward, $for] = $setUp();

    expect(fn () => EnsureCanPayForModelAction::new()->execute(gpwDto($payer, $for, $ward)))
        ->toThrow(fn (TransactionException $exception) => expect($exception->getCode())->toBe($code));
})->with([
    'a fellow group member who isn\'t their guardian' => [function () {
        $ward = gpwWard();
        gpwGuardianOf($ward);
        $other = User::factory()->adult()->create();

        return [$other, $ward, gpwGroup($ward, $other)];
    }, 403],
    'a guardian whose guardianship has ended' => [function () {
        $ward = gpwWard();
        $guardian = gpwGuardianOf($ward);
        gpwGuardianOf($ward); // the ward still has another, so isn't paused
        Guardianship::query()->where('guardian_id', $guardian->id)->delete();

        return [$guardian, $ward, gpwTherapy($ward)];
    }, 403],
    'a guardian of an adult' => [function () {
        $ward = User::factory()->adult()->create();
        $guardian = gpwGuardianOf($ward);

        return [$guardian, $ward, gpwTherapy($ward)];
    }, 403],
    'a guardian no longer counting, the ward paused for a missing guardian' => [function () {
        $ward = gpwWard();
        $guardian = gpwGuardianOf($ward);
        $guardian->forceFill(['dob' => now()->subYears(16)->toDateString()])->save();

        expect($ward->fresh()->isPausedForMissingGuardian())->toBeTrue();

        return [$guardian, $ward, gpwTherapy($ward)];
    }, 403],
    'a guardian paying for a place the ward doesn\'t have' => [function () {
        $ward = gpwWard();
        $guardian = gpwGuardianOf($ward);

        return [$guardian, $ward, gpwTherapy(User::factory()->adult()->create())];
    }, 403],
    'a guardian paying for the ward as the counsellor' => [function () {
        $ward = gpwWard();
        $guardian = gpwGuardianOf($ward);
        $counsellor = Counsellor::factory()->create(['user_id' => $ward->id]);

        return [$guardian, $ward, gpwTherapy(User::factory()->adult()->create(), counsellor: $counsellor)];
    }, 403],
    'a guardian who is the counsellor on it' => [function () {
        $ward = gpwWard();
        $guardian = gpwGuardianOf($ward);
        $counsellor = Counsellor::factory()->create(['user_id' => $guardian->id]);

        return [$guardian, $ward, gpwTherapy($ward, counsellor: $counsellor)];
    }, 403],
    'a guardian who is one of the group\'s counsellors' => [function () {
        $ward = gpwWard();
        $guardian = gpwGuardianOf($ward);
        $group = gpwGroup($ward);
        $counsellor = Counsellor::factory()->create(['user_id' => $guardian->id]);
        $group->counsellors()->attach($counsellor->id, ['state' => CounsellorGroupTherapyStateEnum::active->value, 'role' => 'NORMAL']);

        return [$guardian, $ward, $group];
    }, 403],
]);

test('a guardian pays as themselves, never through an organisation', function () {
    $ward = gpwWard();
    $guardian = gpwGuardianOf($ward);
    $therapy = gpwTherapy($ward);
    $organization = Organization::factory()->create(['is_consumer' => true, 'verified_at' => now()]);

    $this->actingAs($guardian)->postJson(route('transactions.initiate.therapy', ['therapyId' => $therapy->id]), ['wardId' => $ward->id, 'organizationId' => $organization->id])
        ->assertStatus(422)
        ->assertJsonPath('message', __('payments.errors.ward_with_organisation'));

    expect(fn () => EnsureCanPayForModelAction::new()->execute(gpwDto($guardian, $therapy, $ward, ['organizationId' => $organization->id, 'organization' => $organization])))
        ->toThrow(TransactionException::class, __('payments.errors.ward_with_organisation'));

    // The organisation paths refuse a place paid for by someone else on their own too.
    $dto = gpwDto($guardian, $therapy, $ward, ['organizationId' => $organization->id, 'organization' => $organization]);
    expect(fn () => EnsureOrganizationCanPayForModelAction::new()->execute($dto))->toThrow(TransactionException::class)
        ->and(fn () => ChargeOrganizationForModelAction::new()->execute($dto))->toThrow(TransactionException::class);
    expect(Transaction::query()->count())->toBe(0);
});

test('a 1:1 therapy the ward\'s organisation\'s retainer covers has nothing for the guardian to pay, unless the ward turned the cover down', function () {
    $ward = gpwWard();
    $guardian = gpwGuardianOf($ward);
    $therapy = gpwTherapy($ward);
    gpwRetainerFor($ward, $therapy);
    Http::fake();

    $this->actingAs($guardian)->postJson(route('transactions.initiate.therapy', ['therapyId' => $therapy->id]), ['wardId' => $ward->id])
        ->assertStatus(422)
        ->assertJsonPath('message', __('payments.errors.ward_covered_by_organisation'));

    $therapy->forceFill(['organization_cover_declined_at' => now()->subMinute()])->save();

    [$paid] = gpwCheckout($guardian, 'transactions.initiate.therapy', ['therapyId' => $therapy->id], $ward);

    expect($paid->only(['user_id', 'payer_id', 'status']))->toBe(['user_id' => $ward->id, 'payer_id' => $guardian->id, 'status' => TransactionStatusEnum::success->value]);
});

test('a therapy the ward isn\'t in is refused as not theirs, even when the ward\'s organisation covers its counsellor', function () {
    $ward = gpwWard();
    $guardian = gpwGuardianOf($ward);
    $someoneElses = gpwTherapy(User::factory()->adult()->create());
    gpwRetainerFor($ward, $someoneElses);

    $this->actingAs($guardian)->postJson(route('transactions.initiate.therapy', ['therapyId' => $someoneElses->id]), ['wardId' => $ward->id])
        ->assertStatus(403)
        ->assertJsonMissing(['message' => __('payments.errors.ward_covered_by_organisation')]);
});

test('the ward is only ever taken from a valid wardId', function () {
    $ward = gpwWard();
    $guardian = gpwGuardianOf($ward);
    $therapy = gpwTherapy($ward);
    $url = route('transactions.initiate.therapy', ['therapyId' => $therapy->id]);

    $this->actingAs($guardian)->postJson($url, ['wardId' => 'abc'])->assertStatus(422);
    $this->actingAs($guardian)->postJson($url, ['wardId' => [$ward->id]])->assertStatus(422);
    $this->actingAs($guardian)->postJson($url, ['wardId' => 0])->assertStatus(422);
    $this->actingAs($guardian)->postJson($url, ['wardId' => true])->assertStatus(422);
    $this->actingAs($guardian)->postJson($url, ['wardId' => '1.5'])->assertStatus(422);
    // No such account: the same refusal as someone who isn't their ward.
    $this->actingAs($guardian)->postJson($url, ['wardId' => User::query()->max('id') + 1000])->assertStatus(403);
    // Without a wardId the guardian is paying for their own place, which they don't have.
    $this->actingAs($guardian)->postJson($url)->assertStatus(403);

    expect(Transaction::query()->count())->toBe(0);
});

test('a wardId that is the payer\'s own id is just paying for themselves, an organisation included', function () {
    $ward = gpwWard();
    gpwGuardianOf($ward);
    $therapy = gpwTherapy($ward);
    $url = route('transactions.initiate.therapy', ['therapyId' => $therapy->id]);
    Http::fake();

    // With an organisation, it goes to the organisation's own checks (not a member here), not the "ward" refusal.
    $this->actingAs($ward)->postJson($url, ['wardId' => (string) $ward->id, 'organizationId' => Organization::factory()->create()->id])
        ->assertStatus(403)
        ->assertJsonMissing(['message' => __('payments.errors.ward_with_organisation')]);

    [$paid] = gpwCheckout($ward, 'transactions.initiate.therapy', ['therapyId' => $therapy->id], $ward);
    expect($paid->only(['user_id', 'payer_id']))->toBe(['user_id' => $ward->id, 'payer_id' => $ward->id]);
});

test('a guardian is told their ward\'s organisation is already paying, in words meant for them', function () {
    config(['payments.simulated' => false]);
    $ward = gpwWard();
    $guardian = gpwGuardianOf($ward);
    $therapy = gpwTherapy($ward);
    $url = route('transactions.initiate.therapy', ['therapyId' => $therapy->id]);
    Transaction::factory()->create([
        'for_type' => Therapy::class, 'for_id' => $therapy->id, 'user_id' => $ward->id, 'organization_id' => Organization::factory()->create()->id,
        'reference' => ChargeOrganizationForModelAction::REFERENCE_PREFIX.Str::uuid(), 'status' => TransactionStatusEnum::pending->value,
        'amount' => 15000, 'currency' => 'GHS',
    ]);

    $this->actingAs($guardian)->postJson($url, ['wardId' => $ward->id])
        ->assertStatus(409)->assertJsonPath('message', __('payments.errors.ward_organisation_charge_pending'));
    $this->actingAs($ward)->postJson($url)
        ->assertStatus(409)->assertJsonPath('message', __('payments.errors.organisation_charge_pending'));
});

test('a guardian is told their ward\'s organisation pays for a session it was billed for, in words meant for them', function () {
    $ward = gpwWard();
    $guardian = gpwGuardianOf($ward);
    $therapy = gpwTherapy($ward, 'PER_SESSION');
    $session = gpwSession($therapy);
    OrganizationInvoiceLine::factory()->create(['user_id' => $ward->id, 'session_id' => $session->id]);
    $url = route('transactions.initiate.session', ['sessionId' => $session->id]);

    $this->actingAs($guardian)->postJson($url, ['wardId' => $ward->id])
        ->assertStatus(422)->assertJsonPath('message', __('payments.errors.ward_already_billed_to_organisation'));
    $this->actingAs($ward)->postJson($url)
        ->assertStatus(422)->assertJsonPath('message', __('payments.errors.already_billed_to_organisation'));
});

// --- what each side sees afterwards ---------------------------------------------------------------------------------

test('payment history says who paid, to each side, and offers the receipt to the guardian only', function () {
    $ward = gpwWard();
    $ward->forceFill(['firstName' => 'Kofi', 'lastName' => 'Boateng'])->save();
    $guardian = gpwGuardianOf($ward);
    $guardian->forceFill(['firstName' => 'Ama', 'lastName' => 'Boateng'])->save();
    $otherGuardian = gpwGuardianOf($ward);
    $therapy = gpwTherapy($ward);
    Http::fake();
    [$paid] = gpwCheckout($guardian, 'transactions.initiate.therapy', ['therapyId' => $therapy->id], $ward);

    $wardRow = collect(gpwRows(route('payments'), $ward))->firstWhere('id', $paid->id);
    expect($wardRow)->toMatchArray([
        'amount' => 15000, 'currency' => 'GHS', 'paidBy' => 'guardian', 'paidByName' => $guardian->fresh()->name, 'paidForName' => null, 'receiptAvailable' => false,
    ])->and($wardRow)->not->toHaveKeys(['payer', 'payer_id']);

    $guardianRow = collect(gpwRows(route('payments'), $guardian))->firstWhere('id', $paid->id);
    expect($guardianRow)->toMatchArray([
        'amount' => 15000, 'paidBy' => 'you', 'paidByName' => null, 'paidForName' => $ward->fresh()->name, 'receiptAvailable' => true,
    ]);

    expect(collect(gpwRows(route('guardian.wards.payments', ['ward' => $ward->id]), $guardian))->firstWhere('id', $paid->id)['paidBy'])->toBe('you')
        ->and(collect(gpwRows(route('guardian.wards.payments', ['ward' => $ward->id]), $otherGuardian))->firstWhere('id', $paid->id))
        ->toMatchArray(['paidBy' => 'another_guardian', 'paidByName' => null, 'paidForName' => null]);

    // The receipt is the guardian's alone.
    $this->actingAs($ward)->get(route('payments.receipt', ['transaction' => $paid->id]))->assertNotFound();
    $this->actingAs($guardian)->get(route('payments.receipt', ['transaction' => $paid->id]))->assertOk();
});

test('a ward\'s own payment says nothing about who paid', function () {
    $ward = gpwWard();
    gpwGuardianOf($ward);
    $therapy = gpwTherapy($ward);
    Http::fake();
    [$paid] = gpwCheckout($ward, 'transactions.initiate.therapy', ['therapyId' => $therapy->id]);

    expect(collect(gpwRows(route('payments'), $ward))->firstWhere('id', $paid->id))
        ->toMatchArray(['paidBy' => null, 'paidByName' => null, 'paidForName' => null, 'receiptAvailable' => true]);
});

test('the ward can\'t ask for a refund of a payment their guardian made, and their therapy page doesn\'t offer one', function () {
    $ward = gpwWard();
    $guardian = gpwGuardianOf($ward);
    $therapy = gpwTherapy($ward);
    Http::fake();
    [$paid] = gpwCheckout($guardian, 'transactions.initiate.therapy', ['therapyId' => $therapy->id], $ward);

    $this->actingAs($ward)->postJson(route('transactions.refund_request.store', ['transactionId' => $paid->id]), ['reason' => 'gpw: I changed my mind about it'])
        ->assertStatus(403);

    $request = Request::create('/');
    $request->setUserResolver(fn () => $ward);
    expect((new TherapyResource($therapy->fresh()))->toArray($request))->toMatchArray(['transactionId' => $paid->id, 'viewerIsPayer' => false]);
});

test('the data export says "your guardian" on the ward\'s copy and lists the payment on the guardian\'s', function () {
    $ward = gpwWard();
    $guardian = gpwGuardianOf($ward);
    $therapy = gpwTherapy($ward);
    Http::fake();
    [$paid] = gpwCheckout($guardian, 'transactions.initiate.therapy', ['therapyId' => $therapy->id], $ward);
    $paid->refresh();

    expect(gpwExport($ward)['payments']['transactions'])->toBe([[
        'reference' => $paid->reference, 'paidBy' => 'your guardian', 'amount' => 15000, 'currency' => 'GHS', 'status' => 'SUCCESS', 'at' => $paid->created_at->toIso8601String(),
    ]])->and(gpwExport($guardian)['payments']['transactions'])->toBe([[
        'reference' => $paid->reference, 'paidBy' => 'you', 'for' => 'your ward', 'amount' => 15000, 'currency' => 'GHS', 'status' => 'SUCCESS', 'at' => $paid->created_at->toIso8601String(),
    ]])
        // Money spent stays the payer's (GetYourDataAction).
        ->and(gpwExport($ward)['summary']['payments']['transactions'])->toBe([])
        ->and(gpwExport($guardian)['summary']['payments']['transactions'])->not->toBe([]);
});

test('an administrator who paid for a ward\'s place is a party to it, and to its stuck refunds', function () {
    $ward = gpwWard();
    $guardian = gpwGuardianOf($ward);
    $guardian->administrator()->save(Administrator::factory()->make());
    $therapy = gpwTherapy($ward);
    $other = User::factory()->adult()->has(Administrator::factory())->create();
    $payment = Transaction::factory()->create([
        'for_type' => Therapy::class, 'for_id' => $therapy->id, 'user_id' => $ward->id, 'payer_id' => $guardian->id,
        'status' => TransactionStatusEnum::success->value, 'amount' => 15000, 'currency' => 'GHS',
    ]);

    // Even once the guardianship has gone (so the ward is no longer one of their people), they paid it.
    Guardianship::query()->where('guardian_id', $guardian->id)->delete();

    expect($payment->involvesAdmin($guardian->fresh()))->toBeTrue()
        ->and($payment->involvesAdmin($other))->toBeFalse();

    $involved = (fn ($refund) => $this->involvedUserIds($refund))->call(AlertStuckRefundsAction::new(), $payment->refunds()->create([
        // Asked for by another administrator: the guardian is involved only as the payer.
        'reference' => 'gpw_refund', 'amount' => 15000, 'currency' => 'GHS', 'status' => 'PROCESSING', 'requested_by_id' => $other->id,
    ]));

    expect($involved)->toContain($guardian->id, $ward->id);
});

test('the guardian\'s own history names the ward only while they are still their guardian and the ward a minor', function (Closure $change) {
    $ward = gpwWard();
    $guardian = gpwGuardianOf($ward);
    $therapy = gpwTherapy($ward);
    Http::fake();
    [$paid] = gpwCheckout($guardian, 'transactions.initiate.therapy', ['therapyId' => $therapy->id], $ward);
    $row = fn () => collect(gpwRows(route('payments'), $guardian->fresh()))->firstWhere('id', $paid->id);

    expect($row())->toMatchArray([
        'paidBy' => 'you', 'paidForName' => $ward->fresh()->name, 'paidForFormerWard' => false,
        'subjectLabel' => PaymentSubjectLabel::forSubject($therapy->fresh()),
    ]);

    $change($guardian, $ward);

    expect($row())->toMatchArray([
        'paidBy' => 'you', 'paidForName' => null, 'paidForFormerWard' => true, 'receiptAvailable' => true,
        'subjectLabel' => PaymentSubjectLabel::forReceipt($therapy->fresh()),
    ])->and($row()['subjectLabel'])->not->toContain($therapy->counsellor->user->name);
})->with([
    'the guardianship ended' => [fn (User $guardian, User $ward) => Guardianship::query()->where('guardian_id', $guardian->id)->delete()],
    'the ward turned 18' => [fn (User $guardian, User $ward) => $ward->forceFill(['dob' => now()->subYears(18)->subDay()->toDateString()])->save()],
    'the ward\'s account was deleted' => [fn (User $guardian, User $ward) => $ward->delete()],
]);

test('the ward\'s history says "Paid by your guardian" without a name once that account is deleted', function () {
    $ward = gpwWard();
    $guardian = gpwGuardianOf($ward);
    gpwGuardianOf($ward); // another, so the ward isn't paused
    $therapy = gpwTherapy($ward);
    Http::fake();
    [$paid] = gpwCheckout($guardian, 'transactions.initiate.therapy', ['therapyId' => $therapy->id], $ward);

    $guardian->delete();

    expect(collect(gpwRows(route('payments'), $ward))->firstWhere('id', $paid->id))
        ->toMatchArray(['paidBy' => 'guardian', 'paidByName' => null, 'amount' => 15000]);
});

// --- what the counsellor and other members see: nothing of who paid ---------------------------------------------------

// What $viewer is sent about $model, as JSON would carry it.
function gpwSeen(string $resource, object $model, User $viewer): array
{
    $request = Request::create('/');
    $request->setUserResolver(fn () => $viewer);

    return json_decode(json_encode((new $resource($model->fresh()))->toArray($request)), true);
}

test('the counsellor and the other members are sent exactly the same whether the ward or their guardian paid', function () {
    // Frozen: the two snapshots are compared whole, and their relative createdAt ("1 second ago") must not drift.
    $this->freezeTime();
    $ward = gpwWard();
    $guardian = gpwGuardianOf($ward);
    $other = User::factory()->adult()->create();
    $group = gpwGroup($ward, $other);
    $counsellorUser = $group->counsellors()->first()->user;
    $session = Session::factory()->create(['for_type' => GroupTherapy::class, 'for_id' => $group->id, 'payment_type' => 'PAID', 'type' => 'ONLINE']);
    $payment = Transaction::factory()->create([
        'for_type' => GroupTherapy::class, 'for_id' => $group->id, 'user_id' => $ward->id, 'payer_id' => $ward->id,
        'status' => TransactionStatusEnum::success->value, 'amount' => 10000, 'currency' => 'GHS',
    ]);
    $seen = fn () => [
        gpwSeen(GroupTherapyResource::class, $group, $counsellorUser),
        gpwSeen(GroupTherapyResource::class, $group, $other),
        gpwSeen(SessionResource::class, $session, $counsellorUser),
        gpwSeen(SessionResource::class, $session, $other),
        GetGroupTherapyPaymentRosterAction::new()->execute($group->fresh()),
    ];

    $paidByWard = $seen();
    $payment->forceFill(['payer_id' => $guardian->id])->save();

    expect($seen())->toBe($paidByWard)
        ->and(json_encode($paidByWard))->not->toContain($guardian->name);
});

test('the counsellor of a 1:1 therapy is sent the same either way, and nothing of the guardian on an anonymous one', function (bool $anonymous) {
    $ward = gpwWard();
    $guardian = gpwGuardianOf($ward);
    $therapy = gpwTherapy($ward);
    $therapy->forceFill(['anonymous' => $anonymous])->save();
    $counsellorUser = $therapy->counsellor->user;
    $payment = Transaction::factory()->create([
        'for_type' => Therapy::class, 'for_id' => $therapy->id, 'user_id' => $ward->id, 'payer_id' => $ward->id,
        'status' => TransactionStatusEnum::success->value, 'amount' => 15000, 'currency' => 'GHS',
    ]);
    $paidByWard = gpwSeen(TherapyResource::class, $therapy, $counsellorUser);

    $payment->forceFill(['payer_id' => $guardian->id])->save();
    $paidByGuardian = gpwSeen(TherapyResource::class, $therapy, $counsellorUser);

    expect($paidByGuardian)->toBe($paidByWard)
        ->and(json_encode($paidByGuardian))->not->toContain($guardian->name)->not->toContain($guardian->email)->not->toContain($guardian->username);
})->with(['named' => [false], 'anonymous' => [true]]);

test('starting a guardian\'s checkout answers with no payer and nothing about the therapy', function () {
    $ward = gpwWard();
    $guardian = gpwGuardianOf($ward);
    $therapy = gpwTherapy($ward);
    Http::fake();

    $json = $this->actingAs($guardian)->postJson(route('transactions.initiate.therapy', ['therapyId' => $therapy->id]), ['wardId' => $ward->id])
        ->assertOk()
        ->json();

    expect($json['transaction'])->not->toHaveKeys(['payer_id', 'payer', 'for', 'user', 'breakdown', 'price_snapshot', 'authorization_url'])
        ->and(json_encode($json))->not->toContain((string) $therapy->name)->not->toContain((string) $therapy->background_story);
});
