<?php

use App\Actions\Organization\FindOverBilledGroupInvoiceLinesAction;
use App\Actions\Organization\GetRetainerCoveringOrganizationAction;
use App\Actions\Organization\RecordOrganizationInvoiceLineForSessionAction;
use App\Actions\Transaction\EnsureStrictPaymentGateSatisfiedAction;
use App\Enums\OrganizationCounsellorCompensationTypeEnum;
use App\Enums\OrganizationCounsellorStatusEnum;
use App\Enums\OrganizationInvoiceStatusEnum;
use App\Enums\OrganizationMemberBillingModeEnum;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\Organization;
use App\Models\OrganizationCounsellor;
use App\Models\OrganizationCounsellorCompensation;
use App\Models\OrganizationInvoice;
use App\Models\OrganizationInvoiceLine;
use App\Models\OrganizationMember;
use App\Models\OrganizationMemberBillingConfig;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;

// SCRUM-596: a retainer bills group therapy right -- a group paid for once per therapy once per covered member (on the
// first held session they are covered for), never a FREE session, and nothing at all while the member's billing config
// leaves group therapy out (which also keeps the retainer from opening the group's payment gate). Real and simulated
// payments alike. Lines from before the fix are found by organizations:report-group-overbilling.

beforeEach(fn () => config(['settings.platform_fee_percentage' => 10]));

dataset('rgb_payments', [
    'real payments' => [false],
    'simulated payments' => [true],
]);

/** @return array{organization: Organization, counsellor: Counsellor} */
function rgbOrganization(): array
{
    $organization = Organization::factory()->create(['is_consumer' => true, 'verified_at' => now()]);
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
    $affiliation = OrganizationCounsellor::factory()->create([
        'organization_id' => $organization->id, 'counsellor_id' => $counsellor->id, 'status' => OrganizationCounsellorStatusEnum::active->value,
    ]);
    OrganizationCounsellorCompensation::factory()->create([
        'organization_counsellor_id' => $affiliation->id, 'type' => OrganizationCounsellorCompensationTypeEnum::fixed->value, 'amount' => 2000, 'currency' => 'GHS',
    ]);

    return compact('organization', 'counsellor');
}

function rgbMember(Organization $organization, bool $includeGroups = true): User
{
    $user = User::factory()->adult()->create();
    $member = OrganizationMember::factory()->create(['organization_id' => $organization->id, 'user_id' => $user->id]);
    OrganizationMemberBillingConfig::factory()->create(['group_place_cap_amount' => 100000000, 'group_place_cap_currency' => 'GHS',
        'organization_member_id' => $member->id,
        'mode' => OrganizationMemberBillingModeEnum::retainer->value,
        'include_group_therapies' => $includeGroups,
        'effective_from' => now()->subMonth(),
    ]);

    return $user;
}

function rgbGroup(Counsellor $counsellor, array $members, string $per = 'PER_THERAPY', bool $simulated = false): GroupTherapy
{
    $group = GroupTherapy::factory()->create([
        'accepts_sponsored_members' => true, // SCRUM-595: the creator accepts organisation-sponsored members.
        'addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id, 'payment_type' => 'PAID',
        'payment_data' => ['per' => $per, 'amount' => 300, 'currency' => 'GHS', 'strictPaymentGate' => true],
        'payments_simulated_at' => $simulated ? now()->subDay() : null,
    ]);

    foreach ($members as $member) {
        $group->users()->attach($member->id, ['anonymous' => false, 'was_minor_at_join' => false, 'created_at' => now()->subMonth()]);
    }

    return $group;
}

function rgbHeld(GroupTherapy $group, string $paymentType = 'PAID'): Session
{
    $session = Session::factory()->create([
        'for_id' => $group->id, 'for_type' => GroupTherapy::class, 'payment_type' => $paymentType,
        'start_time' => now()->subHours(2), 'end_time' => now()->subHour(),
    ]);
    RecordOrganizationInvoiceLineForSessionAction::new()->execute($session);

    return $session;
}

