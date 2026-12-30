<?php

use App\Enums\AdministratorTypeEnum;
use App\Models\Administrator;
use App\Models\Counsellor;
use App\Models\Guardianship;
use App\Models\Report;
use App\Models\Suspension;
use App\Models\User;
use Illuminate\Support\Facades\DB;

// SCRUM-575 (SCRUM-573 M2): the account setup people picker -- super administrators only, at most 10 matches, never
// the searcher or a closed account, role filters, and never a date of birth or email in the answer. Helpers are
// file-local and app2-prefixed (--parallel).

function app2Admin(string $type = 'SUPER', array $attributes = []): User
{
    return User::factory()->adult()
        ->has(Administrator::factory()->state(['type' => $type === 'SUPER' ? AdministratorTypeEnum::super->value : AdministratorTypeEnum::normal->value]))
        ->create($attributes);
}

function app2Person(string $first, array $attributes = []): User
{
    return User::factory()->adult()->create(['firstName' => $first, 'lastName' => 'Pickable', ...$attributes]);
}

function app2Search(User $as, string $search, ?string $role = null)
{
    return test()->actingAs($as)->getJson(route('admin.account_setup.people', array_filter(['search' => $search, 'role' => $role])));
}

function app2Ids($response): array
{
    return collect($response->json('data'))->pluck('id')->sort()->values()->all();
}

function app2Suspend(User $user, string $scope = 'account'): void
{
    $report = new Report(['description' => 'x', 'data' => []]);
    $report->addedby()->associate(User::factory()->create());
    $report->save();
    Suspension::create(['user_id' => $user->id, 'report_id' => $report->id, 'scope' => $scope, 'starts_at' => now(), 'public_reason' => 'For the test.']);
}

test('an ordinary administrator is refused with a 403', function () {
    app2Person('Zelda');

    app2Search(app2Admin('NORMAL'), 'Zelda')->assertForbidden();
});

test('someone who is not an administrator is refused with a 403', function () {
    app2Person('Zelda');

    app2Search(User::factory()->adult()->create(), 'Zelda')->assertForbidden();
});

test('a guest is refused', function () {
    $this->getJson(route('admin.account_setup.people', ['search' => 'Zelda']))->assertUnauthorized();
});

test('an ordinary administrator is refused before the role is validated', function () {
    app2Search(app2Admin('NORMAL'), 'Zelda', 'nonsense')->assertForbidden();
});

test('an unknown role filter is refused', function () {
    app2Search(app2Admin(), 'Zelda', 'nonsense')->assertUnprocessable()->assertJsonValidationErrors('role');
});

test('fewer than two characters searches nothing', function () {
    app2Person('Zelda');
    $admin = app2Admin();

    app2Search($admin, 'Z')->assertOk()->assertExactJson(['data' => []]);
    app2Search($admin, ' Z ')->assertOk()->assertExactJson(['data' => []]);
    app2Search($admin, '')->assertOk()->assertExactJson(['data' => []]);
});

test('more than 100 characters is refused', function () {
    app2Search(app2Admin(), str_repeat('a', 101))->assertUnprocessable();
});

test('it returns at most 10 matches', function () {
    foreach (range(1, 12) as $i) {
        app2Person("Capped{$i}");
    }

    expect(app2Search(app2Admin(), 'Capped')->assertOk()->json('data'))->toHaveCount(10);
});

test('it never returns the searcher or a closed account', function () {
    $admin = app2Admin('SUPER', ['firstName' => 'Selfie']);
    $open = app2Person('Selfie');
    $closed = app2Person('Selfie');
    $closed->delete();

    expect(app2Ids(app2Search($admin, 'Selfie')))->toBe([$open->id]);
});

test('it matches by name, username and email', function () {
    $admin = app2Admin();
    $byName = app2Person('Quillon');
    $byUsername = app2Person('Other', ['username' => 'quillon_handle']);
    $byEmail = app2Person('Another', ['email' => 'quillon@example.test']);
    app2Person('Unrelated');

    expect(app2Ids(app2Search($admin, 'quillon')))->toBe(collect([$byName->id, $byUsername->id, $byEmail->id])->sort()->values()->all());
});

test('each match has only id, name, username, role, age band, whether an invite is pending and whether the date of birth is verified -- never the date of birth or email', function () {
    $person = app2Person('Privata', ['email' => 'privata-secret@example.test', 'dob' => '1990-04-12']);

    $response = app2Search(app2Admin(), 'privata-secret')->assertOk();

    expect($response->json('data'))->toBe([[
        'id' => $person->id,
        'name' => $person->name,
        'username' => $person->username,
        'role' => 'user',
        'age_band' => 'adult',
        // SCRUM-576: whether they are still waiting to use an invite (the yes/no only).
        'invite_pending' => false,
        'dob_verified' => false,
    ]]);
    expect($response->getContent())
        ->not->toContain('privata-secret@example.test')
        ->not->toContain('1990')
        ->not->toContain('"dob"')
        ->not->toContain('email');
});

test('the role and age band labels', function () {
    $admin = app2Admin();
    $adminMatch = app2Admin('NORMAL', ['firstName' => 'Labelled']);
    $counsellor = app2Person('Labelled');
    Counsellor::factory()->create(['user_id' => $counsellor->id]);
    $guardian = app2Person('Labelled');
    $ward = app2Person('Labelled', ['dob' => now()->subYears(12)->toDateString()]);
    Guardianship::create(['guardian_id' => $guardian->id, 'ward_id' => $ward->id]);
    $noDob = app2Person('Labelled', ['dob' => null]);

    $rows = collect(app2Search($admin, 'Labelled')->json('data'))->keyBy('id');

    expect($rows[$adminMatch->id])->toMatchArray(['role' => 'admin', 'age_band' => 'adult'])
        ->and($rows[$counsellor->id])->toMatchArray(['role' => 'counsellor', 'age_band' => 'adult'])
        ->and($rows[$guardian->id])->toMatchArray(['role' => 'guardian', 'age_band' => 'adult'])
        ->and($rows[$ward->id])->toMatchArray(['role' => 'user', 'age_band' => 'minor'])
        ->and($rows[$noDob->id])->toMatchArray(['role' => 'user', 'age_band' => 'no_dob']);
});

