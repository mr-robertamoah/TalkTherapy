<?php

use App\Enums\CounsellorGroupTherapyStateEnum;
use App\Enums\SessionStatusEnum;
use App\Enums\TherapyStatusEnum;
use App\Http\Resources\GroupTherapyResource;
use App\Http\Resources\TherapyResource;
use App\Models\Administrator;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\TherapyPriceChange;
use App\Models\Transaction;
use App\Models\User;
use App\Support\TherapyPrice;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Facades\Notification;

// SCRUM-592: a therapy's or group's price (payment type, per, amount, currency, in-person amount) locks on the server
// once anyone has paid or a session has been held; before then every change is recorded (who, when, old -> new). The
// group forms' share fields are validated on the request. A session's PAID/FREE switch locks once it has been paid for.

beforeEach(fn () => Notification::fake());

function plkCounsellor(): Counsellor
{
    return Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
}

// [client, counsellor, therapy] -- a private, paid, per-session 1:1 therapy.
function plkTherapy(): array
{
    $client = User::factory()->adult()->create();
    $counsellor = plkCounsellor();
    $therapy = Therapy::factory()->create([
        'addedby_type' => User::class, 'addedby_id' => $client->id, 'counsellor_id' => $counsellor->id,
        'public' => false, 'payment_type' => 'PAID', 'session_type' => 'PERIODIC', 'max_sessions' => 5,
        'payment_data' => ['per' => 'PER_SESSION', 'amount' => 100, 'currency' => 'GHS', 'inPersonAmount' => 0, 'strictPaymentGate' => false],
    ]);

    return [$client, $counsellor, $therapy];
}

// [counsellor, group] -- a paid, per-therapy group started by a counsellor.
function plkGroup(): array
{
    $counsellor = plkCounsellor();
    $group = GroupTherapy::factory()->create([
        'addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id,
        'public' => false, 'payment_type' => 'PAID', 'session_type' => 'PERIODIC', 'max_sessions' => 5,
        'payment_data' => ['per' => 'PER_THERAPY', 'amount' => 300, 'currency' => 'GHS', 'inPersonAmount' => 0, 'shareEqually' => true, 'strictPaymentGate' => false, 'allowFreeHistoricalAccess' => true],
    ]);
    $group->counsellors()->attach($counsellor->id, ['state' => CounsellorGroupTherapyStateEnum::active->value, 'role' => 'NORMAL']);

    return [$counsellor, $group];
}

function plkSession(Therapy|GroupTherapy $for, Counsellor $counsellor, array $attributes = []): Session
{
    return Session::factory()->create([
        'for_type' => $for::class, 'for_id' => $for->id, 'addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id,
        'status' => SessionStatusEnum::pending->value, 'payment_type' => 'PAID', 'type' => 'ONLINE',
        'start_time' => now()->addDays(2), 'end_time' => now()->addDays(2)->addHour(),
        ...$attributes,
    ]);
}

function plkPaid(mixed $for, ?User $payer = null): Transaction
{
    return Transaction::factory()->create([
        'for_type' => $for::class, 'for_id' => $for->id, 'user_id' => ($payer ?? User::factory()->adult()->create())->id,
        'status' => 'SUCCESS', 'amount' => 10000, 'currency' => 'GHS',
    ]);
}

function plkUpdateTherapy($test, User $who, Therapy $therapy, array $body)
{
    return $test->actingAs($who)->patchJson(route('api.therapies.update', ['therapyId' => $therapy->id]), $body);
}

function plkUpdateGroup($test, User $who, GroupTherapy $group, array $body)
{
    return $test->actingAs($who)->patchJson(route('api.group.therapies.update', ['groupTherapyId' => $group->id]), $body);
}

test('before anyone has paid or a session is held, a 1:1 therapy\'s price changes and the change is recorded', function () {
    [$client, , $therapy] = plkTherapy();

    plkUpdateTherapy($this, $client, $therapy, ['amount' => 150])->assertSuccessful();

    $change = TherapyPriceChange::query()->sole();
    expect((float) $therapy->fresh()->payment_data['amount'])->toBe(150.0)
        ->and($change->for_type)->toBe(Therapy::class)
        ->and($change->for_id)->toBe($therapy->id)
        ->and($change->changed_by_id)->toBe($client->id)
        ->and($change->old['amount'])->toEqual(100)
        ->and($change->new['amount'])->toEqual(150)
        ->and($change->new['currency'])->toBe('GHS')
        ->and($change->created_at)->not->toBeNull();
});

test('an update that changes nothing about the price records nothing', function () {
    [$client, , $therapy] = plkTherapy();

    plkUpdateTherapy($this, $client, $therapy, ['name' => 'plk renamed', 'amount' => 100, 'currency' => 'GHS', 'per' => 'PER_SESSION'])->assertSuccessful();

    expect(TherapyPriceChange::query()->count())->toBe(0)
        ->and($therapy->fresh()->name)->toBe('plk renamed');
});

