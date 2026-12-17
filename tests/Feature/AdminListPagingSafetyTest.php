<?php

use App\Enums\AdministratorTypeEnum;
use App\Enums\HelpRequestStatusEnum;
use App\Enums\ReportStatusEnum;
use App\Enums\SafetyFlagStatusEnum;
use App\Enums\SuspensionScopeEnum;
use App\Enums\TherapyStatusEnum;
use App\Events\HelpQueueChangedEvent;
use App\Events\HelpRequestRingingEvent;
use App\Events\HelpRequestUpdatedEvent;
use App\Events\SafetyFlagsChangedEvent;
use App\Models\Administrator;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\Guardianship;
use App\Models\HelpRequest;
use App\Models\Report;
use App\Models\SafeguardingException;
use App\Models\SafetyFlag;
use App\Models\Suspension;
use App\Models\Therapy;
use App\Models\User;
use App\Support\AdminListFilters;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;

// SCRUM-555: admin lists 2/2 -- safety alerts (closed ones paged), urgent help (an archive), reports, suspensions and
// safeguarding exceptions. Helpers are file-local and alps-prefixed (--parallel).

beforeEach(function () {
    config(['safety.enabled' => true]);
    Notification::fake();
    Event::fake([SafetyFlagsChangedEvent::class, HelpRequestRingingEvent::class, HelpRequestUpdatedEvent::class, HelpQueueChangedEvent::class]);
});

function alpsAdmin(bool $super = true): User
{
    return User::factory()->adult()->has(Administrator::factory()->state([
        'type' => $super ? AdministratorTypeEnum::super->value : AdministratorTypeEnum::normal->value,
    ]))->create(['email_verified_at' => now()]);
}

function alpsProps($response): array
{
    return json_decode(json_encode($response->assertOk()->viewData('page')['props']), true);
}

function alpsIds(array $list): array
{
    return collect($list['data'])->pluck('id')->all();
}

function alpsCounsellor(?User $user = null): Counsellor
{
    return Counsellor::factory()->create(['user_id' => ($user ?? User::factory()->adult()->create())->id]);
}

// A flag on a 1:1 between $client (a new adult by default) and a new counsellor.
function alpsFlag(SafetyFlagStatusEnum $status, array $attributes = [], ?User $client = null, $at = null): SafetyFlag
{
    $client ??= User::factory()->adult()->create();
    $counsellor = alpsCounsellor();
    $therapy = Therapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $client->id, 'counsellor_id' => $counsellor->id, 'status' => TherapyStatusEnum::in_session->value]);

    $flag = new SafetyFlag;
    $flag->forceFill([
        'flaggable_type' => Therapy::class, 'flaggable_id' => $therapy->id, 'kind' => 'THERAPY',
        'client_user_id' => $client->id, 'counsellor_id' => $counsellor->id, 'urgency' => 'URGENT', 'reason' => 'Seeded.',
        'discussed_with_client' => 'YES', 'status' => $status->value, ...$attributes,
    ])->save();
    if ($at) {
        $flag->forceFill(['created_at' => $at])->saveQuietly();
    }

    return $flag;
}

function alpsHelp(HelpRequestStatusEnum $status, array $attributes = [], $at = null): HelpRequest
{
    $request = new HelpRequest;
    $request->forceFill(['user_id' => User::factory()->adult()->create()->id, 'status' => $status->value, ...$attributes])->save();
    if ($at) {
        $request->forceFill(['created_at' => $at])->saveQuietly();
    }

    return $request;
}

function alpsReport(ReportStatusEnum $status, $at, ?User $reporter = null): Report
{
    $reporter ??= User::factory()->adult()->create();
    $report = new Report(['description' => 'Seeded.']);
    $report->addedby()->associate($reporter);
    $report->reportable()->associate(Therapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $reporter->id]));
    $report->save();
    $report->forceFill(['status' => $status->value, 'created_at' => $at])->saveQuietly();

    return $report;
}