test('the adult filter keeps only people 18 or over with a date of birth', function () {
    $adult = app2Person('Filtered');
    app2Person('Filtered', ['dob' => now()->subYears(15)->toDateString()]);
    app2Person('Filtered', ['dob' => null]);

    expect(app2Ids(app2Search(app2Admin(), 'Filtered', 'adult')))->toBe([$adult->id]);
});

test('the minor filter keeps under-18s and people with no date of birth, never an administrator', function () {
    app2Person('Filtered');
    $minor = app2Person('Filtered', ['dob' => now()->subYears(15)->toDateString()]);
    $noDob = app2Person('Filtered', ['dob' => null]);
    app2Admin('NORMAL', ['firstName' => 'Filtered', 'dob' => null]);

    expect(app2Ids(app2Search(app2Admin(), 'Filtered', 'minor')))->toBe(collect([$minor->id, $noDob->id])->sort()->values()->all());
});

test('the counsellor candidate filter keeps adults who are not counsellors, administrators or suspended', function () {
    $candidate = app2Person('Filtered');
    app2Admin('NORMAL', ['firstName' => 'Filtered']);
    Counsellor::factory()->create(['user_id' => app2Person('Filtered')->id]);
    $deletedCounsellor = Counsellor::factory()->create(['user_id' => app2Person('Filtered')->id]);
    $deletedCounsellor->delete();
    app2Person('Filtered', ['dob' => now()->subYears(15)->toDateString()]);
    app2Person('Filtered', ['dob' => null]);
    app2Suspend(app2Person('Filtered'));
    app2Suspend(app2Person('Filtered'), 'counsellor');

    expect(app2Ids(app2Search(app2Admin(), 'Filtered', 'counsellor_candidate')))->toBe([$candidate->id]);
});

test('the any filter keeps everyone who matches', function () {
    app2Person('Filtered');
    app2Person('Filtered', ['dob' => null]);

    expect(app2Search(app2Admin(), 'Filtered', 'any')->json('data'))->toHaveCount(2);
});

test('the guardian candidate filter keeps adults who are not administrators or account-suspended', function () {
    $adult = app2Person('Filtered');
    $counsellor = app2Person('Filtered');
    Counsellor::factory()->create(['user_id' => $counsellor->id]);
    $counsellorSuspended = app2Person('Filtered');
    app2Suspend($counsellorSuspended, 'counsellor');
    $unverified = app2Person('Filtered', ['email_verified_at' => null]);
    app2Admin('NORMAL', ['firstName' => 'Filtered']);
    app2Person('Filtered', ['dob' => now()->subYears(15)->toDateString()]);
    app2Person('Filtered', ['dob' => null]);
    app2Suspend(app2Person('Filtered'));

    expect(app2Ids(app2Search(app2Admin(), 'Filtered', 'guardian_candidate')))
        ->toBe(collect([$adult->id, $counsellor->id, $counsellorSuspended->id, $unverified->id])->sort()->values()->all());
});

test('an administrator who is also a counsellor is labelled admin', function () {
    $both = app2Admin('NORMAL', ['firstName' => 'Doubled']);
    Counsellor::factory()->create(['user_id' => $both->id]);

    expect(app2Search(app2Admin(), 'Doubled')->json('data.0.role'))->toBe('admin');
});

test('a guardian whose only ward has closed their account is not labelled guardian', function () {
    $guardian = app2Person('Orphaned');
    $ward = app2Person('Ward', ['dob' => now()->subYears(12)->toDateString()]);
    Guardianship::create(['guardian_id' => $guardian->id, 'ward_id' => $ward->id]);
    $ward->delete();

    expect(app2Search(app2Admin(), 'Orphaned')->json('data.0.role'))->toBe('user');
});

test('ten results are read with one query on users', function () {
    foreach (range(1, 10) as $i) {
        app2Person("Counted{$i}");
    }
    $this->actingAs(app2Admin());
    $queries = function (string $search, int $expected) {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson(route('admin.account_setup.people', ['search' => $search]))->assertOk()->assertJsonCount($expected, 'data');
        $log = collect(DB::getQueryLog())->pluck('query');
        DB::disableQueryLog();

        return $log;
    };

    // A first request records the visit (middleware), so both measured ones run the same request-level queries.
    $queries('Counted10', 1);
    $one = $queries('Counted10', 1);
    $ten = $queries('Counted', 10);

    // The search is one query on users (the labels are withExists subqueries), and nothing runs per row.
    expect($ten->filter(fn ($sql) => preg_match('/^select .* from [`"]users[`"]/i', $sql) && str_contains($sql, ' like ')))->toHaveCount(1)
        ->and($ten->count())->toBe($one->count());
});

test('% and _ in the search match literally, not as wildcards', function () {
    $percent = app2Person('Per%cent');
    $underscore = app2Person('Under_score');
    app2Person('Perxcent');
    app2Person('Underxscore');
    $admin = app2Admin();

    expect(app2Ids(app2Search($admin, 'r%c')))->toBe([$percent->id])
        ->and(app2Ids(app2Search($admin, 'r_s')))->toBe([$underscore->id]);
});
