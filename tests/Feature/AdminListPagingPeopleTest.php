<?php

use App\Enums\AdministratorTypeEnum;
use App\Enums\OrganizationCounsellorStatusEnum;
use App\Enums\RequestStatusEnum;
use App\Enums\RequestTypeEnum;
use App\Enums\SuspensionScopeEnum;
use App\Models\Administrator;
use App\Models\Counsellor;
use App\Models\Guardianship;
use App\Models\Organization;
use App\Models\OrganizationCounsellor;
use App\Models\Report;
use App\Models\Request as RequestModel;
use App\Models\Suspension;
use App\Models\Therapy;
use App\Models\User;
use App\Support\AdminListFilters;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;

// SCRUM-555: admin lists 2/2 -- People: users, counsellors, counsellor verification (requests and renewals) and
// organisations, each paged (20) and filtered in the URL on its page (AdminListFilters). Helpers are file-local and
// alpp-prefixed (--parallel).

beforeEach(fn () => Notification::fake());

function alppAdmin(bool $super = true): User
{
    return User::factory()->adult()->has(Administrator::factory()->state([
        'type' => $super ? AdministratorTypeEnum::super->value : AdministratorTypeEnum::normal->value,
    ]))->create(['email_verified_at' => now()]);
}

function alppList($response, string $prop): array
{
    return json_decode(json_encode($response->assertOk()->viewData('page')['props'][$prop]), true);
}

function alppIds(array $list): array
{
    return collect($list['data'])->pluck('id')->all();
}

function alppCounsellor(array $attributes = [], array $user = []): Counsellor
{
    return Counsellor::factory()->create(['user_id' => User::factory()->adult()->create($user)->id, ...$attributes]);
}

// An account suspension in force over $person, from a report by $reporter.
function alppSuspend(User $person, SuspensionScopeEnum $scope = SuspensionScopeEnum::account, ?User $reporter = null): Suspension
{
    $therapy = Therapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => ($reporter ?? User::factory()->adult()->create())->id]);
    $report = new Report(['description' => 'Seeded.']);
    $report->addedby()->associate($reporter ?? $therapy->addedby);
    $report->reportable()->associate($therapy);
    $report->save();

    return Suspension::query()->forceCreate([
        'user_id' => $person->id, 'report_id' => $report->id, 'scope' => $scope->value, 'public_reason' => 'Conduct',
        'starts_at' => now()->subMinute(), 'ends_at' => now()->addDay(),
    ]);
}

function alppVerificationRequest(Counsellor $counsellor, string $status = 'PENDING', $at = null): RequestModel
{
    $request = new RequestModel(['type' => RequestTypeEnum::counsellor->value, 'status' => $status, 'data' => []]);
    $request->from()->associate($counsellor);
    $request->for()->associate($counsellor);
    $request->save();
    if ($at) {
        $request->forceFill(['created_at' => $at, 'updated_at' => $at])->saveQuietly();
    }

    return $request;
}

test('an option default is in force without being asked for, isn\'t echoed, and travels with the list', function () {
    $list = AdminListFilters::fromRequest(Request::create('/'), statuses: ['PENDING' => 'Pending', 'all' => 'All'], defaults: ['status' => 'PENDING']);
    expect($list->status)->toBe('PENDING')
        ->and($list->filters())->toBe([])
        ->and($list->toProp(new LengthAwarePaginator([], 0, 20))['defaults'])->toEqual((object) ['status' => 'PENDING']);

    $asked = AdminListFilters::fromRequest(Request::create('/', 'GET', ['status' => 'all']), statuses: ['PENDING' => 'Pending', 'all' => 'All'], defaults: ['status' => 'PENDING']);
    expect($asked->status)->toBe('all')->and($asked->filters())->toBe(['status' => 'all']);

    // A bad value falls back to the default; a default that isn't a choice is a mistake in the code.
    expect(AdminListFilters::fromRequest(Request::create('/', 'GET', ['status' => 'NOPE']), statuses: ['PENDING' => 'Pending'], defaults: ['status' => 'PENDING'])->status)->toBe('PENDING')
        ->and(fn () => AdminListFilters::fromRequest(Request::create('/'), statuses: ['PENDING' => 'Pending'], defaults: ['status' => 'NOPE']))->toThrow(InvalidArgumentException::class);
});

