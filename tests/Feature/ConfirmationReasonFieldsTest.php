<?php

use App\Actions\Request\CreateRequestAction;
use App\DTOs\CreateRequestDTO;
use App\DTOs\OrganizationCounsellorRequestDTO;
use App\DTOs\OrganizationMemberRequestDTO;
use App\Enums\OrganizationAdminRoleEnum;
use App\Enums\RequestStatusEnum;
use App\Enums\RequestTypeEnum;
use App\Http\Resources\RefundRequestResource;
use App\Models\Administrator;
use App\Models\Counsellor;
use App\Models\Guardianship;
use App\Models\Organization;
use App\Models\OrganizationBillingSuspensionEvent;
use App\Models\Refund;
use App\Models\Request;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use App\Services\OrganizationCounsellorRequestService;
use App\Services\OrganizationMemberRequestService;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;

// SCRUM-513: the reasons the confirmation dialog sends -- required to reject an application to an organisation, to
// approve a refund and to lift a billing suspension; optional (but kept) when rejecting a therapy request or an
// organisation's invitation. Each is stored where the other party (or the record) can read it.

function scr513Organization(array $overrides = []): array
{
    $organization = Organization::factory()->create(array_merge(['verified_at' => now()], $overrides));
    $owner = User::factory()->adult()->create();
    $organization->admins()->attach($owner->id, ['role' => OrganizationAdminRoleEnum::owner->value]);

    return [$organization, $owner];
}

function scr513CounsellorApplication(): array
{
    [$organization, $owner] = scr513Organization(['is_provider' => true]);
    $applicant = User::factory()->adult()->create();
    $counsellor = Counsellor::factory()->create(['user_id' => $applicant->id]);

    $request = OrganizationCounsellorRequestService::new()->applyAsCounsellor(
        OrganizationCounsellorRequestDTO::new()->fromArray(['user' => $applicant, 'organization' => $organization, 'counsellor' => $counsellor])
    );

    return [$request, $owner, $applicant];
}

function scr513MemberApplication(): array
{
    [$organization, $owner] = scr513Organization(['is_consumer' => true, 'self_apply_enabled' => true]);
    $applicant = User::factory()->adult()->create();

    $request = OrganizationMemberRequestService::new()->applyAsMember(
        OrganizationMemberRequestDTO::new()->fromArray(['user' => $applicant, 'organization' => $organization, 'member' => $applicant])
    );

    return [$request, $owner];
}

function scr513TherapyRequest(): array
{
    $client = User::factory()->adult()->create();
    $counsellorUser = User::factory()->adult()->create();
    $counsellor = Counsellor::factory()->create(['user_id' => $counsellorUser->id]);

    $request = Request::factory()->create([
        'type' => RequestTypeEnum::therapy->value, 'status' => RequestStatusEnum::pending->value, 'data' => [],
        'from_type' => User::class, 'from_id' => $client->id,
        'to_type' => Counsellor::class, 'to_id' => $counsellor->id,
        'for_type' => Therapy::class, 'for_id' => Therapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $client->id])->id,
    ]);

    return [$request, $counsellorUser, $client];
}

function scr513RefundRequest(): Request
{
    $therapy = Therapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => User::factory()]);
    $transaction = Transaction::factory()->create([
        'for_type' => Therapy::class, 'for_id' => $therapy->id, 'status' => 'SUCCESS', 'amount' => 5000, 'currency' => 'GHS',
    ]);

    return CreateRequestAction::new()->execute(CreateRequestDTO::new()->fromArray([
        'from' => User::factory()->create(),
        'to' => null,
        'for' => $transaction,
        'type' => RequestTypeEnum::refund->value,
        'data' => ['reason' => 'The session never happened.'],
    ]));
}

function scr513Admin(): User
{
    return User::factory()->has(Administrator::factory())->create();
}

// --- organisation applications: required ---

