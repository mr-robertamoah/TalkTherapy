<?php

use App\Actions\Therapy\EnsureCanCreateTherapyAction;
use App\Enums\CounsellorPayoutStatusEnum;
use App\Enums\RefundStatusEnum;
use App\Enums\TherapyStatusEnum;
use App\Exceptions\CannotCreateTherapyWithoutGuardianException;
use App\Models\Administrator;
use App\Models\Counsellor;
use App\Models\CounsellorPayout;
use App\Models\Guardianship;
use App\Models\Refund;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;

// SCRUM-589 (SCRUM-587 follow-up): the admin failed refunds list and the counsellor payout history show a row about the
// viewing administrator's own care -- their own or a ward's payment, or a payout of a counsellor caring for them (or a
// counsellor profile of theirs) -- only as "involved", and a filter never finds it by what it hides. An administrator
// with an under-18 date of birth is a minor for guardian cover like anyone else.

beforeEach(function () {
    Notification::fake();
    Cache::flush();
});

function farpAdmin(array $attributes = []): User
{
    return User::factory()->adult()->has(Administrator::factory())->create($attributes);
}

function farpWardOf(User $guardian): User
{
    $ward = User::factory()->adult()->create();
    Guardianship::query()->create(['guardian_id' => $guardian->id, 'ward_id' => $ward->id, 'ward_was_minor_at_creation' => false]);

    return $ward;
}

function farpCounsellor(): Counsellor
{
    return Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
}

// A failed refund of $client's payment for their own therapy.
function farpFailedRefund(User $client, string $name): Refund
{
    $client->update(['firstName' => $name]);
    $therapy = Therapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $client->id, 'counsellor_id' => farpCounsellor()->id]);
    $transaction = Transaction::factory()->create(['for_type' => Therapy::class, 'for_id' => $therapy->id, 'user_id' => $client->id, 'status' => 'SUCCESS', 'amount' => 5000, 'currency' => 'GHS']);

    return Refund::factory()->create(['transaction_id' => $transaction->id, 'requested_by_id' => $client->id, 'status' => RefundStatusEnum::failed->value, 'amount' => 5000]);
}

function farpRows($test, User $viewer, string $route, string $prop, string $query = ''): array
{
    return $test->actingAs($viewer)->get(route($route).$query)->assertOk()->viewData('page')['props'][$prop]['data'];
}

test('the failed refunds list shows a refund about the admin\'s own or a ward\'s payment only as involved', function () {
    $admin = farpAdmin();
    $own = farpFailedRefund($admin, 'Farpself');
    $wards = farpFailedRefund(farpWardOf($admin), 'Farpward');
    $other = farpFailedRefund(User::factory()->adult()->create(), 'Farpother');

    $byId = collect(farpRows($this, $admin, 'administrator.refund_requests', 'failedRefunds'))->keyBy('id');

    expect($byId[$own->id])->toBe(['id' => $own->id, 'involved' => true])
        ->and($byId[$wards->id])->toBe(['id' => $wards->id, 'involved' => true])
        ->and($byId[$other->id]['involved'])->toBeFalse()
        ->and($byId[$other->id]['reference'])->toBe($other->reference);

    // An uninvolved administrator sees every row in full.
    $outsider = collect(farpRows($this, farpAdmin(), 'administrator.refund_requests', 'failedRefunds'))->keyBy('id');
    expect($outsider[$wards->id]['involved'])->toBeFalse()
        ->and($outsider[$wards->id]['reference'])->toBe($wards->reference)
        ->and($outsider[$own->id]['from'])->not->toBeNull();
});

test('a search or a day range on the failed refunds never finds an involved refund', function () {
    $admin = farpAdmin();
    $wards = farpFailedRefund(farpWardOf($admin), 'Farpwardtwo');
    $other = farpFailedRefund(User::factory()->adult()->create(), 'Farpothertwo');

    $ids = fn (User $viewer, string $query) => collect(farpRows($this, $viewer, 'administrator.refund_requests', 'failedRefunds', $query))->pluck('id')->all();

    expect($ids($admin, '?search=Farpwardtwo'))->toBe([])
        ->and($ids($admin, '?search='.$wards->reference))->toBe([])
        ->and($ids($admin, '?failed_from='.now()->toDateString()))->toBe([$other->id])
        ->and($ids(farpAdmin(), '?search=Farpwardtwo'))->toBe([$wards->id]);
});

