<?php

use App\Actions\GroupTherapy\GetGroupTherapyPaymentRosterAction;
use App\Enums\ConstantsEnum;
use App\Enums\CounsellorGroupTherapyStateEnum;
use App\Enums\OrganizationCounsellorStatusEnum;
use App\Enums\OrganizationMemberBillingModeEnum;
use App\Enums\OrganizationMemberStatusEnum;
use App\Enums\SessionStatusEnum;
use App\Enums\TherapyStatusEnum;
use App\Exceptions\TherapyException;
use App\Http\Resources\GroupTherapyResource;
use App\Models\Administrator;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\Organization;
use App\Models\OrganizationCounsellor;
use App\Models\OrganizationMember;
use App\Models\OrganizationMemberBillingConfig;
use App\Models\Session;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Carbon;

// SCRUM-599: a per-session paid group's own counsellors see, for each paid session, which members paid, which are
// covered by an organisation, and which haven't paid -- with the PER_THERAPY roster's privacy (only this group's
// counsellors; a member's own anonymous opt-in masked), paged by session.

function gsprCounsellor(): Counsellor
{
    return Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
}

/** @return array{group: GroupTherapy, counsellor: Counsellor} */
function gsprGroup(string $per = 'PER_SESSION'): array
{
    $counsellor = gsprCounsellor();
    $group = GroupTherapy::factory()->create([
        'accepts_sponsored_members' => true, // SCRUM-595: the creator accepts organisation-sponsored members.
        'addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id, 'status' => TherapyStatusEnum::in_session->value,
        'public' => false, 'payment_type' => 'PAID', 'session_type' => 'PERIODIC', 'max_sessions' => 10,
        'payment_data' => ['per' => $per, 'amount' => 50, 'currency' => 'GHS', 'shareEqually' => true, 'strictPaymentGate' => false],
    ]);
    $group->counsellors()->attach($counsellor->id, ['state' => CounsellorGroupTherapyStateEnum::active->value, 'role' => 'NORMAL']);

    return compact('group', 'counsellor');
}

function gsprMember(GroupTherapy $group, string $name, bool $anonymous = false, ?Carbon $joined = null): User
{
    $member = User::factory()->adult()->create(['firstName' => $name, 'lastName' => 'Gspr', 'username' => strtolower($name).'_gspr']);
    $group->users()->attach($member->id, ['anonymous' => $anonymous, 'was_minor_at_join' => false, 'created_at' => $joined ?? now()->subMonth()]);

    return $member;
}

function gsprSession(GroupTherapy $group, Counsellor $counsellor, string $name, string $paymentType = 'PAID', int $daysAgo = 1): Session
{
    return Session::factory()->create([
        'for_type' => GroupTherapy::class, 'for_id' => $group->id, 'addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id,
        'status' => SessionStatusEnum::held->value, 'payment_type' => $paymentType, 'type' => 'ONLINE', 'name' => $name,
        'start_time' => now()->subDays($daysAgo), 'end_time' => now()->subDays($daysAgo)->addHour(),
    ]);
}

function gsprPay(Session $session, User $member, string $status = 'SUCCESS', ?int $organizationId = null): Transaction
{
    return Transaction::factory()->create([
        'for_type' => Session::class, 'for_id' => $session->id, 'user_id' => $member->id, 'organization_id' => $organizationId,
        'status' => $status, 'amount' => 5000, 'currency' => 'GHS',
    ]);
}

function gsprRoster($test, User $viewer, GroupTherapy $group, int $page = 1)
{
    return $test->actingAs($viewer)->getJson(route('api.group.therapies.session_payments', ['groupTherapyId' => $group->id, 'page' => $page]));
}