test('rejecting a counsellor application without a reason is refused and leaves it pending', function (?string $reason) {
    [$request, $owner] = scr513CounsellorApplication();

    $this->actingAs($owner)
        ->postJson(route('requests.respond', ['requestId' => $request->id]), ['response' => 'rejected', 'reason' => $reason])
        ->assertStatus(422)
        ->assertJsonPath('error', 'A reason is required to reject an application.');

    expect($request->fresh()->status)->toBe(RequestStatusEnum::pending->value);
})->with([null, '', '   ']);

test('a missing response (an implicit rejection) of an application still needs a reason', function () {
    [$request, $owner] = scr513CounsellorApplication();

    $this->actingAs($owner)->postJson(route('requests.respond', ['requestId' => $request->id]), [])
        ->assertStatus(422)
        ->assertJsonPath('error', 'A reason is required to reject an application.');

    expect($request->fresh()->status)->toBe(RequestStatusEnum::pending->value);
});

test('rejecting a counsellor application stores the trimmed reason, and the applicant sees it', function () {
    [$request, $owner, $applicant] = scr513CounsellorApplication();

    $this->actingAs($owner)
        ->postJson(route('requests.respond', ['requestId' => $request->id]), ['response' => 'rejected', 'reason' => '  We are not taking on counsellors this quarter.  '])
        ->assertStatus(201);

    $request->refresh();
    expect($request->status)->toBe(RequestStatusEnum::rejected->value)
        ->and($request->data['rejectionReason'])->toBe('We are not taking on counsellors this quarter.');

    $this->actingAs($applicant)->getJson(route('requests.get'))
        ->assertOk()
        ->assertJsonFragment(['id' => $request->id, 'rejectionReason' => 'We are not taking on counsellors this quarter.']);
});

test('rejecting a member application needs a reason, and stores it', function () {
    [$request, $owner] = scr513MemberApplication();

    $this->actingAs($owner)
        ->postJson(route('requests.respond', ['requestId' => $request->id]), ['response' => 'rejected'])
        ->assertStatus(422);
    expect($request->fresh()->status)->toBe(RequestStatusEnum::pending->value);

    $this->actingAs($owner)
        ->postJson(route('requests.respond', ['requestId' => $request->id]), ['response' => 'rejected', 'reason' => 'Membership is for staff only.'])
        ->assertStatus(201);

    expect($request->fresh()->status)->toBe(RequestStatusEnum::rejected->value)
        ->and($request->fresh()->data['rejectionReason'])->toBe('Membership is for staff only.');
});

test('accepting an application needs no reason', function () {
    [$request, $owner] = scr513MemberApplication();

    $this->actingAs($owner)
        ->postJson(route('requests.respond', ['requestId' => $request->id]), ['response' => 'accepted'])
        ->assertStatus(201);

    expect($request->fresh()->status)->toBe(RequestStatusEnum::accepted->value);
});

test('an over-long reason is refused', function () {
    [$request, $owner] = scr513CounsellorApplication();

    $this->actingAs($owner)
        ->postJson(route('requests.respond', ['requestId' => $request->id]), ['response' => 'rejected', 'reason' => str_repeat('a', 1001)])
        ->assertStatus(422);

    expect($request->fresh()->status)->toBe(RequestStatusEnum::pending->value);
});

// --- therapy requests: optional ---

test('a counsellor may reject a therapy request without a reason', function () {
    [$request, $counsellorUser] = scr513TherapyRequest();

    $this->actingAs($counsellorUser)
        ->postJson(route('requests.respond', ['requestId' => $request->id]), ['response' => 'rejected'])
        ->assertStatus(201);

    expect($request->fresh()->status)->toBe(RequestStatusEnum::rejected->value)
        ->and($request->fresh()->data)->not->toHaveKey('rejectionReason');
});

