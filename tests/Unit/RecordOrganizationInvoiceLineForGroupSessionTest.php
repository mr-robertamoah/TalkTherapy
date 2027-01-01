<?php

use App\Actions\Organization\RecordOrganizationInvoiceLineForSessionAction;
use App\Actions\Session\ChangeSessionStatusAction;
use App\DTOs\CreateSessionDTO;
use App\Enums\OrganizationCounsellorCompensationTypeEnum;
use App\Enums\OrganizationCounsellorStatusEnum;
use App\Enums\OrganizationMemberBillingModeEnum;
use App\Enums\SessionStatusEnum;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\Organization;
use App\Models\OrganizationCounsellor;
use App\Models\OrganizationCounsellorCompensation;
use App\Models\OrganizationInvoiceLine;
use App\Models\OrganizationMember;
use App\Models\OrganizationMemberBillingConfig;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\User;

// SCRUM-420 billed a held group session once per retainer-covered member; SCRUM-595 priced those lines at the listed
// price. SCRUM-616 (the product owner's decision, 2027-01-01): a retainer covers one-to-one therapy only, so no held group
// session is ever billed to a retainer -- the earlier tests here checked how group lines were built, a rule that no longer
// exists, and now check that none is written, on every path that used to write one.

function rgiOrganization(): Organization
{
    return Organization::factory()->create(['is_consumer' => true, 'verified_at' => now()]);
}

// A counsellor; with $compensation, also active with $organization on those terms.
function rgiCounsellor(?Organization $organization = null, array $compensation = []): Counsellor
{
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);

    if ($organization) {
        $affiliation = OrganizationCounsellor::factory()->create([
            'organization_id' => $organization->id,
            'counsellor_id' => $counsellor->id,
            'status' => OrganizationCounsellorStatusEnum::active->value,
        ]);
        OrganizationCounsellorCompensation::factory()->create(['organization_counsellor_id' => $affiliation->id] + $compensation);
    }

    return $counsellor;
}

function rgiMember(Organization $organization, string $mode = 'retainer'): User
{
    $user = User::factory()->adult()->create();
    $member = OrganizationMember::factory()->create(['organization_id' => $organization->id, 'user_id' => $user->id]);
    OrganizationMemberBillingConfig::factory()->create(['group_place_cap_amount' => 100000000, 'group_place_cap_currency' => 'GHS',
        'organization_member_id' => $member->id,
        'mode' => $mode === 'retainer' ? OrganizationMemberBillingModeEnum::retainer->value : OrganizationMemberBillingModeEnum::payPerUse->value,
    ]);

    return $user;
}

// A paid group run by $counsellors (the first creates it), with $members joined; and its held session.
function rgiHeldGroupSession(array $counsellors, array $members, array $groupOverrides = []): Session
{
    $group = GroupTherapy::factory()->create(array_merge([
        'addedby_type' => Counsellor::class,
        'addedby_id' => $counsellors[0]->id,
        'payment_type' => 'PAID',
        'payment_data' => ['per' => 'PER_SESSION', 'amount' => 100, 'currency' => 'GHS'],
        // SCRUM-595: its creator accepts members whose organisation pays for them.
        'accepts_sponsored_members' => true,
    ], $groupOverrides));

    foreach (array_slice($counsellors, 1) as $counsellor) {
        $group->counsellors()->attach($counsellor->id, ['state' => 'ACTIVE', 'role' => 'NORMAL']);
    }

    foreach ($members as $member) {
        $group->users()->attach($member->id, ['anonymous' => false, 'was_minor_at_join' => false]);
    }

    // SCRUM-596: a PAID session -- a FREE one (the factory's default) of a paid group is never billed.
    return Session::factory()->create([
        'for_id' => $group->id,
        'for_type' => GroupTherapy::class,
        'payment_type' => 'PAID',
        'start_time' => now()->addMinute(),
        'end_time' => now()->addHour(),
    ]);
}

beforeEach(fn () => config(['settings.platform_fee_percentage' => 10]));

test('confirming a group session as held bills no retainer, through the real status change', function () {
    $organization = rgiOrganization();
    $counsellor = rgiCounsellor($organization, ['type' => OrganizationCounsellorCompensationTypeEnum::fixed->value, 'amount' => 2000, 'currency' => 'GHS']);
    $member = rgiMember($organization);
    $session = rgiHeldGroupSession([$counsellor], [$member]);
    $session->update(['status' => SessionStatusEnum::held_confirmation->value]);

    $updated = ChangeSessionStatusAction::new()->execute(
        CreateSessionDTO::new()->fromArray(['session' => $session, 'user' => $counsellor->user]),
        SessionStatusEnum::held->value
    );

    expect($updated->status)->toBe(SessionStatusEnum::held->value)
        ->and(OrganizationInvoiceLine::query()->count())->toBe(0);
});

test('no covered member of a group is billed -- several members, several counsellors, per session or per therapy', function (string $per) {
    $organization = rgiOrganization();
    $counsellors = [
        rgiCounsellor($organization, ['type' => OrganizationCounsellorCompensationTypeEnum::fixed->value, 'amount' => 2000, 'currency' => 'GHS']),
        rgiCounsellor(),
    ];
    $session = rgiHeldGroupSession($counsellors, [rgiMember($organization), rgiMember($organization), rgiMember(rgiOrganization())], [
        'payment_data' => ['per' => $per, 'amount' => 100, 'currency' => 'GHS'],
    ]);

    RecordOrganizationInvoiceLineForSessionAction::new()->execute($session);
    RecordOrganizationInvoiceLineForSessionAction::new()->execute($session);

    expect(OrganizationInvoiceLine::query()->count())->toBe(0);
})->with(['per session' => 'PER_SESSION', 'per therapy' => 'PER_THERAPY']);

test('a one-to-one therapy held alongside is still billed to the same retainer', function () {
    $organization = rgiOrganization();
    $counsellor = rgiCounsellor($organization, ['type' => OrganizationCounsellorCompensationTypeEnum::fixed->value, 'amount' => 2000, 'currency' => 'GHS']);
    $member = rgiMember($organization);
    RecordOrganizationInvoiceLineForSessionAction::new()->execute(rgiHeldGroupSession([$counsellor], [$member]));

    $therapy = Therapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $member->id, 'counsellor_id' => $counsellor->id,
        'payment_type' => 'PAID', 'payment_data' => ['per' => 'PER_SESSION', 'amount' => 50, 'currency' => 'GHS']]);
    $session = Session::factory()->create(['for_id' => $therapy->id, 'for_type' => Therapy::class, 'payment_type' => 'PAID',
        'start_time' => now()->subHours(2), 'end_time' => now()->subHour()]);
    RecordOrganizationInvoiceLineForSessionAction::new()->execute($session);

    expect(OrganizationInvoiceLine::query()->sole()->only(['session_id', 'counsellor_id', 'user_id']))
        ->toBe(['session_id' => $session->id, 'counsellor_id' => $counsellor->id, 'user_id' => $member->id]);
});
