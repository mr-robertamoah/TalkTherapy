<?php

use App\Enums\SessionStatusEnum;
use App\Enums\TherapyPaymentTypeEnum;
use App\Enums\TherapySessionTypeEnum;
use App\Models\GroupTherapy;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\User;

// SCRUM-517: the merged therapy forms show each server error under the field it names -- the Payment Type field reads
// `paymentType` (it used to read `sessionType`). These pin the keys the four submits get back, and that what locks
// once a session has been held stays locked on the server whatever the form sends.

function therapyFormErrorsInertiaHeaders(): array
{
    return ['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'text/html, application/xhtml+xml'];
}

function therapyFormErrorsCreatePayload(array $overrides = []): array
{
    return [
        'name' => 'My therapy',
        'backgroundStory' => 'Some background.',
        'anonymous' => 0,
        'allowInPerson' => 0,
        'public' => 1,
        'sessionType' => TherapySessionTypeEnum::once->value,
        'paymentType' => TherapyPaymentTypeEnum::free->value,
        'maxSessions' => 1,
        ...$overrides,
    ];
}

test('creating a therapy with a bad payment type answers with a paymentType field error', function () {
    $user = User::factory()->adult()->create();

    $this->actingAs($user)
        ->postJson(route('api.therapies.create'), therapyFormErrorsCreatePayload(['paymentType' => 'BARTER']))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['paymentType'])
        ->assertJsonMissingValidationErrors(['sessionType']);

    expect(Therapy::where('name', 'My therapy')->exists())->toBeFalse();
});

test('creating a group therapy with a bad payment type answers with a paymentType field error', function () {
    $user = User::factory()->adult()->create();
    $payload = therapyFormErrorsCreatePayload(['paymentType' => 'BARTER', 'about' => 'About us.', 'allowAnyone' => 0]);
    unset($payload['backgroundStory']);

    $this->actingAs($user)
        ->postJson(route('group.therapies.create'), $payload)
        ->assertStatus(422)
        ->assertJsonValidationErrors(['paymentType'])
        ->assertJsonMissingValidationErrors(['sessionType']);

    expect(GroupTherapy::where('name', 'My therapy')->exists())->toBeFalse();
});

test('editing a therapy with a bad payment type redirects back with a paymentType error', function () {
    $owner = User::factory()->adult()->create();
    $therapy = Therapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $owner->id, 'name' => 'Original']);

    $this->actingAs($owner)->withHeaders(therapyFormErrorsInertiaHeaders())
        ->from('/therapies/'.$therapy->id)
        ->patch(route('therapies.update', ['therapyId' => $therapy->id]), ['name' => 'Renamed', 'paymentType' => 'BARTER'])
        ->assertRedirect('/therapies/'.$therapy->id)
        ->assertSessionHasErrors(['paymentType'])
        ->assertSessionDoesntHaveErrors(['sessionType']);

    expect($therapy->fresh()->name)->toBe('Original');
});

test('editing a group therapy with a bad payment type redirects back with a paymentType error', function () {
    $owner = User::factory()->adult()->create();
    $group = GroupTherapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $owner->id, 'name' => 'Original']);

    $this->actingAs($owner)->withHeaders(therapyFormErrorsInertiaHeaders())
        ->from('/group-therapies/'.$group->id)
        ->patch(route('group.therapies.update', ['groupTherapyId' => $group->id]), ['name' => 'Renamed', 'paymentType' => 'BARTER'])
        ->assertRedirect('/group-therapies/'.$group->id)
        ->assertSessionHasErrors(['paymentType'])
        ->assertSessionDoesntHaveErrors(['sessionType']);

    expect($group->fresh()->name)->toBe('Original');
});

test('after a held session an edit cannot change the payment or session type', function (array $change) {
    $owner = User::factory()->adult()->create();
    $therapy = Therapy::factory()->create([
        'addedby_type' => User::class,
        'addedby_id' => $owner->id,
        'name' => 'Original',
        'payment_type' => TherapyPaymentTypeEnum::free->value,
        'session_type' => TherapySessionTypeEnum::periodic->value,
        'max_sessions' => 5,
        'public' => true,
    ]);
    Session::factory()->create([
        'for_id' => $therapy->id,
        'for_type' => Therapy::class,
        'status' => SessionStatusEnum::held->value,
    ]);

    $this->actingAs($owner)->withHeaders(therapyFormErrorsInertiaHeaders())
        ->from('/therapies/'.$therapy->id)
        ->patch(route('therapies.update', ['therapyId' => $therapy->id]), ['name' => 'Renamed', ...$change])
        ->assertRedirect('/therapies/'.$therapy->id)
        ->assertSessionHasErrors('alert');

    $therapy->refresh();
    expect($therapy->name)->toBe('Original')
        ->and($therapy->payment_type)->toBe(TherapyPaymentTypeEnum::free->value)
        ->and($therapy->session_type)->toBe(TherapySessionTypeEnum::periodic->value);
})->with([
    'payment type' => [['paymentType' => TherapyPaymentTypeEnum::paid->value, 'amount' => 10, 'currency' => 'GHS', 'per' => 'PER_SESSION', 'public' => false]],
    'session type' => [['sessionType' => TherapySessionTypeEnum::once->value]],
]);