function alpsSuspension(array $attributes = [], ?User $reporter = null): Suspension
{
    $reporter ??= User::factory()->adult()->create();
    $report = new Report(['description' => 'Seeded.']);
    $report->addedby()->associate($reporter);
    $report->reportable()->associate(Therapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $reporter->id]));
    $report->save();

    return Suspension::query()->forceCreate([
        'user_id' => User::factory()->adult()->create()->id, 'report_id' => $report->id, 'scope' => 'account',
        'public_reason' => 'Conduct', 'starts_at' => now()->subDay(), 'ends_at' => now()->addDays(5), ...$attributes,
    ]);
}

test('resolved and withdrawn safety alerts are 20 a page, newest first, by urgency and the day raised; the live queue is as it was', function () {
    $this->freezeTime();
    $admin = alpsAdmin();
    foreach (range(1, AdminListFilters::PER_PAGE + 1) as $i) {
        alpsFlag(SafetyFlagStatusEnum::resolved, at: now()->subDays($i));
    }
    $imminent = alpsFlag(SafetyFlagStatusEnum::resolved, ['urgency' => 'IMMINENT'], at: '2026-02-03 10:00:00');
    $withdrawn = alpsFlag(SafetyFlagStatusEnum::withdrawn);
    $open = alpsFlag(SafetyFlagStatusEnum::open);
    $page = fn (array $query) => alpsProps($this->actingAs($admin)->get(route('administrator.safety_flags', $query)));

    $resolved = $page(['status' => 'RESOLVED']);
    expect($resolved['flags'])->toBe([])
        ->and($resolved['closedFlags']['data'])->toHaveCount(20)
        ->and($resolved['closedFlags']['meta']['total'])->toBe(22)
        ->and($resolved['closedFlags']['data'][0]['createdAt'])->toBe(now()->subDay()->toIso8601String())
        ->and(alpsIds($page(['status' => 'RESOLVED', 'urgency' => 'IMMINENT'])['closedFlags']))->toBe([$imminent->public_id])
        ->and(alpsIds($page(['status' => 'RESOLVED', 'from' => '2026-02-03', 'to' => '2026-02-03'])['closedFlags']))->toBe([$imminent->public_id])
        ->and($page(['status' => 'RESOLVED', 'page' => 2])['closedFlags']['data'])->toHaveCount(2)
        ->and(alpsIds($page(['status' => 'WITHDRAWN'])['closedFlags']))->toBe([$withdrawn->public_id]);

    $live = $page([]);
    expect($live['closedFlags'])->toBeNull()
        ->and(collect($live['flags'])->pluck('id')->all())->toBe([$open->public_id])
        // The live refresh never lists closed ones (they are paged on the page).
        ->and(collect($this->getJson(route('admin.safety_flags.list', ['status' => 'RESOLVED']))->assertOk()->json('flags'))->pluck('id')->all())->toBe([$open->public_id]);
});

