<?php

use App\Enums\AdministratorTypeEnum;
use App\Enums\HelpRequestStatusEnum;
use App\Enums\LicensingAuthorityTypeEnum;
use App\Enums\LicensingTypeEnum;
use App\Enums\RequestStatusEnum;
use App\Enums\RequestTypeEnum;
use App\Enums\SuspensionScopeEnum;
use App\Enums\TherapyStatusEnum;
use App\Models\Administrator;
use App\Models\Counsellor;
use App\Models\HelpRequest;
use App\Models\License;
use App\Models\LicensingAuthority;
use App\Models\Report;
use App\Models\Request as RequestModel;
use App\Models\Session;
use App\Models\Suspension;
use App\Models\Therapy;
use App\Models\User;
use App\Support\AdminInvolvement;
use App\Support\AdminListFilters;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

// SCRUM-555 review fixes: involvement never shows through a filter (suspended, scope, the requests' day range),
// suspensions filtered past 200 aren't capped, the help archive drops the notes, the list pages are throttled and the
// verification requests load each page at once. Helpers are file-local and alpr-prefixed (--parallel).

beforeEach(fn () => Notification::fake());

function alprAdmin(bool $super = true): User
{
    return User::factory()->adult()->has(Administrator::factory()->state([
        'type' => $super ? AdministratorTypeEnum::super->value : AdministratorTypeEnum::normal->value,
    ]))->create(['email_verified_at' => now()]);
}

function alprList($response, string $prop): array
{
    return json_decode(json_encode($response->assertOk()->viewData('page')['props'][$prop]), true);
}

function alprIds(array $list): array
{
    return collect($list['data'])->pluck('id')->all();
}

// A suspension in force over $person, from a report by $reporter (a new adult by default).
function alprSuspend(User $person, ?User $reporter = null, array $attributes = []): Suspension
{
    $reporter ??= User::factory()->adult()->create();
    $report = new Report(['description' => 'Seeded.']);
    $report->addedby()->associate($reporter);
    $report->reportable()->associate(Therapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $reporter->id]));
    $report->save();

    return Suspension::query()->forceCreate([
        'user_id' => $person->id, 'report_id' => $report->id, 'scope' => SuspensionScopeEnum::account->value, 'public_reason' => 'Conduct',
        'starts_at' => now()->subMinute(), 'ends_at' => now()->addDay(), ...$attributes,
    ]);
}

test('a counsellor suspended only through a suspension the viewer is involved in is "not suspended" to them, not missing', function () {
    $viewer = alprAdmin();
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
    alprSuspend($counsellor->user, reporter: $viewer);
    $other = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
    alprSuspend($other->user);
    $ids = fn (array $query) => alprIds(alprList($this->actingAs($viewer)->get(route('administrator.counsellors', $query)), 'counsellors'));

    expect($ids([]))->toContain($counsellor->id)
        ->and($ids(['suspended' => 'yes']))->toBe([$other->id])
        ->and($ids(['suspended' => 'no']))->toContain($counsellor->id)->not->toContain($other->id)
        // Another administrator sees it as it is.
        ->and(alprIds(alprList($this->actingAs(alprAdmin())->get(route('administrator.counsellors', ['suspended' => 'yes'])), 'counsellors')))
        ->toEqualCanonicalizing([$counsellor->id, $other->id]);
});

test('a user suspended only through a suspension the viewer is involved in reads as not suspended, on the row and in the filter', function () {
    $viewer = alprAdmin();
    $person = User::factory()->adult()->create();
    alprSuspend($person, reporter: $viewer);
    $row = fn (User $as, array $query = []) => collect(alprList($this->actingAs($as)->get(route('administrator.users', $query)), 'users')['data'])->firstWhere('id', $person->id);

    expect($row($viewer)['accountSuspended'])->toBeFalse()
        ->and($row($viewer, ['suspended' => 'no']))->not->toBeNull()
        ->and($row($viewer, ['suspended' => 'yes']))->toBeNull()
        ->and($row(alprAdmin())['accountSuspended'])->toBeTrue();

    // With another suspension the viewer isn't part of, the account is suspended to them too.
    alprSuspend($person);
    expect($row($viewer)['accountSuspended'])->toBeTrue()->and($row($viewer, ['suspended' => 'yes']))->not->toBeNull();
});

