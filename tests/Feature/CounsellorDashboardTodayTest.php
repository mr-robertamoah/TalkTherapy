<?php

use App\Actions\Counsellor\GetCounsellorDashboardAction;
use App\Actions\Request\EnsureUserCanRespondToRequestAction;
use App\Enums\CounsellorGroupTherapyStateEnum;
use App\Enums\OrganizationCounsellorStatusEnum;
use App\Enums\RequestStatusEnum;
use App\Enums\RequestTypeEnum;
use App\Enums\SessionStatusEnum;
use App\Enums\TherapyStatusEnum;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\Organization;
use App\Models\Request;
use App\Models\Session;
use App\Models\SessionAttendance;
use App\Models\Therapy;
use App\Models\User;

// SCRUM-518: the counsellor dashboard's Today block, and "Needs your action" counting attendance still to be marked
// and an organisation's compensation offers. Helpers are file-local and cdt-prefixed (--parallel).

function cdtCounsellor(): Counsellor
{
    return Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
}

function cdtTherapy(Counsellor $counsellor): Therapy
{
    $client = User::factory()->adult()->create();

    return Therapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $client->id, 'counsellor_id' => $counsellor->id,
        'status' => TherapyStatusEnum::in_session->value, 'allow_in_person' => true, 'payment_type' => 'FREE', 'public' => false]);
}

function cdtSession(Therapy|GroupTherapy $for, Counsellor $counsellor, array $attributes = []): Session
{
    return Session::factory()->create([
        'for_type' => $for::class, 'for_id' => $for->id, 'addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id,
        'status' => SessionStatusEnum::pending->value, 'payment_type' => 'FREE', 'type' => 'ONLINE',
        'start_time' => now()->addHour(), 'end_time' => now()->addHours(2), ...$attributes,
    ]);
}

function cdtInPerson(Therapy|GroupTherapy $for, Counsellor $counsellor, array $attributes = []): Session
{
    return cdtSession($for, $counsellor, ['type' => 'IN_PERSON', 'latitude' => 5.6, 'longitude' => -0.18, 'landmark' => 'cdt Room',
        'start_time' => now()->subHours(2), 'end_time' => now()->subHour(), ...$attributes]);
}

function cdtDashboard(Counsellor $counsellor): array
{
    test()->actingAs($counsellor->user);

    return GetCounsellorDashboardAction::new()->execute($counsellor->fresh(), $counsellor->user);
}

test('today lists every session of theirs starting today, earliest first; later this week starts tomorrow', function () {
    $this->travelTo(now()->setTime(12, 0));
    $counsellor = cdtCounsellor();
    $therapy = cdtTherapy($counsellor);

    $later = cdtSession($therapy, $counsellor, ['start_time' => now()->addHours(3), 'end_time' => now()->addHours(4)]);
    $live = cdtSession($therapy, $counsellor, ['status' => SessionStatusEnum::in_session->value, 'start_time' => now()->subMinutes(10), 'end_time' => now()->addMinutes(50)]);
    $held = cdtSession($therapy, $counsellor, ['status' => SessionStatusEnum::held->value, 'start_time' => now()->subHours(3), 'end_time' => now()->subHours(2)]);
    $tomorrow = cdtSession($therapy, $counsellor, ['start_time' => now()->addDay(), 'end_time' => now()->addDay()->addHour()]);
    cdtSession($therapy, $counsellor, ['start_time' => now()->subDay(), 'end_time' => now()->subDay()->addHour()]);
    cdtSession($therapy, $counsellor, ['start_time' => now()->addDays(9), 'end_time' => now()->addDays(9)->addHour()]);
    // Someone else's.
    $other = cdtCounsellor();
    cdtSession(cdtTherapy($other), $other, ['start_time' => now()->addHour(), 'end_time' => now()->addHours(2)]);

    $dashboard = cdtDashboard($counsellor);

    expect($dashboard['today']['total'])->toBe(3)
        ->and(collect($dashboard['today']['items'])->pluck('id')->all())->toBe([$held->id, $live->id, $later->id])
        ->and($dashboard['today']['items'][0]['for']['id'])->toBe($therapy->id)
        ->and($dashboard['today']['items'][0]['forType'])->toBe('individual')
        ->and(collect($dashboard['upcomingSessions']['items'])->pluck('id')->all())->toBe([$tomorrow->id]);
});

test('today is a group\'s sessions too, and shows at most TODAY_SHOWN with the total', function () {
    $this->travelTo(now()->setTime(8, 0));
    $counsellor = cdtCounsellor();
    $group = GroupTherapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => User::factory()->adult()->create()->id, 'status' => TherapyStatusEnum::in_session->value]);
    $group->counsellors()->attach($counsellor->id, ['state' => CounsellorGroupTherapyStateEnum::active->value, 'role' => 'NORMAL']);

    foreach (range(1, GetCounsellorDashboardAction::TODAY_SHOWN + 2) as $i) {
        cdtSession($group, $counsellor, ['start_time' => now()->addMinutes($i * 30), 'end_time' => now()->addMinutes($i * 30 + 20)]);
    }

    $today = cdtDashboard($counsellor)['today'];

    expect($today['total'])->toBe(GetCounsellorDashboardAction::TODAY_SHOWN + 2)
        ->and($today['items'])->toHaveCount(GetCounsellorDashboardAction::TODAY_SHOWN)
        ->and($today['items'][0]['forType'])->toBe('group');
});

