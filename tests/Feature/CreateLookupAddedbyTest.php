<?php

// SCRUM-508: the picker's "add" creates a case, language, religion or profession on behalf of the counsellor profile
// it is used from (addedbyType=Counsellor). EnsureAddedbyIsValidAction refuses naming someone else's profile.

use App\Models\Counsellor;
use App\Models\Language;
use App\Models\Profession;
use App\Models\Religion;
use App\Models\TherapyCase;
use App\Models\User;

function claCounsellor(): Counsellor
{
    return Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
}

dataset('claLookups', [
    'case' => ['therapy-cases.create', TherapyCase::class],
    'language' => ['languages.create', Language::class],
    'religion' => ['religions.create', Religion::class],
    'profession' => ['professions.create', Profession::class],
]);

test('a counsellor cannot add one in another counsellor\'s name', function (string $route, string $model) {
    $mine = claCounsellor();
    $theirs = claCounsellor();
    $name = 'Cla '.uniqid();

    $response = $this->actingAs($mine->user)->postJson(route($route), [
        'name' => $name,
        'addedbyType' => 'Counsellor',
        'addedbyId' => $theirs->id,
    ]);

    $response->assertUnprocessable();
    expect($model::query()->where('name', $name)->exists())->toBeFalse();
})->with('claLookups');

test('a counsellor can add one in their own name', function (string $route, string $model) {
    $mine = claCounsellor();
    $name = 'Cla '.uniqid();

    $this->actingAs($mine->user)->postJson(route($route), [
        'name' => $name,
        'addedbyType' => 'Counsellor',
        'addedbyId' => $mine->id,
    ])->assertOk()->assertJsonPath('status', true);

    $created = $model::query()->where('name', $name)->first();
    expect($created)->not->toBeNull()
        ->and($created->addedby_type)->toBe(Counsellor::class)
        ->and($created->addedby_id)->toBe($mine->id);
})->with('claLookups');
