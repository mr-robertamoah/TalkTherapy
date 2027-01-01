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

// SCRUM-596 taught a retainer to bill group therapy right (once per member for a group paid per therapy, never a FREE
// session, nothing while group therapy is left out). SCRUM-616 (the product owner's decision, 2027-01-01) replaced that
// rule: a retainer covers one-to-one therapy only and bills no group session at all -- so the SCRUM-596 billing tests here
// became "bills nothing" tests (the rule they checked no longer exists), real and simulated payments alike. Lines from
// before are found by organizations:report-group-overbilling: SCRUM-596's reasons first, then retainer_covers_no_groups.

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

test('a retainer bills no group session, whatever the group is paid per -- even with an older config that includes groups and a cap', function (bool $simulated, string $per) {
    $o = rgbOrganization();
    $member = rgbMember($o['organization']);
    $other = rgbMember($o['organization']);
    $group = rgbGroup($o['counsellor'], [$member, $other], per: $per, simulated: $simulated);

    rgbHeld($group);
    rgbHeld($group);

    expect(OrganizationInvoiceLine::query()->count())->toBe(0)
        ->and(OrganizationInvoice::query()->count())->toBe(0);
})->with('rgb_payments')->with(['per therapy' => 'PER_THERAPY', 'per session' => 'PER_SESSION']);

test('the retainer neither covers a group nor opens its gate, while the same config still covers a one-to-one therapy', function (bool $simulated) {
    $o = rgbOrganization();
    $member = rgbMember($o['organization']);
    $group = rgbGroup($o['counsellor'], [$member], per: 'PER_SESSION', simulated: $simulated);

    $session = rgbHeld($group);

    expect(GetRetainerCoveringOrganizationAction::new()->execute($group, $member))->toBeNull()
        ->and(EnsureStrictPaymentGateSatisfiedAction::new()->retainerBlocks($group, $member))->toBeNull()
        ->and(EnsureStrictPaymentGateSatisfiedAction::new()->paidSessionIds($member, [$session->id]))->toBe([]);

    $therapy = Therapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $member->id, 'counsellor_id' => $o['counsellor']->id]);
    expect(GetRetainerCoveringOrganizationAction::new()->execute($therapy, $member)?->id)->toBe($o['organization']->id);
})->with('rgb_payments');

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
    // SCRUM-616: the member's one kept bill is listed too -- a retainer covers no group now -- settled, so nothing to do.
    expect($rows->all())->toBe([
        $kept->id => [FindOverBilledGroupInvoiceLinesAction::RETAINER_COVERS_NO_GROUPS, false],
        $repeatSettled->id => [FindOverBilledGroupInvoiceLinesAction::PER_THERAPY_REPEAT, false],
        $repeatOpen->id => [FindOverBilledGroupInvoiceLinesAction::PER_THERAPY_REPEAT, true],
        $freeLine->id => [FindOverBilledGroupInvoiceLinesAction::FREE_SESSION, true],
        $leftOutLine->id => [FindOverBilledGroupInvoiceLinesAction::GROUPS_NOT_INCLUDED, true],
    ]);

    // Without --fix it changes nothing, and says what needs doing (fixable lines left: exit 1).
    $this->artisan('organizations:report-group-overbilling')
        ->expectsOutputToContain('credit by hand')
        ->expectsOutputToContain('settled under the earlier rule -- nothing to do')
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
    expect($rows->map(fn (array $row) => [$row['line']->id, $row['reason'], $row['fixable']])->all())->toBe([
        [$earlierUnsettled->id, FindOverBilledGroupInvoiceLinesAction::PER_THERAPY_REPEAT, true],
        // SCRUM-616: the paid one is listed as billed under the earlier rule (settled: nothing to do).
        [$paid->id, FindOverBilledGroupInvoiceLinesAction::RETAINER_COVERS_NO_GROUPS, false],
    ]);

    $this->artisan('organizations:report-group-overbilling --fix')
        ->expectsOutputToContain('Removed 1 line(s)')
        ->expectsOutputToContain("Kept 1 invoice(s) left with no lines, because a settlement payment was recorded against them: {$failed->id}.")
        ->assertExitCode(0);

    expect(OrganizationInvoiceLine::query()->pluck('id')->all())->toBe([$paid->id])
        ->and(OrganizationInvoice::query()->whereKey($failed->id)->exists())->toBeTrue();
});

