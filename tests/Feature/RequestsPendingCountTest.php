<?php

use App\Enums\OrganizationAdminRoleEnum;
use App\Enums\RequestStatusEnum;
use App\Enums\RequestTypeEnum;
use App\Models\Administrator;
use App\Models\Counsellor;
use App\Models\Guardianship;
use App\Models\Organization;
use App\Models\Report;
use App\Models\Request;
use App\Models\Suspension;
use App\Models\User;

// SCRUM-512: the nav's Requests badge -- the pending requests waiting on the signed-in person's answer, never the ones
// they sent, nor answered ones, nor anyone else's. A dobChange (a minor's date of birth) reaches a guardian only while
// the guardianship lasts (security review). Helpers are file-local and rpc-prefixed (--parallel).

function rpcRequest(string $type, $from, $to, $for, string $status = 'PENDING'): Request
{
    $request = new Request(['type' => $type, 'data' => [], 'status' => $status]);
    $request->from()->associate($from);
    if ($to) {
        $request->to()->associate($to);
    }
    $request->for()->associate($for);
    $request->save();

    return $request;
}

function rpcCount($test, User $user): int
{
    return $test->actingAs($user)->getJson(route('requests.pending_count'))->assertOk()->json('count');
}

function rpcPendingIds($test, User $user): array
{
    return collect($test->actingAs($user)->getJson(route('requests.get', ['status' => RequestStatusEnum::pending->value]))->assertOk()->json('data'))
        ->pluck('id')->all();
}

function rpcAdmin(string $type = 'NORMAL'): User
{
    return User::factory()->adult()->has(Administrator::factory()->state(['type' => $type]))->create();
}

function rpcDobChange(User $ward, ?User $to): Request
{
    return rpcRequest(RequestTypeEnum::dobChange->value, $ward, $to, $ward);
}

function rpcMinor(): User
{
    return User::factory()->create(['dob' => now()->subYears(15)->toDateString()]);
}

test('a guest gets no count', function () {
    $this->getJson(route('requests.pending_count'))->assertUnauthorized();
});

test('it counts pending requests sent to the person and to their counsellor profile, not the ones they sent', function () {
    $person = User::factory()->adult()->create();
    $counsellor = Counsellor::factory()->create(['user_id' => $person->id]);
    $other = User::factory()->adult()->create();
    $otherCounsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);

    rpcRequest(RequestTypeEnum::guardianship->value, $other, $person, $other);
    rpcRequest(RequestTypeEnum::discussion->value, $otherCounsellor, $counsellor, $other);
    // Sent by them: waits on someone else.
    rpcRequest(RequestTypeEnum::guardianship->value, $person, $other, $person);
    rpcRequest(RequestTypeEnum::discussion->value, $counsellor, $otherCounsellor, $other);
    // Already answered.
    rpcRequest(RequestTypeEnum::guardianship->value, $other, $person, $other, RequestStatusEnum::accepted->value);
    rpcRequest(RequestTypeEnum::guardianship->value, $other, $person, $other, RequestStatusEnum::rejected->value);
    // Someone else's.
    rpcRequest(RequestTypeEnum::guardianship->value, $other, User::factory()->adult()->create(), $other);

    expect(rpcCount($this, $person))->toBe(2);
});

test('it counts requests to an organisation the person runs, not the invitations it sent; a member of another organisation gets none', function () {
    $admin = User::factory()->adult()->create();
    $organization = Organization::factory()->create();
    $organization->admins()->attach($admin->id, ['role' => OrganizationAdminRoleEnum::owner->value]);
    $applicant = User::factory()->adult()->create();
    $outsider = User::factory()->adult()->create();
    Organization::factory()->create()->admins()->attach($outsider->id, ['role' => OrganizationAdminRoleEnum::owner->value]);

    rpcRequest(RequestTypeEnum::organizationMemberApplication->value, $applicant, $organization, $organization);
    rpcRequest(RequestTypeEnum::organizationMemberInvite->value, $organization, $applicant, $organization);

    expect(rpcCount($this, $admin))->toBe(1)
        // The invitee answers the invitation.
        ->and(rpcCount($this, $applicant))->toBe(1)
        ->and(rpcCount($this, $outsider))->toBe(0);
});

test('a guardian counts their ward\'s date-of-birth change; once removed, neither the count nor the list shows it', function () {
    $ward = rpcMinor();
    $guardian = User::factory()->adult()->create();
    $guardianship = Guardianship::query()->create(['guardian_id' => $guardian->id, 'ward_id' => $ward->id]);
    $request = rpcDobChange($ward, $guardian);

    expect(rpcCount($this, $guardian))->toBe(1)
        ->and(rpcPendingIds($this, $guardian))->toContain($request->id);

    $guardianship->delete();

    expect(rpcCount($this, $guardian))->toBe(0)
        ->and(rpcPendingIds($this, $guardian))->not->toContain($request->id)
        // The ward still sees what they asked for.
        ->and(rpcPendingIds($this, $ward))->toContain($request->id);
});

test('an administrator counts their own queue\'s types; only a super administrator counts a safeguarding exception', function () {
    $minor = rpcMinor();
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
    rpcDobChange($minor, null);
    rpcRequest(RequestTypeEnum::ageVerification->value, $minor, null, $minor);
    rpcRequest(RequestTypeEnum::safeguardingException->value, $counsellor, null, $minor);

    expect(rpcCount($this, rpcAdmin('SUPER')))->toBe(3)
        ->and(rpcCount($this, rpcAdmin('NORMAL')))->toBe(2)
        ->and(rpcCount($this, User::factory()->adult()->create()))->toBe(0);
});

test('a suspended account is refused the count', function () {
    $person = User::factory()->adult()->create();
    $report = new Report(['description' => 'Something happened']);
    $report->addedby()->associate(User::factory()->adult()->create());
    $report->reportable()->associate($person);
    $report->save();
    Suspension::query()->forceCreate(['user_id' => $person->id, 'report_id' => $report->id, 'scope' => 'account',
        'public_reason' => 'Conduct', 'starts_at' => now()->subMinute(), 'ends_at' => now()->addDay()]);

    $this->actingAs($person)->getJson(route('requests.pending_count'))->assertForbidden();
});

test('the pending list still shows what the person sent, from themselves, their counsellor profile and their organisation', function () {
    $person = User::factory()->adult()->create();
    $counsellor = Counsellor::factory()->create(['user_id' => $person->id]);
    $organization = Organization::factory()->create();
    $organization->admins()->attach($person->id, ['role' => OrganizationAdminRoleEnum::owner->value]);
    $other = User::factory()->adult()->create();
    $otherCounsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);

    $sent = [
        rpcRequest(RequestTypeEnum::guardianship->value, $person, $other, $person)->id,
        rpcRequest(RequestTypeEnum::discussion->value, $counsellor, $otherCounsellor, $other)->id,
        rpcRequest(RequestTypeEnum::organizationMemberInvite->value, $organization, $other, $organization)->id,
    ];

    expect(rpcPendingIds($this, $person))->toContain(...$sent)
        ->and(rpcCount($this, $person))->toBe(0);
});