test('the payout history shows a payout of a counsellor caring for the admin, or of their own profile, only as involved', function () {
    $admin = farpAdmin();
    $carer = farpCounsellor();
    Therapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $admin->id, 'counsellor_id' => $carer->id, 'status' => TherapyStatusEnum::in_session->value]);
    $ownProfile = Counsellor::factory()->create(['user_id' => $admin->id]);

    $carers = CounsellorPayout::factory()->create(['counsellor_id' => $carer->id, 'status' => CounsellorPayoutStatusEnum::succeeded->value]);
    $owns = CounsellorPayout::factory()->create(['counsellor_id' => $ownProfile->id]);
    $other = CounsellorPayout::factory()->create(['counsellor_id' => farpCounsellor()->id]);

    $byId = collect(farpRows($this, $admin, 'administrator.payouts', 'payoutHistory'))->keyBy('id');

    expect($byId[$carers->id])->toBe(['id' => $carers->id, 'involved' => true])
        ->and($byId[$owns->id])->toBe(['id' => $owns->id, 'involved' => true])
        ->and($byId[$other->id]['involved'])->toBeFalse()
        ->and($byId[$other->id]['reference'])->toBe($other->reference);

    $outsider = collect(farpRows($this, farpAdmin(), 'administrator.payouts', 'payoutHistory'))->keyBy('id');
    expect($outsider[$carers->id]['reference'])->toBe($carers->reference)
        ->and($outsider[$owns->id]['involved'])->toBeFalse();
});

test('a filter on the payout history never finds an involved payout, and the lock lifts once the care has ended', function () {
    $admin = farpAdmin();
    $carer = farpCounsellor();
    $therapy = Therapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $admin->id, 'counsellor_id' => $carer->id, 'status' => TherapyStatusEnum::in_session->value]);
    $carers = CounsellorPayout::factory()->create(['counsellor_id' => $carer->id, 'status' => CounsellorPayoutStatusEnum::succeeded->value]);
    $other = CounsellorPayout::factory()->create(['counsellor_id' => farpCounsellor()->id, 'status' => CounsellorPayoutStatusEnum::succeeded->value]);

    $ids = fn (string $query) => collect(farpRows($this, $admin, 'administrator.payouts', 'payoutHistory', $query))->pluck('id')->all();

    expect($ids('?history_search='.$carers->reference))->toBe([])
        ->and($ids('?history_status='.CounsellorPayoutStatusEnum::succeeded->value))->toBe([$other->id])
        ->and($ids('?history_from='.now()->toDateString()))->toBe([$other->id]);

    $therapy->update(['status' => TherapyStatusEnum::ended->value]);
    Cache::flush();

    $row = collect(farpRows($this, $admin, 'administrator.payouts', 'payoutHistory'))->firstWhere('id', $carers->id);
    expect($row['involved'])->toBeFalse();
});

test('an administrator with an under-18 date of birth and no guardian lacks guardian cover and is paused like any minor', function () {
    $minorAdmin = farpAdmin(['dob' => now()->subYears(15)->toDateString()]);

    expect($minorAdmin->fresh()->lacksGuardianCover())->toBeTrue()
        ->and($minorAdmin->fresh()->isPausedForMissingGuardian())->toBeTrue()
        ->and(User::query()->whereKey($minorAdmin->id)->wherePausedForMissingGuardian()->exists())->toBeTrue();

    Guardianship::query()->create(['guardian_id' => User::factory()->adult()->create()->id, 'ward_id' => $minorAdmin->id, 'ward_was_minor_at_creation' => true]);

    expect($minorAdmin->fresh()->lacksGuardianCover())->toBeFalse()
        ->and(User::query()->whereKey($minorAdmin->id)->wherePausedForMissingGuardian()->exists())->toBeFalse();

    // An adult administrator is unaffected.
    expect(farpAdmin()->lacksGuardianCover())->toBeFalse();
});

test('a minor administrator with no guardian cannot start a therapy, like any minor', function () {
    $minorAdmin = farpAdmin(['dob' => now()->subYears(15)->toDateString(), 'email_verified_at' => now()]);

    expect(fn () => EnsureCanCreateTherapyAction::new()->execute($minorAdmin->fresh()))
        ->toThrow(CannotCreateTherapyWithoutGuardianException::class);
});

test('a minor administrator overseeing a therapy they take no part in is not paused there; as its client they are', function () {
    $minorAdmin = farpAdmin(['dob' => now()->subYears(15)->toDateString()]);
    $therapy = Therapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => User::factory()->adult()->create()->id, 'counsellor_id' => farpCounsellor()->id]);
    $own = Therapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $minorAdmin->id, 'counsellor_id' => farpCounsellor()->id]);

    expect($therapy->pauseStateFor($minorAdmin->fresh())['viewer'])->toBeFalse()
        ->and($own->pauseStateFor($minorAdmin->fresh())['viewer'])->toBeTrue();
});
