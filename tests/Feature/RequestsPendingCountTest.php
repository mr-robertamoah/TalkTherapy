<?php

use App\Enums\OrganizationAdminRoleEnum;
use App\Enums\RequestStatusEnum;
use App\Enums\RequestTypeEnum;
use App\Models\Counsellor;
use App\Models\Organization;
use App\Models\Request;
use App\Models\User;

// SCRUM-512: the nav's Requests badge -- the pending requests waiting on the signed-in person's answer, never the ones
// they sent, nor answered ones, nor anyone else's. Helpers are file-local and rpc-prefixed (--parallel).

function rpcRequest(string $type, $from, $to, $for, string $status = 'PENDING'): Request
{
    $request = new Request(['type' => $type, 'data' => [], 'status' => $status]);
    $request->from()->associate($from);
    $request->to()->associate($to);
    $request->for()->associate($for);
    $request->save();

    return $request;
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

    $this->actingAs($person)->getJson(route('requests.pending_count'))
        ->assertOk()
        ->assertExactJson(['count' => 2]);
});

test('it counts requests to an organisation the person runs, not the invitations it sent', function () {
    $admin = User::factory()->adult()->create();
    $organization = Organization::factory()->create();
    $organization->admins()->attach($admin->id, ['role' => OrganizationAdminRoleEnum::owner->value]);
    $applicant = User::factory()->adult()->create();

    rpcRequest(RequestTypeEnum::organizationMemberApplication->value, $applicant, $organization, $organization);
    rpcRequest(RequestTypeEnum::organizationMemberInvite->value, $organization, $applicant, $organization);

    $this->actingAs($admin)->getJson(route('requests.pending_count'))->assertExactJson(['count' => 1]);
    // The invitee answers the invitation.
    $this->actingAs($applicant)->getJson(route('requests.pending_count'))->assertExactJson(['count' => 1]);
});

test('the count agrees with the pending requests the person can list', function () {
    $person = User::factory()->adult()->create();
    $other = User::factory()->adult()->create();
    $incoming = rpcRequest(RequestTypeEnum::guardianship->value, $other, $person, $other);

    $listed = collect($this->actingAs($person)->getJson(route('requests.get', ['status' => RequestStatusEnum::pending->value]))->json('data'))->pluck('id');

    expect($listed)->toContain($incoming->id);
    $this->actingAs($person)->getJson(route('requests.pending_count'))->assertExactJson(['count' => 1]);
});