test('a group paid for once per therapy bills each covered member once, on their first held session', function (bool $simulated) {
    $o = rgbOrganization();
    $member = rgbMember($o['organization']);
    $other = rgbMember($o['organization']);
    $group = rgbGroup($o['counsellor'], [$member, $other], simulated: $simulated);

    $first = rgbHeld($group);
    rgbHeld($group);
    rgbHeld($group);

    $lines = OrganizationInvoiceLine::query()->get();
    expect($lines)->toHaveCount(2)
        ->and($lines->pluck('session_id')->unique()->all())->toBe([$first->id])
        ->and($lines->pluck('per_therapy_group_id')->unique()->all())->toBe([$group->id])
        ->and($lines->pluck('user_id')->sort()->values()->all())->toBe(collect([$member->id, $other->id])->sort()->values()->all())
        ->and(OrganizationInvoice::query()->sole()->is_simulated)->toBe($simulated);
})->with('rgb_payments');

test('a member first covered later is billed once, on the first held session they are covered for', function () {
    $o = rgbOrganization();
    $covered = rgbMember($o['organization']);
    $later = User::factory()->adult()->create();
    $group = rgbGroup($o['counsellor'], [$covered, $later]);

    rgbHeld($group);
    $member = OrganizationMember::factory()->create(['organization_id' => $o['organization']->id, 'user_id' => $later->id]);
    OrganizationMemberBillingConfig::factory()->create(['group_place_cap_amount' => 100000000, 'group_place_cap_currency' => 'GHS', 'organization_member_id' => $member->id, 'effective_from' => now()->subMinute()]);
    $second = rgbHeld($group);
    rgbHeld($group);

    expect(OrganizationInvoiceLine::query()->where('user_id', $later->id)->pluck('session_id')->all())->toBe([$second->id])
        ->and(OrganizationInvoiceLine::query()->where('user_id', $covered->id)->count())->toBe(1);
});

test('held again, the same session bills nothing more -- and a second line for a member is refused by the database', function () {
    $o = rgbOrganization();
    $member = rgbMember($o['organization']);
    $group = rgbGroup($o['counsellor'], [$member]);
    $session = rgbHeld($group);
    RecordOrganizationInvoiceLineForSessionAction::new()->execute($session);

    $line = OrganizationInvoiceLine::query()->sole();
    $other = Session::factory()->create(['for_id' => $group->id, 'for_type' => GroupTherapy::class, 'payment_type' => 'PAID']);

    // Two of its sessions held at the same moment, each past the "already billed" check: the unique key stops the second.
    expect(fn () => OrganizationInvoiceLine::query()->create([
        ...$line->only(['organization_invoice_id', 'user_id', 'counsellor_id', 'per_therapy_group_id', 'net_amount', 'fee_amount', 'currency']),
        'session_id' => $other->id,
    ]))->toThrow(UniqueConstraintViolationException::class);
});

test('a group paid for per session still bills each held session', function (bool $simulated) {
    $o = rgbOrganization();
    $member = rgbMember($o['organization']);
    $group = rgbGroup($o['counsellor'], [$member], per: 'PER_SESSION', simulated: $simulated);

    rgbHeld($group);
    rgbHeld($group);

    expect(OrganizationInvoiceLine::query()->count())->toBe(2)
        ->and(OrganizationInvoiceLine::query()->whereNotNull('per_therapy_group_id')->count())->toBe(0);
})->with('rgb_payments');

test('a FREE session of a paid group is never billed', function (bool $simulated, string $per) {
    $o = rgbOrganization();
    $member = rgbMember($o['organization']);
    $group = rgbGroup($o['counsellor'], [$member], per: $per, simulated: $simulated);

    rgbHeld($group, 'FREE');

    expect(OrganizationInvoiceLine::query()->count())->toBe(0);

    // A FREE session first doesn't use up a per-therapy group's one bill either.
    rgbHeld($group);
    expect(OrganizationInvoiceLine::query()->count())->toBe(1);
})->with('rgb_payments')->with(['per therapy' => 'PER_THERAPY', 'per session' => 'PER_SESSION']);