test('once a session of a 1:1 therapy has been paid for, its price is refused on the server', function () {
    [$client, $counsellor, $therapy] = plkTherapy();
    plkPaid(plkSession($therapy, $counsellor), $client);

    foreach ([['amount' => 150], ['currency' => 'USD'], ['per' => 'PER_THERAPY'], ['inPersonAmount' => 500], ['paymentType' => 'FREE', 'public' => true]] as $body) {
        plkUpdateTherapy($this, $client, $therapy, $body)->assertStatus(422)->assertJsonPath('message', __('therapy.price.locked'));
    }

    expect($therapy->fresh()->payment_data)->toMatchArray(['amount' => 100, 'currency' => 'GHS', 'per' => 'PER_SESSION'])
        ->and($therapy->fresh()->payment_type)->toBe('PAID')
        ->and(TherapyPriceChange::query()->count())->toBe(0);

    // Resending the stored price with another change is not refused.
    plkUpdateTherapy($this, $client, $therapy, ['name' => 'plk still', 'amount' => 100, 'currency' => 'GHS'])->assertSuccessful();
});

test('once a 1:1 therapy\'s session has been held, its price is refused even with no payment', function () {
    [$client, $counsellor, $therapy] = plkTherapy();
    plkSession($therapy, $counsellor, ['status' => SessionStatusEnum::held->value, 'start_time' => now()->subDays(2), 'end_time' => now()->subDays(2)->addHour()]);

    plkUpdateTherapy($this, $client, $therapy, ['amount' => 150])->assertStatus(422)->assertJsonPath('message', __('therapy.price.locked'));
});

test('a failed payment, or one pending for longer than the lock window, does not lock the price', function () {
    [$client, $counsellor, $therapy] = plkTherapy();
    plkPaid(plkSession($therapy, $counsellor), $client)->update(['status' => 'FAILED']);
    $stale = plkPaid($therapy, $client);
    $stale->forceFill(['status' => 'PENDING', 'created_at' => now()->subMinutes(TherapyPrice::PENDING_LOCK_MINUTES + 1)])->save();

    plkUpdateTherapy($this, $client, $therapy, ['amount' => 150])->assertSuccessful();
});

test('a payment under way (recently pending) locks the price, and a session\'s paid/free switch', function () {
    [$client, $counsellor, $therapy] = plkTherapy();
    $session = plkSession($therapy, $counsellor);
    plkPaid($session, $client)->update(['status' => 'PENDING']);

    plkUpdateTherapy($this, $client, $therapy, ['amount' => 150])->assertStatus(422)->assertJsonPath('message', __('therapy.price.locked'));
    $this->actingAs($counsellor->user)->patchJson(route('api.sessions.update', ['sessionId' => $session->id]), ['paymentType' => 'FREE'])
        ->assertStatus(422)->assertJsonPath('message', __('sessions.payment_type_locked'));
});

test('once a member has paid for a group, its price, currency and per are refused', function () {
    [$counsellor, $group] = plkGroup();
    plkPaid($group);

    foreach ([['amount' => 350], ['currency' => 'USD'], ['per' => 'PER_SESSION'], ['paymentType' => 'FREE', 'public' => true]] as $body) {
        plkUpdateGroup($this, $counsellor->user, $group, $body)->assertStatus(422)->assertJsonPath('message', __('therapy.price.locked'));
    }

    expect($group->fresh()->payment_data)->toMatchArray(['amount' => 300, 'per' => 'PER_THERAPY', 'currency' => 'GHS'])
        ->and(TherapyPriceChange::query()->count())->toBe(0);

    // Other settings still change.
    plkUpdateGroup($this, $counsellor->user, $group, ['name' => 'plk group renamed'])->assertSuccessful();
});

test('a group\'s price change before anyone pays is recorded, by an overseeing administrator too', function () {
    [$counsellor, $group] = plkGroup();
    $admin = User::factory()->adult()->has(Administrator::factory())->create();

    plkUpdateGroup($this, $counsellor->user, $group, ['amount' => 320])->assertSuccessful();
    plkUpdateGroup($this, $admin, $group, ['per' => 'PER_SESSION', 'amount' => 40])->assertSuccessful();

    $changes = TherapyPriceChange::query()->where('for_type', GroupTherapy::class)->where('for_id', $group->id)->orderBy('id')->get();
    expect($changes)->toHaveCount(2)
        ->and($changes[0]->changed_by_id)->toBe($counsellor->user_id)
        ->and($changes[0]->old['amount'])->toEqual(300)
        ->and($changes[0]->new['amount'])->toEqual(320)
        ->and($changes[1]->changed_by_id)->toBe($admin->id)
        ->and($changes[1]->old['per'])->toBe('PER_THERAPY')
        ->and($changes[1]->new['per'])->toBe('PER_SESSION');
});

