<?php

use App\Actions\Organization\RecordOrganizationInvoiceLineForSessionAction;
use App\Actions\Session\ChangeSessionStatusAction;
use App\DTOs\CreateSessionDTO;
use App\Enums\OrganizationCounsellorCompensationBasisEnum;
use App\Enums\OrganizationCounsellorCompensationTypeEnum;
use App\Enums\OrganizationCounsellorStatusEnum;
use App\Enums\OrganizationMemberBillingModeEnum;
use App\Enums\SessionStatusEnum;
use App\Http\Resources\OrganizationInvoiceLineResource;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\Organization;
use App\Models\OrganizationCounsellor;
use App\Models\OrganizationCounsellorCompensation;
use App\Models\OrganizationInvoiceLine;
use App\Models\OrganizationMember;
use App\Models\OrganizationMemberBillingConfig;
use App\Models\Session;
use App\Models\User;

// SCRUM-420: a held group session the retainer covers is billed once per covered member and once per
// counsellor running it -- before, Session::therapy() was null for a group and nothing was ever invoiced.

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

// SCRUM-595: a member's place is billed at the group's listed price -- what they would pay themselves -- split equally
// among the counsellors who ran it, each part paying the platform fee. The counsellors' terms don't come into it.
test('each covered member is billed the listed price, split equally between the counsellors, whatever their terms', function () {
    $organization = rgiOrganization();
    $first = rgiCounsellor($organization, [
        'type' => OrganizationCounsellorCompensationTypeEnum::percentage->value,
        'basis' => OrganizationCounsellorCompensationBasisEnum::counsellorRate->value,
        'percentage' => 50,
    ]);
    $second = rgiCounsellor($organization, ['type' => OrganizationCounsellorCompensationTypeEnum::fixed->value, 'amount' => 2000, 'currency' => 'GHS']);
    $covered = rgiMember($organization);
    $alsoCovered = rgiMember($organization);
    $notCovered = rgiMember($organization, 'payPerUse');
    $session = rgiHeldGroupSession([$first, $second], [$covered, $alsoCovered, $notCovered]);

    RecordOrganizationInvoiceLineForSessionAction::new()->execute($session);

    $lines = OrganizationInvoiceLine::query()->orderBy('id')->get();
    expect($lines)->toHaveCount(4)
        ->and($lines->pluck('user_id')->unique()->sort()->values()->all())->toBe(collect([$covered->id, $alsoCovered->id])->sort()->values()->all())
        ->and($lines->pluck('organization_invoice_id')->unique())->toHaveCount(1);

    // 100.00 split in two: 5000 each, 10% fee on each part.
    foreach ([$covered, $alsoCovered] as $member) {
        $mine = $lines->where('user_id', $member->id)->keyBy('counsellor_id');
        expect($mine[$first->id]->net_amount)->toBe(4500)
            ->and($mine[$second->id]->net_amount)->toBe(4500)
            ->and($mine[$first->id]->fee_amount)->toBe(500)
            ->and($mine->sum('net_amount') + $mine->sum('fee_amount'))->toBe(10000);
    }
});

test('an uneven price leaves its remainder with the first counsellor, and every minor unit is billed', function () {
    $organization = rgiOrganization();
    $counsellors = [rgiCounsellor($organization), rgiCounsellor($organization), rgiCounsellor($organization)];
    $member = rgiMember($organization);
    $session = rgiHeldGroupSession($counsellors, [$member]);

    RecordOrganizationInvoiceLineForSessionAction::new()->execute($session);

    // Which counsellor is first is the group's own order (activeCounsellors()); one of them gets the extra unit.
    $lines = OrganizationInvoiceLine::query()->get();
    expect($lines->map(fn ($line) => $line->net_amount + $line->fee_amount)->sort()->values()->all())->toBe([3333, 3333, 3334])
        ->and($lines->sum('net_amount') + $lines->sum('fee_amount'))->toBe(10000);
});

test('a counsellor with no terms -- one who joined later, with no link to the organisation -- is billed for like the others', function () {
    $organization = rgiOrganization();
    $affiliated = rgiCounsellor($organization, ['type' => OrganizationCounsellorCompensationTypeEnum::fixed->value, 'amount' => 2000, 'currency' => 'GHS']);
    $outsider = rgiCounsellor();
    $member = rgiMember($organization);
    $session = rgiHeldGroupSession([$outsider, $affiliated], [$member]);

    RecordOrganizationInvoiceLineForSessionAction::new()->execute($session);

    $lines = OrganizationInvoiceLine::query()->get()->keyBy('counsellor_id');
    expect($lines)->toHaveCount(2)
        ->and($lines[$outsider->id]->net_amount)->toBe(4500)
        ->and($lines[$affiliated->id]->net_amount)->toBe(4500);
});