test('users are 20 a page in the URL, newest first, and the admin.users JSON route is gone', function () {
    $admin = alppAdmin();
    $users = User::factory()->adult()->count(AdminListFilters::PER_PAGE + 1)->create();

    $first = alppList($this->actingAs($admin)->get(route('administrator.users')), 'users');
    expect($first['data'])->toHaveCount(20)
        ->and($first['meta']['last_page'])->toBe(2)
        ->and($first['data'][0]['id'])->toBe($users->last()->id)
        ->and($first['pageName'])->toBe('page')
        ->and(alppIds(alppList($this->get(route('administrator.users', ['page' => 2])), 'users')))->not->toContain($admin->id)
        ->and(Route::has('admin.users'))->toBeFalse();
});

test('users filter by role, verified email and age, and bad values are ignored', function () {
    $viewer = alppAdmin();
    $admin = alppAdmin(super: false);
    $counsellor = alppCounsellor()->user;
    $plain = User::factory()->adult()->create(['email_verified_at' => null]);
    $minor = User::factory()->create(['dob' => now()->subYears(15)->toDateString(), 'email_verified_at' => now()]);
    $ids = fn (array $query) => alppIds(alppList($this->actingAs($viewer)->get(route('administrator.users', $query)), 'users'));

    expect($ids(['role' => 'admin']))->toBe([$admin->id])
        ->and($ids(['role' => 'counsellor']))->toBe([$counsellor->id])
        ->and($ids(['role' => 'user']))->toEqualCanonicalizing([$plain->id, $minor->id])
        ->and($ids(['verified' => 'no']))->toBe([$plain->id])
        ->and($ids(['minor' => 'yes']))->toBe([$minor->id])
        ->and($ids(['minor' => 'no']))->not->toContain($minor->id)
        ->and($ids(['role' => 'nope', 'verified' => ['x']]))->toHaveCount(4);

    $list = alppList($this->get(route('administrator.users', ['role' => 'user', 'minor' => 'yes', 'suspended' => 'maybe'])), 'users');
    expect($list['filters'])->toBe(['role' => 'user', 'minor' => 'yes'])
        ->and(array_keys($list['options']))->toBe(['role', 'verified', 'suspended', 'minor']);
});

// SCRUM-555 (security review): a suspension the viewer is involved in doesn't count -- the ward reads as not suspended.
test('a suspension the viewer is involved in doesn\'t count in the suspended filter', function () {
    $viewer = alppAdmin();
    $suspended = User::factory()->adult()->create();
    alppSuspend($suspended);
    // The viewer's ward: they are involved in this one.
    $ward = User::factory()->create(['dob' => now()->subYears(15)->toDateString()]);
    Guardianship::query()->forceCreate(['guardian_id' => $viewer->id, 'ward_id' => $ward->id]);
    alppSuspend($ward);
    $free = User::factory()->adult()->create();
    $ids = fn (string $value) => alppIds(alppList($this->actingAs($viewer)->get(route('administrator.users', ['suspended' => $value])), 'users'));

    expect($ids('yes'))->toBe([$suspended->id])
        ->and($ids('no'))->toContain($free->id)->toContain($ward->id)->not->toContain($suspended->id);
});

test('counsellors are 20 a page and filter by verification, suspension and organisation; the payouts typeahead JSON stays', function () {
    $admin = alppAdmin();
    foreach (range(1, AdminListFilters::PER_PAGE) as $i) {
        alppCounsellor(['verified_at' => now()->subMonth(), 'verification_expires_at' => now()->addYear()]);
    }
    $unverified = alppCounsellor(['verified_at' => null, 'verification_expires_at' => null]);
    $lapsed = alppCounsellor(['verified_at' => now()->subYears(2), 'verification_expires_at' => now()->subDay()]);
    $revoked = alppCounsellor(['verified_at' => now()->subYear(), 'verification_expires_at' => now()->addYear(), 'verification_revoked_at' => now()]);
    $suspended = alppCounsellor(['verified_at' => now()->subMonth(), 'verification_expires_at' => now()->addYear()]);
    alppSuspend($suspended->user, SuspensionScopeEnum::counsellor);
    $affiliated = alppCounsellor(['verified_at' => now()->subMonth(), 'verification_expires_at' => now()->addYear()], ['firstName' => 'Affiliatedname']);
    OrganizationCounsellor::factory()->create(['organization_id' => Organization::factory()->create()->id, 'counsellor_id' => $affiliated->id, 'status' => OrganizationCounsellorStatusEnum::active->value]);
    $ids = fn (array $query = []) => alppIds(alppList($this->actingAs($admin)->get(route('administrator.counsellors', $query)), 'counsellors'));

    $first = alppList($this->actingAs($admin)->get(route('administrator.counsellors')), 'counsellors');
    expect($first['data'])->toHaveCount(20)
        ->and($first['meta']['total'])->toBe(25)
        ->and($first['data'][0]['id'])->toBe($affiliated->id)
        ->and($ids(['verification' => 'unverified']))->toBe([$unverified->id])
        ->and($ids(['verification' => 'lapsed']))->toBe([$lapsed->id])
        ->and($ids(['verification' => 'revoked']))->toBe([$revoked->id])
        ->and($ids(['verification' => 'verified']))->not->toContain($lapsed->id)->not->toContain($revoked->id)->not->toContain($unverified->id)
        ->and($ids(['suspended' => 'yes']))->toBe([$suspended->id])
        ->and($ids(['suspended' => 'no']))->not->toContain($suspended->id)
        ->and($ids(['organisation' => 'yes']))->toBe([$affiliated->id])
        ->and($ids(['organisation' => 'yes', 'search' => 'Nobody']))->toBe([])
        ->and($ids(['search' => 'Affiliatedname']))->toBe([$affiliated->id]);

    $this->getJson(route('admin.counsellors', ['filterType' => 'name', 'filterValue' => 'Affiliatedname']))->assertOk()->assertJsonPath('data.0.id', $affiliated->id);
});