test('a counsellor\'s reason for rejecting a therapy request is stored and shown to the client', function () {
    [$request, $counsellorUser, $client] = scr513TherapyRequest();

    $this->actingAs($counsellorUser)
        ->postJson(route('requests.respond', ['requestId' => $request->id]), ['response' => 'rejected', 'reason' => 'My schedule is full -- try again next month.'])
        ->assertStatus(201)
        ->assertJsonPath('request.rejectionReason', 'My schedule is full -- try again next month.');

    expect($request->fresh()->data['rejectionReason'])->toBe('My schedule is full -- try again next month.');

    $this->actingAs($client)->getJson(route('requests.get'))
        ->assertOk()
        ->assertJsonFragment(['id' => $request->id, 'rejectionReason' => 'My schedule is full -- try again next month.']);
});

test('a reason sent with an acceptance is not kept as a rejection reason', function () {
    $request = Request::factory()->create(['type' => RequestTypeEnum::therapy->value, 'status' => RequestStatusEnum::pending->value, 'data' => []]);

    expect($request->rejectionReasonAttributes(RequestStatusEnum::accepted->value, 'irrelevant'))->toBe([])
        ->and($request->rejectionReasonAttributes(RequestStatusEnum::rejected->value, '  '))->toBe([]);
});

// --- refunds: approving needs a reason ---

test('approving a refund without a reason is refused and creates no refund', function () {
    Bus::fake();
    $request = scr513RefundRequest();

    $this->actingAs(scr513Admin())
        ->postJson(route('requests.respond', ['requestId' => $request->id]), ['response' => 'accepted'])
        ->assertStatus(422)
        ->assertJsonPath('error', 'A reason is required to approve a refund request.');

    expect($request->fresh()->status)->toBe(RequestStatusEnum::pending->value)
        ->and(Refund::query()->where('request_id', $request->id)->exists())->toBeFalse();
});

test('approving a refund with a blank reason is refused', function () {
    Bus::fake();
    $request = scr513RefundRequest();

    $this->actingAs(scr513Admin())
        ->postJson(route('requests.respond', ['requestId' => $request->id]), ['response' => 'accepted', 'reason' => ' '])
        ->assertStatus(422);

    expect($request->fresh()->status)->toBe(RequestStatusEnum::pending->value);
});

test('approving a refund stores the administrator\'s reason beside the client\'s own', function () {
    Bus::fake();
    $request = scr513RefundRequest();

    $this->actingAs(scr513Admin())
        ->postJson(route('requests.respond', ['requestId' => $request->id]), ['response' => 'accepted', 'reason' => ' Confirmed the session was cancelled. '])
        ->assertStatus(201);

    $data = $request->fresh()->data;
    expect($request->fresh()->status)->toBe(RequestStatusEnum::accepted->value)
        ->and($data['approvalReason'])->toBe('Confirmed the session was cancelled.')
        ->and($data['reason'])->toBe('The session never happened.');
});

// --- billing suspensions: lifting needs a reason ---

test('lifting a billing suspension without a reason is refused and leaves it suspended', function () {
    $organization = Organization::factory()->create();
    $organization->suspendBilling('Retainer invoice settlement failed.');

    $this->actingAs(scr513Admin())
        ->post(route('admin.organizations.lift_billing_suspension', ['organizationId' => $organization->id]), ['reason' => '  '])
        ->assertRedirect()
        ->assertSessionHasErrors('reason');

    expect($organization->fresh()->isBillingSuspended())->toBeTrue();
});

test('lifting a billing suspension records when, who and why', function () {
    $admin = scr513Admin();
    $organization = Organization::factory()->create();
    $organization->suspendBilling('Retainer invoice settlement failed.');

    $this->actingAs($admin)
        ->post(route('admin.organizations.lift_billing_suspension', ['organizationId' => $organization->id]), ['reason' => 'Paid by bank transfer, confirmed with finance.'])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $organization->refresh();
    expect($organization->isBillingSuspended())->toBeFalse()
        ->and($organization->billing_suspension_lift_reason)->toBe('Paid by bank transfer, confirmed with finance.')
        ->and($organization->billing_suspension_lifted_by_id)->toBe($admin->id)
        ->and($organization->billing_suspension_lifted_at)->not->toBeNull();
});

