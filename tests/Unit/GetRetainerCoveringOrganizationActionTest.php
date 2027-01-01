<?php

use App\Actions\Organization\GetRetainerCoveringOrganizationAction;
use App\Enums\CounsellorGroupTherapyStateEnum;
use App\Enums\OrganizationCounsellorStatusEnum;
use App\Enums\OrganizationMemberBillingModeEnum;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\Organization;
use App\Models\OrganizationCounsellor;
use App\Models\OrganizationMember;
use App\Models\OrganizationMemberBillingConfig;
use App\Models\Therapy;
use App\Models\User;

// TT-7.3b-k/SCRUM-242: extracted from EnsureStrictPaymentGateSatisfiedAction's own retainer-
// coverage query (SCRUM-237) so the client-facing disclosure UI can ask the same question without
// a second, drifting copy. EnsureStrictPaymentGateSatisfiedActionTest already covers the
// bypass-eligibility matrix through that call site -- this file pins down the action's own
// contract (an Organization, not a bool) directly.

function coveredTherapy(Counsellor $counsellor): Therapy
{
    return Therapy::factory()->create([
        'addedby_type' => User::class,
        'addedby_id' => User::factory(),
        'counsellor_id' => $counsellor->id,
    ]);
}

function activeRetainerMembership(Counsellor $counsellor, User $user): OrganizationMember
{
    $organization = Organization::factory()->create(['is_consumer' => true, 'verified_at' => now()]);

    OrganizationCounsellor::factory()->create([
        'organization_id' => $organization->id,
        'counsellor_id' => $counsellor->id,
        'status' => OrganizationCounsellorStatusEnum::active->value,
    ]);

    $member = OrganizationMember::factory()->create([
        'organization_id' => $organization->id,
        'user_id' => $user->id,
    ]);

    OrganizationMemberBillingConfig::factory()->create(['group_place_cap_amount' => 100000000, 'group_place_cap_currency' => 'GHS',
        'organization_member_id' => $member->id,
        'mode' => OrganizationMemberBillingModeEnum::retainer->value,
    ]);

    return $member;
}

test('returns the covering organization for a retainer-covered engagement', function () {
    $user = User::factory()->create();
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()]);
    $therapy = coveredTherapy($counsellor);
    $member = activeRetainerMembership($counsellor, $user);

    $organization = GetRetainerCoveringOrganizationAction::new()->execute($therapy, $user);

    expect($organization)->not->toBeNull();
    expect($organization->id)->toBe($member->organization_id);
});

test('returns null for a pay-per-use org member', function () {
    $user = User::factory()->create();
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()]);
    $therapy = coveredTherapy($counsellor);
    $member = activeRetainerMembership($counsellor, $user);
    OrganizationMemberBillingConfig::factory()->create(['group_place_cap_amount' => 100000000, 'group_place_cap_currency' => 'GHS',
        'organization_member_id' => $member->id,
        'mode' => OrganizationMemberBillingModeEnum::payPerUse->value,
        'effective_from' => now()->addMinute(),
    ]);

    expect(GetRetainerCoveringOrganizationAction::new()->execute($therapy, $user))->toBeNull();
});

test('returns null when the therapy has no counsellor', function () {
    $user = User::factory()->create();
    $therapy = Therapy::factory()->create([
        'addedby_type' => User::class,
        'addedby_id' => User::factory(),
        'counsellor_id' => null,
    ]);

    expect(GetRetainerCoveringOrganizationAction::new()->execute($therapy, $user))->toBeNull();
});

test('returns null when no retainer membership covers this specific counsellor', function () {
    $user = User::factory()->create();
    $coveredCounsellor = Counsellor::factory()->create(['user_id' => User::factory()]);
    $unrelatedCounsellor = Counsellor::factory()->create(['user_id' => User::factory()]);
    $therapy = coveredTherapy($unrelatedCounsellor);
    activeRetainerMembership($coveredCounsellor, $user);

    expect(GetRetainerCoveringOrganizationAction::new()->execute($therapy, $user))->toBeNull();
});

// SCRUM-595 (replacing TT-7.5b-b2's "covered via ANY of its active counsellors"): a member of a group is covered iff their
// organisation's retainer covers them, group therapy included, AND the group accepts members whose organisation pays
// for them. No counsellor's terms come into it, so a counsellor who joins later is covered without any.

function grcoGroup(?bool $accepts = true): GroupTherapy
{
    return GroupTherapy::factory()->create([
        'addedby_type' => User::class,
        'addedby_id' => User::factory(),
        'accepts_sponsored_members' => $accepts,
        'payment_type' => 'PAID',
        'payment_data' => ['per' => 'PER_THERAPY', 'amount' => 100, 'currency' => 'GHS'],
    ]);
}

// A retainer member of an organisation linked to no counsellor at all, group therapy included unless said otherwise.
function grcoRetainerMember(User $user, bool $includeGroups = true): OrganizationMember
{
    $organization = Organization::factory()->create(['is_consumer' => true, 'verified_at' => now()]);
    $member = OrganizationMember::factory()->create(['organization_id' => $organization->id, 'user_id' => $user->id]);
    OrganizationMemberBillingConfig::factory()->create(['group_place_cap_amount' => 100000000, 'group_place_cap_currency' => 'GHS',
        'organization_member_id' => $member->id,
        'mode' => OrganizationMemberBillingModeEnum::retainer->value,
        'include_group_therapies' => $includeGroups,
    ]);

    return $member;
}

test('a group that accepts organisation-sponsored members is covered whatever its counsellors -- none, or unlinked ones', function () {
    $user = User::factory()->create();
    $member = grcoRetainerMember($user);
    $group = grcoGroup();

    expect(GetRetainerCoveringOrganizationAction::new()->execute($group, $user)?->id)->toBe($member->organization_id);

    // A counsellor joins later with no link to the organisation: still covered.
    $group->counsellors()->attach(Counsellor::factory()->create(['user_id' => User::factory()])->id, ['state' => CounsellorGroupTherapyStateEnum::active->value, 'role' => 'NORMAL']);

    expect(GetRetainerCoveringOrganizationAction::new()->execute($group->fresh(), $user)?->id)->toBe($member->organization_id);
});

test('a group that doesn\'t accept organisation-sponsored members -- or hasn\'t chosen -- is never covered', function (?bool $accepts) {
    $user = User::factory()->create();
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()]);
    $member = activeRetainerMembership($counsellor, $user);
    $member->latestBillingConfig()->update(['include_group_therapies' => true]);
    $group = grcoGroup($accepts);
    $group->counsellors()->attach($counsellor->id, ['state' => CounsellorGroupTherapyStateEnum::active->value, 'role' => 'NORMAL']);

    expect(GetRetainerCoveringOrganizationAction::new()->execute($group, $user))->toBeNull();
})->with(['not accepted' => [false], 'not chosen yet' => [null]]);

test('a retainer that leaves group therapy out doesn\'t cover a group', function () {
    $user = User::factory()->create();
    grcoRetainerMember($user, includeGroups: false);

    expect(GetRetainerCoveringOrganizationAction::new()->execute(grcoGroup(), $user))->toBeNull();
});

test('a one-to-one therapy still needs its counsellor linked to the organisation', function () {
    $user = User::factory()->create();
    grcoRetainerMember($user);

    expect(GetRetainerCoveringOrganizationAction::new()->execute(coveredTherapy(Counsellor::factory()->create(['user_id' => User::factory()])), $user))->toBeNull();
});