test('verification requests open on the pending ones, 20 a page, with every status, "all" and the day sent; their JSON route is gone', function () {
    $admin = alppAdmin();
    $counsellor = alppCounsellor(['verified_at' => null]);
    foreach (range(1, AdminListFilters::PER_PAGE + 1) as $i) {
        alppVerificationRequest($counsellor, at: now()->subDays($i));
    }
    $rejected = alppVerificationRequest($counsellor, RequestStatusEnum::rejected->value, '2026-01-10 12:00:00');
    $list = fn (array $query = []) => alppList($this->actingAs($admin)->get(route('administrator.counsellor_verification', $query)), 'requests');

    $pending = $list();
    expect($pending['data'])->toHaveCount(20)
        ->and($pending['meta']['total'])->toBe(21)
        ->and($pending['filters'])->toBe([])
        ->and($pending['defaults'])->toBe(['status' => 'PENDING'])
        ->and(collect($pending['options']['status'])->pluck('value')->all())->toBe([...RequestStatusEnum::values(), 'all'])
        ->and(alppIds($list(['status' => 'REJECTED'])))->toBe([$rejected->id])
        ->and($list(['status' => 'all'])['meta']['total'])->toBe(22)
        ->and(alppIds($list(['status' => 'all', 'from' => '2026-01-10', 'to' => '2026-01-10'])))->toBe([$rejected->id])
        ->and($this->get(route('administrator.counsellor_verification'))->viewData('page')['props']['renewals'])->toBeNull()
        ->and(Route::has('admin.verification.requests'))->toBeFalse();
});

test('renewals are paged on renewals_page with their own state, only on their tab, and their JSON route is gone', function () {
    $admin = alppAdmin();
    foreach (range(1, AdminListFilters::PER_PAGE + 1) as $i) {
        alppCounsellor(['verified_at' => now()->subYear(), 'verification_expires_at' => now()->addDays(5)]);
    }
    $ended = alppCounsellor(['verified_at' => now()->subYears(2), 'verification_expires_at' => now()->subDay()]);
    $props = fn (array $query) => $this->actingAs($admin)->get(route('administrator.counsellor_verification', ['view' => 'renewals', ...$query]))->assertOk()->viewData('page')['props'];

    $due = json_decode(json_encode($props([])['renewals']), true);
    expect($due['data'])->toHaveCount(20)
        ->and($due['pageName'])->toBe('renewals_page')
        ->and($due['defaults'])->toBe(['state' => 'due'])
        ->and(json_decode(json_encode($props(['renewals_page' => 2])['renewals']), true)['data'])->toHaveCount(1)
        ->and(alppIds(json_decode(json_encode($props(['renewals_state' => 'ended'])['renewals']), true)))->toBe([$ended->id])
        ->and($props([])['requests'])->toBeNull()
        ->and(Route::has('admin.counsellors.verification.renewals'))->toBeFalse();
});

test('organisations are 20 a page and filter by verification status', function () {
    $admin = alppAdmin();
    Organization::factory()->count(AdminListFilters::PER_PAGE)->create(['verified_at' => now()]);
    $unverified = Organization::factory()->create(['verified_at' => null]);
    $list = fn (array $query = []) => alppList($this->actingAs($admin)->get(route('administrator.organizations', $query)), 'organizations');

    expect($list()['data'])->toHaveCount(20)
        ->and($list()['meta']['last_page'])->toBe(2)
        ->and(alppIds($list(['status' => 'unverified'])))->toBe([$unverified->id])
        ->and($list(['status' => 'verified'])['meta']['total'])->toBe(20)
        ->and($list(['status' => 'all'])['meta']['total'])->toBe(21);
});