test('a non-admin is turned away before the reason is even checked', function () {
    $organization = Organization::factory()->create();
    $organization->suspendBilling('Retainer invoice settlement failed.');

    $this->actingAs(User::factory()->create())
        ->post(route('admin.organizations.lift_billing_suspension', ['organizationId' => $organization->id]), ['reason' => 'Let me in.'])
        ->assertRedirect(route('home'));

    expect($organization->fresh()->isBillingSuspended())->toBeTrue()
        ->and($organization->fresh()->billing_suspension_lift_reason)->toBeNull();
});

// --- review follow-ups ---

function scr513CounsellorInvite(): array
{
    [$organization, $owner] = scr513Organization(['is_provider' => true]);
    $counsellorUser = User::factory()->adult()->create();
    $counsellor = Counsellor::factory()->create(['user_id' => $counsellorUser->id]);

    $request = OrganizationCounsellorRequestService::new()->inviteCounsellor(
        OrganizationCounsellorRequestDTO::new()->fromArray(['user' => $owner, 'organization' => $organization, 'counsellor' => $counsellor])
    );

    return [$request, $counsellorUser, $owner];
}

test('a counsellor may reject an organisation\'s invitation with a reason, which is kept', function () {
    [$request, $counsellorUser] = scr513CounsellorInvite();

    $this->actingAs($counsellorUser)
        ->postJson(route('requests.respond', ['requestId' => $request->id]), ['response' => 'rejected', 'reason' => 'I only work evenings.'])
        ->assertStatus(201);

    expect($request->fresh()->status)->toBe(RequestStatusEnum::rejected->value)
        ->and($request->fresh()->data['rejectionReason'])->toBe('I only work evenings.');
});

test('the request resources say what a rejection needs, from the one rule', function () {
    [$application, $owner] = scr513CounsellorApplication();
    [$therapyRequest, $counsellorUser] = scr513TherapyRequest();

    $this->actingAs($owner)->getJson(route('organizations.requests.index', ['organizationId' => $application->to_id]))
        ->assertOk()
        ->assertJsonFragment(['id' => $application->id, 'rejectReason' => Request::REASON_REQUIRED]);

    $this->actingAs($counsellorUser)->getJson(route('requests.get'))
        ->assertOk()
        ->assertJsonFragment(['id' => $therapyRequest->id, 'rejectReason' => Request::REASON_OPTIONAL]);

    expect(Request::factory()->make(['type' => RequestTypeEnum::refund->value])->rejectionReasonPolicy())->toBe(Request::REASON_REQUIRED)
        ->and(Request::factory()->make(['type' => RequestTypeEnum::guardianship->value])->rejectionReasonPolicy())->toBeNull();
});

test('a pending or accepted request carries no rejection reason, even if its data somehow has one', function (string $status) {
    [$request, $counsellorUser, $client] = scr513TherapyRequest();
    $request->update(['status' => $status, 'data' => ['rejectionReason' => 'should never show']]);

    $this->actingAs($client)->getJson(route('requests.get'))
        ->assertOk()
        ->assertDontSee('should never show');
})->with([RequestStatusEnum::pending->value, RequestStatusEnum::accepted->value]);