test('needs your action counts in-person sessions whose attendance is still to be marked, and only those', function () {
    $counsellor = cdtCounsellor();
    $therapy = cdtTherapy($counsellor);

    $toMark = cdtInPerson($therapy, $counsellor);
    // Marked already.
    $marked = cdtInPerson($therapy, $counsellor, ['start_time' => now()->subHours(5), 'end_time' => now()->subHours(4)]);
    SessionAttendance::create(['session_id' => $marked->id, 'user_id' => $therapy->addedby_id, 'status' => 'PRESENT', 'marked_by_counsellor_id' => $counsellor->id, 'marked_at' => now()]);
    // Not started; window closed; closed as failed; online.
    cdtInPerson($therapy, $counsellor, ['start_time' => now()->addHour(), 'end_time' => now()->addHours(2)]);
    $hours = (int) config('limits.attendance_window_hours');
    cdtInPerson($therapy, $counsellor, ['start_time' => now()->subHours($hours + 3), 'end_time' => now()->subHours($hours + 2)]);
    cdtInPerson($therapy, $counsellor, ['status' => SessionStatusEnum::failed->value]);
    cdtSession($therapy, $counsellor, ['start_time' => now()->subHours(2), 'end_time' => now()->subHour()]);
    // Someone else's.
    $other = cdtCounsellor();
    cdtInPerson(cdtTherapy($other), $other);

    $needs = cdtDashboard($counsellor)['needsAction'];

    expect($needs['attendance']['total'])->toBe(1)
        ->and(collect($needs['attendance']['items'])->pluck('id')->all())->toBe([$toMark->id])
        ->and($needs['requestsTotal'])->toBe(0)
        ->and($needs['total'])->toBe(1);
});

test('a group session needs marking while anyone on its register is unmarked', function () {
    $counsellor = cdtCounsellor();
    $group = GroupTherapy::factory()->create(['addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id, 'allow_in_person' => true, 'payment_type' => 'FREE', 'anonymous' => false, 'public' => false]);
    $group->counsellors()->attach($counsellor->id, ['state' => CounsellorGroupTherapyStateEnum::active->value, 'role' => 'NORMAL']);
    [$a, $b] = [User::factory()->adult()->create(), User::factory()->adult()->create()];
    $group->users()->attach($a->id, ['anonymous' => false, 'background_story' => 'x']);
    $group->users()->attach($b->id, ['anonymous' => false, 'background_story' => 'x']);
    // Under way (the register is whoever was a member during it -- they joined just now).
    $session = cdtInPerson($group, $counsellor, ['status' => SessionStatusEnum::in_session->value, 'start_time' => now()->subMinutes(10), 'end_time' => now()->addMinutes(50)]);

    $mark = fn (User $user) => SessionAttendance::create(['session_id' => $session->id, 'user_id' => $user->id, 'status' => 'PRESENT', 'marked_by_counsellor_id' => $counsellor->id, 'marked_at' => now()]);

    $mark($a);
    expect(cdtDashboard($counsellor)['needsAction']['attendance']['total'])->toBe(1);

    $mark($b);
    expect(cdtDashboard($counsellor)['needsAction']['attendance']['total'])->toBe(0);
});

test('needs your action includes an organisation\'s pending compensation offer to them, and they may answer it', function () {
    $counsellor = cdtCounsellor();
    $organization = Organization::factory()->create();
    $affiliation = $organization->organizationCounsellors()->create(['counsellor_id' => $counsellor->id, 'status' => OrganizationCounsellorStatusEnum::active->value, 'source' => 'INVITED']);

    $offer = new Request(['type' => RequestTypeEnum::organizationCounsellorCompensationChange->value, 'status' => RequestStatusEnum::pending->value, 'round' => 1, 'expires_at' => now()->addDays(7), 'data' => ['type' => 'FIXED', 'amount' => 2500, 'currency' => 'USD']]);
    $offer->from()->associate($organization);
    $offer->to()->associate($counsellor);
    $offer->for()->associate($affiliation);
    $offer->save();

    // Their own counter-offer waits on the organisation, not them; an answered one waits on nobody.
    $theirs = $offer->replicate();
    $theirs->from()->associate($counsellor);
    $theirs->to()->associate($organization);
    $theirs->status = RequestStatusEnum::rejected->value;
    $theirs->save();
    $answered = $offer->replicate();
    $answered->status = RequestStatusEnum::accepted->value;
    $answered->save();

    $needs = cdtDashboard($counsellor)['needsAction'];

    expect($needs['requestsTotal'])->toBe(1)
        ->and($needs['total'])->toBe(1)
        ->and(collect($needs['items'])->pluck('id')->all())->toBe([$offer->id])
        ->and(EnsureUserCanRespondToRequestAction::new()->userCanRespond($counsellor->user, $offer->fresh()))->toBeTrue();
});

test('the dashboard page sends the today block and the split needs-your-action counts', function () {
    $counsellor = cdtCounsellor();

    $this->actingAs($counsellor->user)->get(route('counsellor.dashboard'))->assertOk()
        ->assertInertia(fn ($page) => $page->component('Counsellor/Dashboard')
            ->where('dashboard.today.total', 0)
            ->where('dashboard.needsAction.total', 0)
            ->where('dashboard.needsAction.requestsTotal', 0)
            ->where('dashboard.needsAction.attendance.total', 0));
});