test('a closed safety alert the viewer is involved in is neither listed nor counted', function () {
    $admin = alpsAdmin();
    $ward = User::factory()->create(['dob' => now()->subYears(15)->toDateString()]);
    Guardianship::query()->forceCreate(['guardian_id' => $admin->id, 'ward_id' => $ward->id]);
    alpsFlag(SafetyFlagStatusEnum::resolved, client: $ward);
    alpsFlag(SafetyFlagStatusEnum::resolved, client: $admin);
    // A group the viewer belongs to.
    $member = User::factory()->adult()->create();
    $groupCounsellor = alpsCounsellor();
    $group = GroupTherapy::factory()->create(['addedby_type' => Counsellor::class, 'addedby_id' => $groupCounsellor->id, 'status' => TherapyStatusEnum::in_session->value]);
    $group->users()->attach($member->id, ['anonymous' => false, 'was_minor_at_join' => false]);
    $group->users()->attach($admin->id, ['anonymous' => false, 'was_minor_at_join' => false]);
    $inGroup = new SafetyFlag;
    $inGroup->forceFill([
        'flaggable_type' => GroupTherapy::class, 'flaggable_id' => $group->id, 'kind' => 'GROUP', 'client_user_id' => $member->id,
        'counsellor_id' => $groupCounsellor->id, 'urgency' => 'URGENT', 'reason' => 'Seeded.', 'discussed_with_client' => 'YES',
        'status' => SafetyFlagStatusEnum::resolved->value,
    ])->save();
    $visible = alpsFlag(SafetyFlagStatusEnum::resolved);
    // Raised by the viewer's own counsellor profile.
    $own = alpsFlag(SafetyFlagStatusEnum::resolved);
    $own->forceFill(['counsellor_id' => alpsCounsellor($admin)->id])->save();

    $closed = alpsProps($this->actingAs($admin)->get(route('administrator.safety_flags', ['status' => 'RESOLVED'])))['closedFlags'];
    expect(alpsIds($closed))->toBe([$visible->public_id])
        ->and($closed['meta']['total'])->toBe(1)
        ->and(alpsProps($this->actingAs(alpsAdmin())->get(route('administrator.safety_flags', ['status' => 'RESOLVED'])))['closedFlags']['meta']['total'])->toBe(5);
});

test('urgent help keeps its live queue and pages older ended requests as an archive, by how they ended and the day asked', function () {
    $admin = alpsAdmin();
    foreach (range(1, AdminListFilters::PER_PAGE + 1) as $i) {
        alpsHelp(HelpRequestStatusEnum::expired, ['ended_at' => now()->subDays($i + 1)], now()->subDays($i + 1));
    }
    $closed = alpsHelp(HelpRequestStatusEnum::closed, ['ended_at' => '2026-03-04 10:05:00'], '2026-03-04 10:00:00');
    $recent = alpsHelp(HelpRequestStatusEnum::ended, ['ended_at' => now()->subHours(2)]);
    $waiting = alpsHelp(HelpRequestStatusEnum::waiting);
    $props = fn (array $query = []) => alpsProps($this->actingAs($admin)->get(route('administrator.help_requests', $query)));

    $first = $props();
    expect(collect($first['requests'])->pluck('id')->all())->toEqualCanonicalizing([$waiting->id, $recent->id])
        ->and($first['archive']['data'])->toHaveCount(20)
        ->and($first['archive']['meta']['total'])->toBe(22)
        ->and($first['archive']['pageName'])->toBe('archive_page')
        ->and(alpsIds($first['archive']))->not->toContain($recent->id)->not->toContain($waiting->id)
        ->and($props(['archive_page' => 2])['archive']['data'])->toHaveCount(2)
        ->and(alpsIds($props(['archive_status' => 'CLOSED'])['archive']))->toBe([$closed->id])
        ->and(alpsIds($props(['archive_from' => '2026-03-04', 'archive_to' => '2026-03-04'])['archive']))->toBe([$closed->id])
        ->and($first['archive']['data'][0])->toHaveKey('canInvite', false);
});

test('an archived help request the viewer is involved in is neither listed nor counted', function () {
    $admin = alpsAdmin();
    $counsellor = alpsCounsellor($admin);
    $ward = User::factory()->create(['dob' => now()->subYears(15)->toDateString()]);
    Guardianship::query()->forceCreate(['guardian_id' => $admin->id, 'ward_id' => $ward->id]);
    $old = ['ended_at' => now()->subDays(3)];
    alpsHelp(HelpRequestStatusEnum::ended, ['user_id' => $admin->id, ...$old]);
    alpsHelp(HelpRequestStatusEnum::ended, ['user_id' => $ward->id, ...$old]);
    alpsHelp(HelpRequestStatusEnum::ended, ['counsellor_id' => $counsellor->id, ...$old]);
    alpsHelp(HelpRequestStatusEnum::expired, ['pulled_counsellor_id' => $counsellor->id, ...$old]);
    $visible = alpsHelp(HelpRequestStatusEnum::ended, ['counsellor_id' => alpsCounsellor()->id, ...$old]);

    $archive = alpsProps($this->actingAs($admin)->get(route('administrator.help_requests')))['archive'];
    expect(alpsIds($archive))->toBe([$visible->id])->and($archive['meta']['total'])->toBe(1);
});