test('a suspensions scope filter leaves out the ones the viewer is involved in before paging, with no 200 cap', function () {
    $viewer = alprAdmin();
    $report = new Report(['description' => 'Seeded.']);
    $reporter = User::factory()->adult()->create();
    $report->addedby()->associate($reporter);
    $report->reportable()->associate(Therapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $reporter->id]));
    $report->save();
    $people = User::factory()->adult()->count(205)->create();
    Suspension::query()->insert($people->map(fn (User $person) => [
        'user_id' => $person->id, 'report_id' => $report->id, 'scope' => 'counsellor', 'public_reason' => 'Conduct',
        'starts_at' => now()->subMinute(), 'ends_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now(),
    ])->all());
    $involved = alprSuspend(User::factory()->adult()->create(), reporter: $viewer, attributes: ['scope' => 'counsellor']);
    $list = fn (array $query) => alprList($this->actingAs($viewer)->get(route('administrator.suspensions', $query)), 'suspensions');

    $counsellorScope = $list(['scope' => 'counsellor']);
    expect($counsellorScope['meta']['total'])->toBe(205)
        ->and($counsellorScope['data'])->toHaveCount(20)
        ->and($this->get(route('administrator.suspensions', ['scope' => 'counsellor']))->viewData('page')['props']['searchTooMany'])->toBeFalse()
        ->and(alprIds($list(['scope' => 'counsellor', 'page' => 11])))->not->toContain($involved->id)
        ->and($list([])['meta']['total'])->toBe(206);
});

test('the requests queue\'s day range never narrows a safeguarding request the viewer is involved in', function () {
    $viewer = alprAdmin();
    $minor = User::factory()->create(['dob' => now()->subYears(15)->toDateString()]);
    $ownCounsellor = Counsellor::factory()->create(['user_id' => $viewer->id]);
    $therapy = Therapy::factory()->create([
        'addedby_type' => User::class, 'addedby_id' => $minor->id, 'counsellor_id' => $ownCounsellor->id,
        'status' => TherapyStatusEnum::in_session->value, 'anonymous' => false, 'client_was_minor_at_creation' => true,
    ]);
    $request = new RequestModel(['type' => RequestTypeEnum::safeguardingException->value, 'status' => RequestStatusEnum::pending->value,
        'data' => ['reason' => 'Needs to keep going.', 'proposedEndsAt' => now()->addDays(10)->toJSON(), 'wardId' => $minor->id]]);
    // Sent by another of the minor's counsellors: the viewer counsels the minor, so it is masked to them.
    $request->from()->associate(Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]));
    $request->for()->associate($therapy);
    $request->save();
    $request->forceFill(['created_at' => '2026-08-08 08:00:00'])->saveQuietly();
    $ids = fn (array $query) => alprIds(alprList($this->actingAs($viewer)->get(route('administrator.requests', $query)), 'requests'));

    expect($ids(['type' => RequestTypeEnum::safeguardingException->value]))->toBe([$request->id])
        ->and($ids(['from' => '2026-08-08', 'to' => '2026-08-08']))->toBe([])
        ->and(alprIds(alprList($this->actingAs(alprAdmin())->get(route('administrator.requests', ['from' => '2026-08-08', 'to' => '2026-08-08'])), 'requests')))->toBe([$request->id]);
});

test('the help archive leaves out the person\'s note and the closing note', function () {
    $help = new HelpRequest;
    $help->forceFill([
        'user_id' => User::factory()->adult()->create()->id, 'status' => HelpRequestStatusEnum::closed->value, 'note' => 'Private words.',
        'closed_note' => 'Handled by phone.', 'ended_at' => now()->subDays(3),
    ])->save();

    $row = alprList($this->actingAs(alprAdmin())->get(route('administrator.help_requests')), 'archive')['data'][0];
    expect($row['id'])->toBe($help->id)->and($row)->not->toHaveKeys(['note', 'closedNote']);
});

test('the admin list pages are throttled like the admin JSON routes, more loosely where one route reloads several lists', function () {
    $busy = ['administrator.payouts', 'administrator.refund_requests', 'administrator.counsellor_verification', 'administrator.recognition',
        'administrator.help_requests', 'administrator.safeguarding_exceptions', 'administrator.safety_flags'];
    $plain = ['administrator.users', 'administrator.counsellors', 'administrator.requests', 'administrator.suspensions', 'administrator.reports',
        'administrator.content-accesses', 'administrator.therapies', 'administrator.organizations', 'administrator.testimonials',
        'administrator.how_tos', 'administrator.organization_billing', 'administrator.guardianships', 'administrator.account_setup_log',
        'administrator.support_messages', 'administrator.session_end_reviews'];
    $throttles = fn (string $name) => collect(app('router')->getRoutes()->getByName($name)->gatherMiddleware())->filter(fn ($m) => str_starts_with($m, 'throttle:'))->values()->all();

    foreach ($busy as $name) {
        expect($throttles($name))->toBe(["throttle:120,1,{$name}"]);
    }
    foreach ($plain as $name) {
        expect($throttles($name))->toBe(["throttle:60,1,{$name}"]);
    }
});