test('with group therapy left out of the billing config, the retainer neither bills the group nor opens its gate', function (bool $simulated) {
    $o = rgbOrganization();
    $member = rgbMember($o['organization'], includeGroups: false);
    $group = rgbGroup($o['counsellor'], [$member], per: 'PER_SESSION', simulated: $simulated);

    $session = rgbHeld($group);

    expect(OrganizationInvoiceLine::query()->count())->toBe(0)
        ->and(GetRetainerCoveringOrganizationAction::new()->execute($group, $member))->toBeNull()
        ->and(EnsureStrictPaymentGateSatisfiedAction::new()->retainerBlocks($group, $member))->toBeNull()
        ->and(EnsureStrictPaymentGateSatisfiedAction::new()->paidSessionIds($member, [$session->id]))->toBe([]);

    // The same config still covers a one-to-one therapy (group therapy is all it leaves out).
    $therapy = Therapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $member->id, 'counsellor_id' => $o['counsellor']->id]);
    expect(GetRetainerCoveringOrganizationAction::new()->execute($therapy, $member)?->id)->toBe($o['organization']->id);
})->with('rgb_payments');

test('with group therapy included, the retainer covers the group\'s gate', function () {
    $o = rgbOrganization();
    $member = rgbMember($o['organization']);
    $group = rgbGroup($o['counsellor'], [$member], per: 'PER_SESSION');

    expect(GetRetainerCoveringOrganizationAction::new()->execute($group, $member)?->id)->toBe($o['organization']->id);
});

// The report of lines billed before the fix.

// A line as the old code wrote it: for $session, $member, on $invoice.
function rgbOldLine(OrganizationInvoice $invoice, Session $session, User $member, Counsellor $counsellor): OrganizationInvoiceLine
{
    return OrganizationInvoiceLine::query()->create([
        'organization_invoice_id' => $invoice->id, 'session_id' => $session->id, 'user_id' => $member->id,
        'counsellor_id' => $counsellor->id, 'net_amount' => 2000, 'fee_amount' => 3000, 'currency' => 'GHS',
    ]);
}

function rgbInvoice(Organization $organization, string $status, bool $simulated = false, string $period = '2026-11-01'): OrganizationInvoice
{
    $invoice = OrganizationInvoice::factory()->create([
        'organization_id' => $organization->id, 'currency' => 'GHS', 'period_start' => $period, 'period_end' => now()->parse($period)->endOfMonth()->toDateString(),
        'status' => $status,
    ]);
    $invoice->forceFill(['is_simulated' => $simulated])->save();

    return $invoice;
}

test('the report lists per-therapy repeats, FREE sessions and left-out groups; --fix removes only unsettled ones', function () {
    $o = rgbOrganization();
    $member = rgbMember($o['organization']);
    $leftOut = rgbMember($o['organization'], includeGroups: false);
    $perTherapy = rgbGroup($o['counsellor'], [$member, $leftOut]);
    $sessions = collect(range(1, 3))->map(fn () => Session::factory()->create(['for_id' => $perTherapy->id, 'for_type' => GroupTherapy::class, 'payment_type' => 'PAID']));
    $free = Session::factory()->create(['for_id' => $perTherapy->id, 'for_type' => GroupTherapy::class, 'payment_type' => 'FREE']);
    $open = rgbInvoice($o['organization'], OrganizationInvoiceStatusEnum::open->value, period: '2026-12-01');
    $settled = rgbInvoice($o['organization'], OrganizationInvoiceStatusEnum::settled->value);

    $kept = rgbOldLine($settled, $sessions[0], $member, $o['counsellor']);
    $repeatSettled = rgbOldLine($settled, $sessions[1], $member, $o['counsellor']);
    $repeatOpen = rgbOldLine($open, $sessions[2], $member, $o['counsellor']);
    $freeLine = rgbOldLine($open, $free, $member, $o['counsellor']);
    $leftOutLine = rgbOldLine($open, $sessions[0], $leftOut, $o['counsellor']);

    $rows = FindOverBilledGroupInvoiceLinesAction::new()->execute()->mapWithKeys(fn (array $row) => [$row['line']->id => [$row['reason'], $row['fixable']]]);
    expect($rows->all())->toBe([
        $repeatSettled->id => [FindOverBilledGroupInvoiceLinesAction::PER_THERAPY_REPEAT, false],
        $repeatOpen->id => [FindOverBilledGroupInvoiceLinesAction::PER_THERAPY_REPEAT, true],
        $freeLine->id => [FindOverBilledGroupInvoiceLinesAction::FREE_SESSION, true],
        $leftOutLine->id => [FindOverBilledGroupInvoiceLinesAction::GROUPS_NOT_INCLUDED, true],
    ]);

    // Without --fix it changes nothing, and says what needs doing (fixable lines left: exit 1).
    $this->artisan('organizations:report-group-overbilling')
        ->expectsOutputToContain('credit by hand')
        ->expectsOutputToContain('remove with --fix')
        ->assertExitCode(1);
    expect(OrganizationInvoiceLine::query()->count())->toBe(5);

    // The open invoice is left with no lines, and nothing was paid against it: it goes too. What is left is a settled line
    // to credit by hand, which is not something the command can act on -- exit 0.
    $this->artisan('organizations:report-group-overbilling --fix')
        ->expectsOutputToContain('Removed 3 line(s)')
        ->expectsOutputToContain("Deleted 1 invoice(s) left with no lines: {$open->id}.")
        ->expectsOutputToContain('credit by hand')
        ->assertExitCode(0);

    expect(OrganizationInvoiceLine::query()->pluck('id')->sort()->values()->all())->toBe([$kept->id, $repeatSettled->id])
        ->and(OrganizationInvoice::query()->whereKey($open->id)->exists())->toBeFalse()
        ->and(OrganizationInvoice::query()->whereKey($settled->id)->exists())->toBeTrue();
});