test('a group that doesn\'t accept organisation-sponsored members -- or hasn\'t chosen -- bills nobody', function (?bool $accepts) {
    $organization = rgiOrganization();
    $session = rgiHeldGroupSession([rgiCounsellor($organization)], [rgiMember($organization)], ['accepts_sponsored_members' => $accepts]);

    RecordOrganizationInvoiceLineForSessionAction::new()->execute($session);

    $this->assertDatabaseCount('organization_invoice_lines', 0);
})->with(['not accepted' => [false], 'not chosen yet' => [null]]);

// SCRUM-595 (the product owner's decision, 2027-01-01): an organisation never pays for a group its own member created --
// the creator sets its price. Its other members still are.
test('a group\'s user creator is never billed to their organisation; its other members are', function () {
    $organization = rgiOrganization();
    $counsellor = rgiCounsellor($organization, ['type' => OrganizationCounsellorCompensationTypeEnum::fixed->value, 'amount' => 2000, 'currency' => 'GHS']);
    $creator = rgiMember($organization);
    $member = rgiMember($organization);
    $session = rgiHeldGroupSession([$counsellor], [$member], ['addedby_type' => User::class, 'addedby_id' => $creator->id]);
    $session->for->counsellors()->attach($counsellor->id, ['state' => 'ACTIVE', 'role' => 'NORMAL', 'created_at' => now()->subDay()]);

    RecordOrganizationInvoiceLineForSessionAction::new()->execute($session);

    expect(OrganizationInvoiceLine::query()->sole()->user_id)->toBe($member->id);
});

test('a member who has left the group is not billed', function () {
    $organization = rgiOrganization();
    $counsellor = rgiCounsellor($organization, ['type' => OrganizationCounsellorCompensationTypeEnum::fixed->value, 'amount' => 2000, 'currency' => 'GHS']);
    $stayed = rgiMember($organization);
    $left = rgiMember($organization);
    $session = rgiHeldGroupSession([$counsellor], [$stayed, $left]);
    $session->for->users()->updateExistingPivot($left->id, ['left_at' => now()]);

    RecordOrganizationInvoiceLineForSessionAction::new()->execute($session);

    expect(OrganizationInvoiceLine::query()->sole()->user_id)->toBe($stayed->id);
});

test('recording the same group session twice adds no lines', function () {
    $organization = rgiOrganization();
    $counsellor = rgiCounsellor($organization, ['type' => OrganizationCounsellorCompensationTypeEnum::fixed->value, 'amount' => 2000, 'currency' => 'GHS']);
    $session = rgiHeldGroupSession([$counsellor, rgiCounsellor($organization, ['type' => OrganizationCounsellorCompensationTypeEnum::free->value])], [rgiMember($organization), rgiMember($organization)]);

    RecordOrganizationInvoiceLineForSessionAction::new()->execute($session);
    RecordOrganizationInvoiceLineForSessionAction::new()->execute($session);

    $this->assertDatabaseCount('organization_invoice_lines', 4);
});

test('the organisation sees a group session\'s line as a group session, never naming the member', function () {
    $organization = rgiOrganization();
    $counsellor = rgiCounsellor($organization, ['type' => OrganizationCounsellorCompensationTypeEnum::fixed->value, 'amount' => 2000, 'currency' => 'GHS']);
    $member = rgiMember($organization);
    $session = rgiHeldGroupSession([$counsellor], [$member]);
    $session->update(['start_time' => now()->setDate(2026, 2, 3)]);

    RecordOrganizationInvoiceLineForSessionAction::new()->execute($session);

    $line = (new OrganizationInvoiceLineResource(OrganizationInvoiceLine::query()->with('session')->sole()))->resolve();
    expect($line['sessionLabel'])->toBe('Group session on 3 Feb 2026')
        ->and(json_encode($line))->not->toContain((string) $member->username)
        ->and($line)->not->toHaveKey('userId');
});

test('confirming a group session as held bills it, through the real status change', function () {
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
        ->and(OrganizationInvoiceLine::query()->sole()->only(['session_id', 'counsellor_id', 'user_id']))
        ->toBe(['session_id' => $session->id, 'counsellor_id' => $counsellor->id, 'user_id' => $member->id]);
});