test('verification requests load the counsellor and both licences for the whole page, not per row', function () {
    $admin = alprAdmin();
    $authority = LicensingAuthority::factory()->create(['name' => 'Board', 'type' => LicensingAuthorityTypeEnum::values()[0], 'license_type' => LicensingTypeEnum::values()[0]]);
    $make = function () use ($authority) {
        $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id, 'verified_at' => null]);
        $licence = License::factory()->create(['licensing_authority_id' => $authority->id, 'for_type' => Counsellor::class, 'for_id' => $counsellor->id]);
        $request = new RequestModel(['type' => RequestTypeEnum::counsellor->value, 'status' => 'PENDING', 'data' => ['nationalIdLicense' => $licence->id, 'otherLicense' => $licence->id]]);
        $request->from()->associate($counsellor);
        $request->for()->associate($counsellor);
        $request->save();
    };
    $queries = function () use ($admin) {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $list = alprList($this->actingAs($admin)->get(route('administrator.counsellor_verification')), 'requests');
        expect($list['data'][0]['nationalIdLicense']['id'])->not->toBeNull()->and($list['data'][0]['counsellor']['username'])->not->toBeNull();

        return count(DB::getQueryLog());
    };

    $make();
    $queries();
    $few = $queries();
    foreach (range(1, 5) as $i) {
        $make();
    }
    expect($queries())->toBe($few);
});

test('the involvement finder is a superset that the exact check narrows, once a request', function () {
    $viewer = alprAdmin();
    $mine = alprSuspend(User::factory()->adult()->create(), reporter: $viewer);
    alprSuspend(User::factory()->adult()->create());

    expect(AdminInvolvement::suspensionIds($viewer))->toBe([$mine->id]);
});

test('the shared enum options and "all" check', function () {
    expect(AdminListFilters::enumOptions(SuspensionScopeEnum::cases()))->toBe(['account' => 'whole account', 'counsellor' => 'counsellor role'])
        ->and(AdminListFilters::enumOptions(TherapyStatusEnum::cases()))->toBe(['PENDING' => 'pending', 'IN_SESSION' => 'in_session', 'ENDED' => 'ended'])
        ->and(AdminListFilters::enumOptions(SuspensionScopeEnum::cases(), fn ($case) => strtoupper($case->value)))->toBe(['account' => 'ACCOUNT', 'counsellor' => 'COUNSELLOR'])
        ->and(RequestStatusEnum::adminFilterChoices())->toHaveKey(AdminListFilters::ALL, 'All');

    $request = fn (array $query) => Request::create('/', 'GET', $query);
    $choices = RequestStatusEnum::adminFilterChoices();
    expect(AdminListFilters::fromRequest($request(['status' => 'all']), statuses: $choices)->narrows('status'))->toBeFalse()
        ->and(AdminListFilters::fromRequest($request([]), statuses: $choices)->narrows('status'))->toBeFalse()
        ->and(AdminListFilters::fromRequest($request(['status' => 'PENDING']), statuses: $choices)->narrows('status'))->toBeTrue();
});

// Security re-check: Report::involves() falls back to a session's addedby when the session's therapy is gone
// (Report::therapy() reads session->for, null once it is soft-deleted) -- the SQL superset keeps those sessions too.
test('a suspension from a report on a session the viewer added, whose therapy was reassigned and deleted, still counts as involving them', function () {
    $viewer = alprAdmin();
    $ownCounsellor = Counsellor::factory()->create(['user_id' => $viewer->id]);
    $client = User::factory()->adult()->create();
    $therapy = Therapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $client->id, 'counsellor_id' => $ownCounsellor->id]);
    $session = Session::factory()->create(['for_type' => Therapy::class, 'for_id' => $therapy->id, 'addedby_type' => Counsellor::class, 'addedby_id' => $ownCounsellor->id]);
    $therapy->forceFill(['counsellor_id' => Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id])->id])->save();
    $therapy->delete();

    $person = User::factory()->adult()->create();
    $reporter = User::factory()->adult()->create();
    $report = new Report(['description' => 'Seeded.', 'data' => ['userId' => $person->id]]);
    $report->addedby()->associate($reporter);
    $report->reportable()->associate($session);
    $report->save();
    $suspension = Suspension::query()->forceCreate([
        'user_id' => $person->id, 'report_id' => $report->id, 'scope' => SuspensionScopeEnum::account->value, 'public_reason' => 'Conduct',
        'starts_at' => now()->subMinute(), 'ends_at' => now()->addDay(),
    ]);
    expect($suspension->fresh()->involves($viewer))->toBeTrue();

    $row = fn (array $query = []) => collect(alprList($this->actingAs($viewer)->get(route('administrator.users', $query)), 'users')['data'])->firstWhere('id', $person->id);
    expect($row()['accountSuspended'])->toBeFalse()
        ->and($row(['suspended' => 'yes']))->toBeNull()
        ->and($row(['suspended' => 'no']))->not->toBeNull();
});