test('a line on a settled invoice is kept as the member\'s bill, and the earlier unsettled one is the repeat', function () {
    $o = rgbOrganization();
    $member = rgbMember($o['organization']);
    $group = rgbGroup($o['counsellor'], [$member]);
    [$first, $second] = collect(range(1, 2))->map(fn () => Session::factory()->create(['for_id' => $group->id, 'for_type' => GroupTherapy::class, 'payment_type' => 'PAID']))->all();
    $failed = rgbInvoice($o['organization'], OrganizationInvoiceStatusEnum::failed->value, period: '2026-12-01');
    $settled = rgbInvoice($o['organization'], OrganizationInvoiceStatusEnum::settled->value);

    $earlierUnsettled = rgbOldLine($failed, $first, $member, $o['counsellor']);
    $paid = rgbOldLine($settled, $second, $member, $o['counsellor']);
    // A settlement attempt recorded against the failed invoice: kept as history when its last line goes.
    Transaction::factory()->create(['for_type' => OrganizationInvoice::class, 'for_id' => $failed->id, 'user_id' => $member->id, 'status' => 'FAILED', 'amount' => 5000, 'currency' => 'GHS']);

    $rows = FindOverBilledGroupInvoiceLinesAction::new()->execute();
    expect($rows->map(fn (array $row) => [$row['line']->id, $row['reason']])->all())
        ->toBe([[$earlierUnsettled->id, FindOverBilledGroupInvoiceLinesAction::PER_THERAPY_REPEAT]]);

    $this->artisan('organizations:report-group-overbilling --fix')
        ->expectsOutputToContain('Removed 1 line(s)')
        ->expectsOutputToContain("Kept 1 invoice(s) left with no lines, because a settlement payment was recorded against them: {$failed->id}.")
        ->assertExitCode(0);

    expect(OrganizationInvoiceLine::query()->pluck('id')->all())->toBe([$paid->id])
        ->and(OrganizationInvoice::query()->whereKey($failed->id)->exists())->toBeTrue();
});