test('a line billed while the member\'s config left groups out is still reported as such, and no new session is billed', function () {
    $o = rgbOrganization();
    $user = User::factory()->adult()->create();
    $membership = OrganizationMember::factory()->create(['organization_id' => $o['organization']->id, 'user_id' => $user->id]);
    OrganizationMemberBillingConfig::factory()->create(['group_place_cap_amount' => 100000000, 'group_place_cap_currency' => 'GHS', 'organization_member_id' => $membership->id, 'include_group_therapies' => false, 'effective_from' => now()->subMonths(2)]);
    $group = rgbGroup($o['counsellor'], [$user]);
    $old = Session::factory()->create(['for_id' => $group->id, 'for_type' => GroupTherapy::class, 'payment_type' => 'PAID']);
    $wrong = rgbOldLine(rgbInvoice($o['organization'], OrganizationInvoiceStatusEnum::settled->value), $old, $user, $o['counsellor']);
    $wrong->forceFill(['created_at' => now()->subMonth()])->save();
    OrganizationMemberBillingConfig::factory()->create(['group_place_cap_amount' => 100000000, 'group_place_cap_currency' => 'GHS', 'organization_member_id' => $membership->id, 'include_group_therapies' => true, 'effective_from' => now()->subDay()]);

    $session = rgbHeld($group);

    expect(OrganizationInvoiceLine::query()->where('session_id', $session->id)->count())->toBe(0)
        ->and(FindOverBilledGroupInvoiceLinesAction::new()->execute()->map(fn (array $row) => [$row['line']->id, $row['reason']])->all())
        ->toBe([[$wrong->id, FindOverBilledGroupInvoiceLinesAction::GROUPS_NOT_INCLUDED]]);
});

// SCRUM-616: a retainer line for a session of a group paid per session, rightly billed under the earlier rule.
test('an unsettled group line from the earlier rule is listed; --fix removes a simulated one, a real one only with --include-old-rule', function (bool $simulated) {
    $o = rgbOrganization();
    $member = rgbMember($o['organization']);
    $group = rgbGroup($o['counsellor'], [$member], per: 'PER_SESSION', simulated: $simulated);
    $session = Session::factory()->create(['for_id' => $group->id, 'for_type' => GroupTherapy::class, 'payment_type' => 'PAID']);
    $invoice = rgbInvoice($o['organization'], OrganizationInvoiceStatusEnum::open->value, simulated: $simulated, period: '2026-12-01');
    $line = rgbOldLine($invoice, $session, $member, $o['counsellor']);

    expect(FindOverBilledGroupInvoiceLinesAction::new()->execute()->map(fn (array $row) => [$row['line']->id, $row['reason'], $row['fixable']])->all())
        ->toBe([[$line->id, FindOverBilledGroupInvoiceLinesAction::RETAINER_COVERS_NO_GROUPS, true]]);

    if ($simulated) {
        $this->artisan('organizations:report-group-overbilling')
            ->expectsOutputToContain('retainer_covers_no_groups | remove with --fix')
            ->assertExitCode(0);
        $this->artisan('organizations:report-group-overbilling --fix')
            ->expectsOutputToContain('Removed 1 line(s)')
            ->assertExitCode(0);
        expect(OrganizationInvoiceLine::query()->whereKey($line->id)->exists())->toBeFalse();

        return;
    }

    // Real: --fix alone leaves it, listed for the product owner, exit 1; only --include-old-rule removes it (review).
    $this->artisan('organizations:report-group-overbilling --fix')
        ->expectsOutputToContain('real: ask the product owner')
        ->assertExitCode(1);
    expect(OrganizationInvoiceLine::query()->whereKey($line->id)->exists())->toBeTrue();

    $this->artisan('organizations:report-group-overbilling --fix --include-old-rule')
        ->expectsOutputToContain('Removed 1 line(s)')
        ->assertExitCode(0);
    expect(OrganizationInvoiceLine::query()->whereKey($line->id)->exists())->toBeFalse();
})->with('rgb_payments');

test('the report is quiet when nothing is over-billed, and counts a simulated settled line apart', function () {
    $this->artisan('organizations:report-group-overbilling')
        ->expectsOutputToContain('No retainer invoice line bills a group therapy.')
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

// SCRUM-616: the recorder writes no group line now, so nothing new is ever reported.
test('group sessions held now add nothing to the report', function (bool $simulated) {
    $o = rgbOrganization();
    $member = rgbMember($o['organization']);
    $group = rgbGroup($o['counsellor'], [$member], simulated: $simulated);
    rgbHeld($group);
    rgbHeld($group);
    rgbHeld(rgbGroup($o['counsellor'], [$member], per: 'PER_SESSION', simulated: $simulated));

    expect(OrganizationInvoiceLine::query()->count())->toBe(0)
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