test('reports open on the active ones; a closed status is newest first; all by the day reported', function () {
    $admin = alpsAdmin();
    $open = alpsReport(ReportStatusEnum::open, now()->subDays(2));
    $older = alpsReport(ReportStatusEnum::resolved, '2026-01-05 10:00:00');
    $newer = alpsReport(ReportStatusEnum::resolved, '2026-01-06 10:00:00');
    $list = fn (array $query = []) => alpsProps($this->actingAs($admin)->get(route('administrator.reports', $query)))['reports'];

    expect(alpsIds($list()))->toBe([$open->id])
        ->and($list()['defaults'])->toBe(['status' => 'active'])
        ->and(alpsIds($list(['status' => 'resolved'])))->toBe([$newer->id, $older->id])
        ->and(alpsIds($list(['status' => 'resolved', 'from' => '2026-01-05', 'to' => '2026-01-05'])))->toBe([$older->id])
        ->and(alpsIds($list(['status' => 'nonsense'])))->toBe([$open->id]);
});

test('suspensions filter by state, scope and the day applied; a scope filter never matches one the viewer is involved in', function () {
    $admin = alpsAdmin();
    $active = alpsSuspension(['scope' => 'counsellor', 'created_at' => '2026-04-01 09:00:00']);
    $lifted = alpsSuspension(['lifted_at' => now()]);
    $appealed = alpsSuspension(['appealed_at' => now()->subHour(), 'appeal_text' => 'Please.']);
    // Reported by the viewer: they are involved.
    $involved = alpsSuspension(['scope' => 'counsellor'], reporter: $admin);
    $ids = fn (array $query) => alpsIds(alpsProps($this->actingAs($admin)->get(route('administrator.suspensions', $query)))['suspensions']);

    expect($ids(['state' => 'lifted']))->toBe([$lifted->id])
        ->and($ids(['state' => 'appeal']))->toBe([$appealed->id])
        ->and($ids(['state' => 'active']))->toEqualCanonicalizing([$active->id, $appealed->id, $involved->id])
        ->and($ids(['scope' => SuspensionScopeEnum::counsellor->value]))->toBe([$active->id])
        ->and($ids(['from' => '2026-04-01', 'to' => '2026-04-01']))->toBe([$active->id])
        // Unfiltered, the involved one is listed (only as existing).
        ->and($ids([]))->toContain($involved->id);
});

test('safeguarding exceptions filter by in force or ended, and "Paused now" pages on paused_page', function () {
    $admin = alpsAdmin();
    $ward = User::factory()->create(['dob' => now()->subYears(15)->toDateString()]);
    $make = fn (array $attributes) => SafeguardingException::query()->forceCreate([
        'ward_id' => $ward->id, 'granted_by' => $admin->id, 'reason' => 'Seeded.', 'starts_at' => now()->subDays(10), 'ends_at' => now()->addDays(10), ...$attributes,
    ]);
    $active = $make([]);
    $ended = $make(['ends_at' => now()->subDay()]);
    $props = fn (array $query = []) => alpsProps($this->actingAs($admin)->get(route('administrator.safeguarding_exceptions', $query)));

    expect(alpsIds($props(['state' => 'active'])['exceptions']))->toBe([$active->id])
        ->and(alpsIds($props(['state' => 'ended'])['exceptions']))->toBe([$ended->id])
        ->and($props()['pausedMinors']['pageName'])->toBe('paused_page')
        ->and($props()['exceptions']['pageName'])->toBe('page');
});