// SCRUM-616: a retainer member used to show as `organisation` here; a retainer covers no group place now, so they show
// as not paid, and only an organisation's own payment counts as `organisation`.
test('the group\'s counsellor sees, per paid session, who paid, who an organisation paid for, and who has not paid', function () {
    ['group' => $group, 'counsellor' => $counsellor] = gsprGroup();
    $paid = gsprMember($group, 'Paidone');
    $byOrg = gsprMember($group, 'Orgpaid');
    $retained = gsprMember($group, 'Retained');
    $pending = gsprMember($group, 'Pendingone');
    $none = gsprMember($group, 'Nopay');
    $session = gsprSession($group, $counsellor, 'gspr session one');
    gsprSession($group, $counsellor, 'gspr free one', 'FREE', 2);

    $organization = Organization::factory()->create(['is_consumer' => true, 'verified_at' => now()]);
    gsprPay($session, $paid);
    gsprPay($session, $byOrg, organizationId: $organization->id);
    gsprPay($session, $pending, 'PENDING');
    OrganizationCounsellor::factory()->create(['organization_id' => $organization->id, 'counsellor_id' => $counsellor->id, 'status' => OrganizationCounsellorStatusEnum::active->value]);
    $membership = OrganizationMember::factory()->create(['organization_id' => $organization->id, 'user_id' => $retained->id, 'status' => OrganizationMemberStatusEnum::active->value]);
    OrganizationMemberBillingConfig::factory()->create(['group_place_cap_amount' => 100000000, 'group_place_cap_currency' => 'GHS', 'organization_member_id' => $membership->id, 'mode' => OrganizationMemberBillingModeEnum::retainer->value]);

    $response = gsprRoster($this, $counsellor->user, $group)->assertOk();

    expect($response->json('data'))->toHaveCount(1)
        ->and($response->json('data.0.name'))->toBe('gspr session one')
        ->and($response->json('data.0.paidCount'))->toBe(2);

    $rows = collect($response->json('data.0.members'))->keyBy('id');
    expect($rows[$paid->id]['standing'])->toBe('paid')
        ->and($rows[$paid->id]['fullName'])->toBe($paid->name)
        ->and($rows[$byOrg->id]['standing'])->toBe('organisation')
        ->and($rows[$retained->id]['standing'])->toBe('unpaid')
        ->and($rows[$pending->id]['standing'])->toBe('unpaid')
        ->and($rows[$pending->id]['paymentStatus'])->toBe('PENDING')
        ->and($rows[$none->id]['standing'])->toBe('unpaid')
        ->and($rows[$none->id]['paymentStatus'])->toBeNull();
});

test('a member who chose to be anonymous is masked; the group\'s own anonymity does not mask anyone', function () {
    ['group' => $group, 'counsellor' => $counsellor] = gsprGroup();
    $group->update(['anonymous' => true]);
    $hidden = gsprMember($group, 'Hiddenone', anonymous: true);
    $named = gsprMember($group, 'Namedone');
    gsprPay(gsprSession($group, $counsellor, 'gspr masked'), $hidden);

    $rows = collect(gsprRoster($this, $counsellor->user, $group)->assertOk()->json('data.0.members'))->keyBy('id');

    expect($rows[$hidden->id]['fullName'])->toBe(ConstantsEnum::anonymousUserLabel->value)
        ->and($rows[$hidden->id]['username'])->toBeNull()
        ->and($rows[$hidden->id]['standing'])->toBe('paid')
        ->and($rows[$named->id]['fullName'])->toBe($named->name)
        ->and($rows[$named->id]['username'])->toBe('namedone_gspr');
});

test('only the group\'s own counsellors see it: not a member, another counsellor, an administrator', function () {
    ['group' => $group, 'counsellor' => $counsellor] = gsprGroup();
    $member = gsprMember($group, 'Askingmember');
    gsprSession($group, $counsellor, 'gspr private');
    $admin = User::factory()->adult()->has(Administrator::factory())->create();

    foreach ([$member, gsprCounsellor()->user, $admin, User::factory()->adult()->create()] as $viewer) {
        gsprRoster($this, $viewer, $group)->assertStatus(422)->assertJsonPath('message', TherapyException::NOT_ALLOWED);
    }
});