test('ending a held session again bills nobody new -- not a member or counsellor who joined since', function () {
    $organization = rgiOrganization();
    $terms = ['type' => OrganizationCounsellorCompensationTypeEnum::fixed->value, 'amount' => 2000, 'currency' => 'GHS'];
    $counsellor = rgiCounsellor($organization, $terms);
    $session = rgiHeldGroupSession([$counsellor], [rgiMember($organization)]);
    RecordOrganizationInvoiceLineForSessionAction::new()->execute($session);
    $before = OrganizationInvoiceLine::query()->get(['id', 'net_amount', 'fee_amount'])->toArray();

    $session->for->users()->attach(rgiMember($organization)->id, ['anonymous' => false, 'was_minor_at_join' => false, 'created_at' => now()->subDay()]);
    $session->for->counsellors()->attach(rgiCounsellor($organization, $terms)->id, ['state' => 'ACTIVE', 'role' => 'NORMAL']);
    RecordOrganizationInvoiceLineForSessionAction::new()->execute($session->fresh());

    expect(OrganizationInvoiceLine::query()->get(['id', 'net_amount', 'fee_amount'])->toArray())->toBe($before);
});

test('a member who joined after the session ended is not billed for it', function () {
    $organization = rgiOrganization();
    $counsellor = rgiCounsellor($organization, ['type' => OrganizationCounsellorCompensationTypeEnum::fixed->value, 'amount' => 2000, 'currency' => 'GHS']);
    $wasThere = rgiMember($organization);
    $session = rgiHeldGroupSession([$counsellor], [$wasThere]);
    $session->update(['start_time' => now()->subHours(3), 'end_time' => now()->subHours(2)]);
    $session->for->users()->updateExistingPivot($wasThere->id, ['created_at' => now()->subDay()]);
    $session->for->users()->attach(rgiMember($organization)->id, ['anonymous' => false, 'was_minor_at_join' => false]);

    RecordOrganizationInvoiceLineForSessionAction::new()->execute($session);

    expect(OrganizationInvoiceLine::query()->sole()->user_id)->toBe($wasThere->id);
});

test('a free group bills nobody', function () {
    $organization = rgiOrganization();
    $counsellor = rgiCounsellor($organization, ['type' => OrganizationCounsellorCompensationTypeEnum::fixed->value, 'amount' => 2000, 'currency' => 'GHS']);
    $session = rgiHeldGroupSession([$counsellor], [rgiMember($organization)], ['payment_type' => 'FREE']);

    RecordOrganizationInvoiceLineForSessionAction::new()->execute($session);

    $this->assertDatabaseCount('organization_invoice_lines', 0);
});

// SCRUM-595 (was: each organisation's fixed rate, shared): each member's organisation pays the listed price for them.
test('members covered by different organisations each go on their own organisation\'s invoice', function () {
    $first = rgiOrganization();
    $second = rgiOrganization();
    $counsellor = rgiCounsellor($first, ['type' => OrganizationCounsellorCompensationTypeEnum::fixed->value, 'amount' => 2000, 'currency' => 'GHS']);
    $ofFirst = rgiMember($first);
    $ofSecond = rgiMember($second);
    $session = rgiHeldGroupSession([$counsellor], [$ofFirst, $ofSecond]);

    RecordOrganizationInvoiceLineForSessionAction::new()->execute($session);

    $lines = OrganizationInvoiceLine::query()->with('organizationInvoice')->get()->keyBy('user_id');
    expect($lines)->toHaveCount(2)
        ->and($lines[$ofFirst->id]->organizationInvoice->organization_id)->toBe($first->id)
        ->and($lines[$ofFirst->id]->net_amount)->toBe(9000)
        ->and($lines[$ofSecond->id]->organizationInvoice->organization_id)->toBe($second->id)
        ->and($lines[$ofSecond->id]->net_amount)->toBe(9000);
});

test('one of the group\'s own counsellors is never billed as a member', function () {
    $organization = rgiOrganization();
    $counsellor = rgiCounsellor($organization, ['type' => OrganizationCounsellorCompensationTypeEnum::fixed->value, 'amount' => 2000, 'currency' => 'GHS']);
    $member = rgiMember($organization);
    $colleague = rgiCounsellor($organization, ['type' => OrganizationCounsellorCompensationTypeEnum::free->value]);
    $colleagueAsMember = OrganizationMember::factory()->create(['organization_id' => $organization->id, 'user_id' => $colleague->user_id]);
    OrganizationMemberBillingConfig::factory()->create(['group_place_cap_amount' => 100000000, 'group_place_cap_currency' => 'GHS',
        'organization_member_id' => $colleagueAsMember->id,
        'mode' => OrganizationMemberBillingModeEnum::retainer->value,
    ]);
    $session = rgiHeldGroupSession([$counsellor, $colleague], [$member, $colleague->user]);

    RecordOrganizationInvoiceLineForSessionAction::new()->execute($session);

    expect(OrganizationInvoiceLine::query()->pluck('user_id')->unique()->values()->all())->toBe([$member->id]);
});

