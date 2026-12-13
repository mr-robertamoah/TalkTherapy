<?php

// SCRUM-508: the counsellor's preferences dialog sends its cases, languages and religions as they stand -- a list
// that's sent replaces the saved one (an empty one clears it); a list that isn't sent is left alone.

use App\Models\Counsellor;
use App\Models\Language;
use App\Models\Religion;
use App\Models\TherapyCase;
use App\Models\User;

function cpuCounsellor(): Counsellor
{
    return Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
}

function cpuCase(): TherapyCase
{
    return TherapyCase::query()->create(['name' => 'Case '.uniqid()]);
}

function cpuLanguage(): Language
{
    return Language::query()->create(['name' => 'Language '.uniqid()]);
}

function cpuReligion(): Religion
{
    return Religion::query()->create(['name' => 'Religion '.uniqid()]);
}

test('a sent list replaces the saved one, and an empty one clears it', function () {
    $counsellor = cpuCounsellor();
    [$keep, $drop, $add] = [cpuCase(), cpuCase(), cpuCase()];
    $language = cpuLanguage();
    $religion = cpuReligion();
    $counsellor->cases()->sync([$keep->id, $drop->id]);
    $counsellor->languages()->sync([$language->id]);
    $counsellor->religions()->sync([$religion->id]);

    $this->actingAs($counsellor->user)
        ->post(route('counsellor.update', ['counsellorId' => $counsellor->id]), [
            'selectedCases' => [$keep->id, $add->id],
            'selectedLanguages' => [],
            'selectedReligions' => [$religion->id],
        ])
        ->assertSessionHasNoErrors();

    $counsellor->refresh();
    expect($counsellor->cases->pluck('id')->sort()->values()->all())->toBe(collect([$keep->id, $add->id])->sort()->values()->all())
        ->and($counsellor->languages)->toHaveCount(0)
        ->and($counsellor->religions->pluck('id')->all())->toBe([$religion->id]);
});

test('the other edit dialogs, which send no lists, leave them alone', function () {
    $counsellor = cpuCounsellor();
    $case = cpuCase();
    $language = cpuLanguage();
    $counsellor->cases()->sync([$case->id]);
    $counsellor->languages()->sync([$language->id]);

    $this->actingAs($counsellor->user)
        ->post(route('counsellor.update', ['counsellorId' => $counsellor->id]), ['about' => 'I listen.'])
        ->assertSessionHasNoErrors();

    $counsellor->refresh();
    expect($counsellor->cases->pluck('id')->all())->toBe([$case->id])
        ->and($counsellor->languages->pluck('id')->all())->toBe([$language->id]);
});

test('someone else cannot clear a counsellor\'s lists', function () {
    $counsellor = cpuCounsellor();
    $case = cpuCase();
    $counsellor->cases()->sync([$case->id]);
    $stranger = cpuCounsellor()->user;

    $this->actingAs($stranger)->from('/profile')
        ->post(route('counsellor.update', ['counsellorId' => $counsellor->id]), ['selectedCases' => []])
        ->assertSessionHasErrors('alert');

    expect($counsellor->fresh()->cases->pluck('id')->all())->toBe([$case->id]);
});

test('an unknown id in a list is refused under that list, and nothing changes', function (string $field) {
    $counsellor = cpuCounsellor();
    $case = cpuCase();
    $language = cpuLanguage();
    $religion = cpuReligion();
    $counsellor->cases()->sync([$case->id]);
    $counsellor->languages()->sync([$language->id]);
    $counsellor->religions()->sync([$religion->id]);

    $this->actingAs($counsellor->user)->from('/profile')
        ->post(route('counsellor.update', ['counsellorId' => $counsellor->id]), [
            'selectedCases' => [$case->id],
            'selectedLanguages' => [$language->id],
            'selectedReligions' => [$religion->id],
            $field => [999999999],
            'about' => 'Changed',
        ])
        ->assertSessionHasErrors("{$field}.0");

    $counsellor->refresh();
    expect($counsellor->cases->pluck('id')->all())->toBe([$case->id])
        ->and($counsellor->languages->pluck('id')->all())->toBe([$language->id])
        ->and($counsellor->religions->pluck('id')->all())->toBe([$religion->id])
        ->and($counsellor->about)->not->toBe('Changed');
})->with(['selectedCases', 'selectedLanguages', 'selectedReligions']);

test('a repeated or non-numeric id is refused', function () {
    $counsellor = cpuCounsellor();
    $case = cpuCase();

    $this->actingAs($counsellor->user)->from('/profile')
        ->post(route('counsellor.update', ['counsellorId' => $counsellor->id]), [
            'selectedCases' => [$case->id, $case->id],
            'selectedLanguages' => ['abc'],
        ])
        ->assertSessionHasErrors(['selectedCases.0', 'selectedLanguages.0']);

    expect($counsellor->fresh()->cases)->toHaveCount(0);
});