test('a guest gets nothing', function () {
    ['group' => $group] = gsprGroup();

    $this->getJson(route('api.group.therapies.session_payments', ['groupTherapyId' => $group->id]))->assertUnauthorized();
});

test('a per-therapy group has no per-session roster', function () {
    ['group' => $group, 'counsellor' => $counsellor] = gsprGroup('PER_THERAPY');

    gsprRoster($this, $counsellor->user, $group)->assertStatus(422)->assertJsonPath('message', __('payments.session_roster.not_per_session'));
});

test('sessions are paged, newest first, five a page, with the paginator\'s links', function () {
    ['group' => $group, 'counsellor' => $counsellor] = gsprGroup();
    gsprMember($group, 'Pagedmember');
    foreach (range(1, 7) as $i) {
        gsprSession($group, $counsellor, "gspr s{$i}", daysAgo: 10 - $i);
    }

    $first = gsprRoster($this, $counsellor->user, $group)->assertOk();
    $second = gsprRoster($this, $counsellor->user, $group, 2)->assertOk();

    expect(collect($first->json('data'))->pluck('name')->all())->toBe(['gspr s7', 'gspr s6', 'gspr s5', 'gspr s4', 'gspr s3'])
        ->and(collect($second->json('data'))->pluck('name')->all())->toBe(['gspr s2', 'gspr s1'])
        ->and($first->json('meta.last_page'))->toBe(2)
        ->and($first->json('meta.total'))->toBe(7)
        ->and($first->json('meta.links'))->toBeArray();
});

test('the group resource tells only its counsellors that the roster is there', function () {
    ['group' => $group, 'counsellor' => $counsellor] = gsprGroup();
    $member = gsprMember($group, 'Flagmember');

    $for = fn (User $viewer) => (new GroupTherapyResource(GroupTherapy::find($group->id)))->toArray(HttpRequest::create('/')->setUserResolver(fn () => $viewer))['seesSessionPaymentRoster'];

    expect($for($counsellor->user))->toBeTrue()
        ->and($for($member))->toBeFalse();
});

test('a member who joined after a session started shows as joined later, not as unpaid, and is not expected to pay', function () {
    ['group' => $group, 'counsellor' => $counsellor] = gsprGroup();
    $early = gsprMember($group, 'Earlyone');
    $late = gsprMember($group, 'Lateone', joined: now()->subHours(2));
    gsprSession($group, $counsellor, 'gspr before late', daysAgo: 3);

    $response = gsprRoster($this, $counsellor->user, $group)->assertOk();
    $rows = collect($response->json('data.0.members'))->keyBy('id');

    expect($rows[$late->id]['standing'])->toBe('joined_later')
        ->and($rows[$early->id]['standing'])->toBe('unpaid')
        ->and($response->json('data.0.expectedCount'))->toBe(1)
        ->and($response->json('data.0.paidCount'))->toBe(0);
});

test('QA: a counsellor of the group also listed as a member is left out of both rosters and of who is expected to pay', function () {
    ['group' => $group, 'counsellor' => $counsellor] = gsprGroup();
    $helper = gsprCounsellor();
    $group->counsellors()->attach($helper->id, ['state' => CounsellorGroupTherapyStateEnum::active->value, 'role' => 'NORMAL']);
    $member = gsprMember($group, 'Realmember');
    foreach ([$counsellor->user, $helper->user] as $both) {
        $group->users()->attach($both->id, ['anonymous' => false, 'was_minor_at_join' => false, 'created_at' => now()->subMonth()]);
    }
    gsprSession($group, $counsellor, 'gspr counsellor check');

    $response = gsprRoster($this, $counsellor->user, $group)->assertOk();
    expect(collect($response->json('data.0.members'))->pluck('id')->all())->toBe([$member->id])
        ->and($response->json('data.0.expectedCount'))->toBe(1);

    expect(collect(GetGroupTherapyPaymentRosterAction::new()->execute(GroupTherapy::find($group->id)))->pluck('id')->all())->toBe([$member->id]);
});