test('ending a held group session again never bills it -- not even one that has no lines yet', function () {
    $organization = rgiOrganization();
    $counsellor = rgiCounsellor($organization, ['type' => OrganizationCounsellorCompensationTypeEnum::fixed->value, 'amount' => 2000, 'currency' => 'GHS']);
    $session = rgiHeldGroupSession([$counsellor], [rgiMember($organization)]);
    // Held before this was billed (a group session held before SCRUM-420): no lines.
    $session->update(['status' => SessionStatusEnum::held->value]);

    ChangeSessionStatusAction::new()->execute(
        CreateSessionDTO::new()->fromArray(['session' => $session, 'user' => $counsellor->user]),
        SessionStatusEnum::held->value
    );

    $this->assertDatabaseCount('organization_invoice_lines', 0);
});

test('a counsellor who joined the group after the session ended is not billed for it', function () {
    $organization = rgiOrganization();
    $terms = ['type' => OrganizationCounsellorCompensationTypeEnum::fixed->value, 'amount' => 2000, 'currency' => 'GHS'];
    $ranIt = rgiCounsellor($organization, $terms);
    $member = rgiMember($organization);
    $session = rgiHeldGroupSession([$ranIt], [$member]);
    $session->update(['start_time' => now()->subHours(3), 'end_time' => now()->subHours(2)]);
    $session->for->users()->updateExistingPivot($member->id, ['created_at' => now()->subDay()]);
    $session->for->counsellors()->attach(rgiCounsellor($organization, $terms)->id, ['state' => 'ACTIVE', 'role' => 'NORMAL']);

    RecordOrganizationInvoiceLineForSessionAction::new()->execute($session);

    expect(OrganizationInvoiceLine::query()->sole()->counsellor_id)->toBe($ranIt->id);
});

test('a group session that ended before, reopened and ended again, is never billed', function () {
    $organization = rgiOrganization();
    $counsellor = rgiCounsellor($organization, ['type' => OrganizationCounsellorCompensationTypeEnum::fixed->value, 'amount' => 2000, 'currency' => 'GHS']);
    $session = rgiHeldGroupSession([$counsellor], [rgiMember($organization)]);
    // Ended (and held) once already, then taken back through in_session to held_confirmation.
    $session->update(['status' => SessionStatusEnum::held_confirmation->value, 'ended_at' => now()->subWeek()]);

    ChangeSessionStatusAction::new()->execute(
        CreateSessionDTO::new()->fromArray(['session' => $session, 'user' => $counsellor->user]),
        SessionStatusEnum::held->value
    );

    $this->assertDatabaseCount('organization_invoice_lines', 0);
});

// SCRUM-535 (security S-M1): whether each member was anonymous in the group is kept on their line, as it was then.
test('each line snapshots whether its member was anonymous in the group', function () {
    $organization = rgiOrganization();
    $counsellor = rgiCounsellor($organization, ['type' => OrganizationCounsellorCompensationTypeEnum::fixed->value, 'amount' => 2000, 'currency' => 'GHS']);
    $named = rgiMember($organization);
    $anonymous = rgiMember($organization);
    $session = rgiHeldGroupSession([$counsellor], [$named, $anonymous], ['anonymous' => false]);
    $session->for->users()->updateExistingPivot($anonymous->id, ['anonymous' => true]);

    RecordOrganizationInvoiceLineForSessionAction::new()->execute($session->fresh());

    $lines = OrganizationInvoiceLine::query()->get()->keyBy('user_id');
    expect($lines[$named->id]->member_anonymous)->toBeFalse()
        ->and($lines[$anonymous->id]->member_anonymous)->toBeTrue();

    // An anonymous group: every member's line.
    $anonymousGroup = rgiHeldGroupSession([$counsellor], [$named], ['anonymous' => true]);
    RecordOrganizationInvoiceLineForSessionAction::new()->execute($anonymousGroup);
    expect(OrganizationInvoiceLine::query()->where('session_id', $anonymousGroup->id)->sole()->member_anonymous)->toBeTrue();
});