test('no third party sees a rejection reason: another organisation\'s admin, the client\'s guardian, an unrelated counsellor', function () {
    [$request, $owner, $applicant] = scr513CounsellorApplication();
    $this->actingAs($owner)->postJson(route('requests.respond', ['requestId' => $request->id]), ['response' => 'rejected', 'reason' => 'Private: not a fit.'])->assertStatus(201);

    [$therapyRequest, $counsellorUser, $client] = scr513TherapyRequest();
    $this->actingAs($counsellorUser)->postJson(route('requests.respond', ['requestId' => $therapyRequest->id]), ['response' => 'rejected', 'reason' => 'Private: schedule full.'])->assertStatus(201);

    [$otherOrganization, $otherOwner] = scr513Organization(['is_provider' => true]);
    $guardian = User::factory()->adult()->create();
    Guardianship::query()->create(['guardian_id' => $guardian->id, 'ward_id' => $client->id]);
    $unrelatedCounsellor = User::factory()->adult()->create();
    Counsellor::factory()->create(['user_id' => $unrelatedCounsellor->id]);

    $this->actingAs($otherOwner)->getJson(route('organizations.requests.index', ['organizationId' => $otherOrganization->id]))
        ->assertOk()->assertDontSee('Private:');
    $this->actingAs($otherOwner)->getJson(route('organizations.requests.index', ['organizationId' => $request->to_id]))
        ->assertDontSee('Private:');

    foreach ([$otherOwner, $guardian, $unrelatedCounsellor] as $outsider) {
        $this->actingAs($outsider)->getJson(route('requests.get'))->assertOk()->assertDontSee('Private:');
    }
});

test('an approval reason is for administrators only', function () {
    Bus::fake();
    $request = scr513RefundRequest();
    $this->actingAs(scr513Admin())
        ->postJson(route('requests.respond', ['requestId' => $request->id]), ['response' => 'accepted', 'reason' => 'Internal: provider confirmed.'])
        ->assertStatus(201)
        ->assertJsonPath('request.approvalReason', 'Internal: provider confirmed.');

    $asViewer = function (?User $viewer) use ($request) {
        $http = HttpRequest::create('/');
        $http->setUserResolver(fn () => $viewer);

        return (new RefundRequestResource($request->fresh()))->resolve($http);
    };

    expect($asViewer(scr513Admin()))->toHaveKey('approvalReason', 'Internal: provider confirmed.')
        ->and($asViewer($request->from))->not->toHaveKey('approvalReason')
        ->and($asViewer(null))->not->toHaveKey('approvalReason');

    $this->actingAs($request->from)->getJson(route('requests.get'))->assertOk()->assertDontSee('Internal:');
});

test('each billing suspension and lift is recorded, append-only', function () {
    $admin = scr513Admin();
    $organization = Organization::factory()->create();
    $organization->suspendBilling('Retainer invoice settlement failed.');

    $this->actingAs($admin)
        ->post(route('admin.organizations.lift_billing_suspension', ['organizationId' => $organization->id]), ['reason' => 'Paid by transfer.'])
        ->assertSessionHasNoErrors();

    $events = $organization->billingSuspensionEvents()->orderBy('id')->get();
    expect($events)->toHaveCount(2)
        ->and($events[0]->action)->toBe(OrganizationBillingSuspensionEvent::SUSPENDED)
        ->and($events[0]->reason)->toBe('Retainer invoice settlement failed.')
        ->and($events[0]->actor_id)->toBeNull()
        ->and($events[1]->action)->toBe(OrganizationBillingSuspensionEvent::LIFTED)
        ->and($events[1]->reason)->toBe('Paid by transfer.')
        ->and($events[1]->actor->is($admin))->toBeTrue()
        ->and($organization->fresh()->billingSuspensionLiftedBy->is($admin))->toBeTrue();

    expect(fn () => $events[1]->update(['reason' => 'rewritten']))->toThrow(LogicException::class)
        ->and(fn () => $events[1]->delete())->toThrow(LogicException::class);
    expect(fn () => DB::table('organization_billing_suspension_events')->where('id', $events[1]->id)->update(['reason' => 'rewritten']))
        ->toThrow(QueryException::class);
    expect($events[1]->fresh()->reason)->toBe('Paid by transfer.');
});

test('a refused lift records nothing', function () {
    $organization = Organization::factory()->create();
    $organization->suspendBilling('Retainer invoice settlement failed.');

    $this->actingAs(scr513Admin())
        ->post(route('admin.organizations.lift_billing_suspension', ['organizationId' => $organization->id]), ['reason' => ''])
        ->assertSessionHasErrors('reason');

    expect($organization->billingSuspensionEvents()->pluck('action')->all())->toBe([OrganizationBillingSuspensionEvent::SUSPENDED]);
});