test('a line billed while the member\'s config left groups out is not the member\'s bill: they are billed on their next session', function () {
    $o = rgbOrganization();
    $user = User::factory()->adult()->create();
    $membership = OrganizationMember::factory()->create(['organization_id' => $o['organization']->id, 'user_id' => $user->id]);
    OrganizationMemberBillingConfig::factory()->create(['group_place_cap_amount' => 100000000, 'group_place_cap_currency' => 'GHS', 'organization_member_id' => $membership->id, 'include_group_therapies' => false, 'effective_from' => now()->subMonths(2)]);
    $group = rgbGroup($o['counsellor'], [$user]);
    $old = Session::factory()->create(['for_id' => $group->id, 'for_type' => GroupTherapy::class, 'payment_type' => 'PAID']);
    $wrong = rgbOldLine(rgbInvoice($o['organization'], OrganizationInvoiceStatusEnum::settled->value), $old, $user, $o['counsellor']);
    $wrong->forceFill(['created_at' => now()->subMonth()])->save();
    // Groups are included from yesterday on.
    OrganizationMemberBillingConfig::factory()->create(['group_place_cap_amount' => 100000000, 'group_place_cap_currency' => 'GHS', 'organization_member_id' => $membership->id, 'include_group_therapies' => true, 'effective_from' => now()->subDay()]);

    $session = rgbHeld($group);

    expect(OrganizationInvoiceLine::query()->where('session_id', $session->id)->where('user_id', $user->id)->count())->toBe(1)
        ->and(FindOverBilledGroupInvoiceLinesAction::new()->execute()->map(fn (array $row) => [$row['line']->id, $row['reason']])->all())
        ->toBe([[$wrong->id, FindOverBilledGroupInvoiceLinesAction::GROUPS_NOT_INCLUDED]]);
});

test('the report is quiet when nothing is over-billed, and counts a simulated settled line apart', function () {
    $this->artisan('organizations:report-group-overbilling')
        ->expectsOutputToContain('No retainer invoice line over-bills a group therapy.')
        ->assertExitCode(0);

    $o = rgbOrganization();
    $member = rgbMember($o['organization']);
    $group = rgbGroup($o['counsellor'], [$member], simulated: true);
    $free = Session::factory()->create(['for_id' => $group->id, 'for_type' => GroupTherapy::class, 'payment_type' => 'FREE']);
    rgbOldLine(rgbInvoice($o['organization'], OrganizationInvoiceStatusEnum::settled->value, simulated: true), $free, $member, $o['counsellor']);

    // Simulated: no money moved, so nothing for anyone to act on.
    $this->artisan('organizations:report-group-overbilling')
        ->expectsOutputToContain('1 simulated')
        ->assertExitCode(0);
});

test('lines recorded by the fixed code are never reported', function (bool $simulated) {
    $o = rgbOrganization();
    $member = rgbMember($o['organization']);
    $group = rgbGroup($o['counsellor'], [$member], simulated: $simulated);
    rgbHeld($group);
    rgbHeld($group);
    rgbHeld(rgbGroup($o['counsellor'], [$member], per: 'PER_SESSION', simulated: $simulated));

    expect(OrganizationInvoiceLine::query()->count())->toBe(2)
        ->and(FindOverBilledGroupInvoiceLinesAction::new()->execute())->toBeEmpty();
})->with('rgb_payments');

test('--fix leaves an emptied invoice in place while its period is running, or when it was opened while payments were simulated', function (string $case) {
    $o = rgbOrganization();
    $member = rgbMember($o['organization']);
    $group = rgbGroup($o['counsellor'], [$member]);
    $free = Session::factory()->create(['for_id' => $group->id, 'for_type' => GroupTherapy::class, 'payment_type' => 'FREE']);
    $invoice = $case === 'current period'
        ? rgbInvoice($o['organization'], OrganizationInvoiceStatusEnum::open->value, period: now()->startOfMonth()->toDateString())
        : rgbInvoice($o['organization'], OrganizationInvoiceStatusEnum::open->value, simulated: true, period: '2026-11-01');
    if ($case === 'opened while simulated') {
        $invoice->forceFill(['opened_while_simulated' => true])->save();
    }
    $line = rgbOldLine($invoice, $free, $member, $o['counsellor']);

    $this->artisan('organizations:report-group-overbilling --fix')
        ->expectsOutputToContain('Removed 1 line(s)')
        ->expectsOutputToContain('Left 1 invoice(s) empty')
        ->assertExitCode(0);

    expect(OrganizationInvoiceLine::query()->whereKey($line->id)->exists())->toBeFalse()
        ->and(OrganizationInvoice::query()->whereKey($invoice->id)->exists())->toBeTrue();
})->with(['current period', 'opened while simulated']);