test('a group\'s session payment also locks its price, and the group resource tells only who may change it', function () {
    [$counsellor, $group] = plkGroup();
    $member = User::factory()->adult()->create();
    $group->users()->attach($member->id, ['anonymous' => false]);
    $as = fn (?User $viewer) => HttpRequest::create('/')->setUserResolver(fn () => $viewer);
    $locked = fn (?User $viewer) => (new GroupTherapyResource(GroupTherapy::find($group->id)))->resolve($as($viewer))['priceLocked'] ?? 'absent';

    expect($locked($counsellor->user))->toBeFalse();

    plkPaid(plkSession($group, $counsellor));

    expect($locked($counsellor->user))->toBeTrue()
        ->and($locked(User::factory()->adult()->has(Administrator::factory())->create()))->toBeTrue()
        ->and($locked($member))->toBe('absent')
        ->and($locked(User::factory()->adult()->create()))->toBe('absent');
    plkUpdateGroup($this, $counsellor->user, $group, ['amount' => 350])->assertStatus(422);
});

test('an outsider of a public 1:1 therapy is not told whether its price is locked', function () {
    [$client, $counsellor, $therapy] = plkTherapy();
    $therapy->update(['public' => true]);
    plkPaid(plkSession($therapy, $counsellor), $client);
    $as = fn (User $viewer) => HttpRequest::create('/')->setUserResolver(fn () => $viewer);

    expect((new TherapyResource(Therapy::find($therapy->id)))->resolve($as(User::factory()->adult()->create())))->not->toHaveKey('priceLocked')
        ->and((new TherapyResource(Therapy::find($therapy->id)))->resolve($as($client))['priceLocked'])->toBeTrue();
});

test('the group forms validate shareEqually, sharePercentage and per on the request', function () {
    [$counsellor, $group] = plkGroup();

    plkUpdateGroup($this, $counsellor->user, $group, ['shareEqually' => 'sometimes'])->assertStatus(422)->assertJsonValidationErrors('shareEqually');
    plkUpdateGroup($this, $counsellor->user, $group, ['sharePercentage' => 150])->assertStatus(422)->assertJsonValidationErrors('sharePercentage');
    plkUpdateGroup($this, $counsellor->user, $group, ['sharePercentage' => 'lots'])->assertStatus(422)->assertJsonValidationErrors('sharePercentage');
    plkUpdateGroup($this, $counsellor->user, $group, ['per' => 'PER_WEEK'])->assertStatus(422)->assertJsonValidationErrors('per');

    $this->actingAs($counsellor->user)->postJson(route('group.therapies.create'), [
        'name' => 'plk new', 'about' => 'x', 'anonymous' => false, 'allowInPerson' => false, 'allowAnyone' => false, 'public' => false,
        'sessionType' => 'ONCE', 'paymentType' => 'PAID', 'per' => 'PER_THERAPY', 'amount' => 100, 'currency' => 'GHS',
        'shareEqually' => 'yes', 'sharePercentage' => -5,
    ])->assertStatus(422)->assertJsonValidationErrors(['shareEqually', 'sharePercentage']);

    plkUpdateGroup($this, $counsellor->user, $group, ['shareEqually' => false, 'sharePercentage' => 60])->assertSuccessful();
    expect($group->fresh()->payment_data)->toMatchArray(['shareEqually' => false, 'sharePercentage' => 60]);
});

test('a session that has been paid for can\'t be switched between paid and free; an unpaid one can', function () {
    [, $counsellor, $therapy] = plkTherapy();
    $paid = plkSession($therapy, $counsellor);
    $unpaid = plkSession($therapy, $counsellor, ['start_time' => now()->addDays(3), 'end_time' => now()->addDays(3)->addHour()]);
    plkPaid($paid);

    $update = fn (Session $session, array $body) => $this->actingAs($counsellor->user)->patchJson(route('api.sessions.update', ['sessionId' => $session->id]), $body);

    $update($paid, ['paymentType' => 'FREE'])->assertStatus(422)->assertJsonPath('message', __('sessions.payment_type_locked'));
    expect($paid->fresh()->payment_type)->toBe('PAID');

    // The stored value resent with another change is fine.
    $update($paid, ['paymentType' => 'PAID', 'name' => 'plk renamed session'])->assertSuccessful();

    $update($unpaid, ['paymentType' => 'FREE'])->assertSuccessful();
    expect($unpaid->fresh()->payment_type)->toBe('FREE');
});

test('an ended therapy is still refused for having ended, not for its price', function () {
    [$client, , $therapy] = plkTherapy();
    $therapy->update(['status' => TherapyStatusEnum::ended->value]);

    plkUpdateTherapy($this, $client, $therapy, ['amount' => 150])->assertStatus(422)->assertJsonPath('message', 'You cannot update a therapy which has ended.');
});
