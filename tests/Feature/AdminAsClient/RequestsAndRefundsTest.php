<?php

use App\Actions\Admin\GetAdminToDoCountsAction;
use App\Actions\Request\CreateRequestAction;
use App\Actions\Request\EnsureUserCanRespondToRequestAction;
use App\Actions\User\EnsureUserCanViewIdentityDocumentAction;
use App\DTOs\CreateRequestDTO;
use App\DTOs\RequestResponseDTO;
use App\Enums\AdministratorTypeEnum;
use App\Enums\OrganizationAdminRoleEnum;
use App\Enums\OrganizationMemberStatusEnum;
use App\Enums\ReportStatusEnum;
use App\Enums\RequestStatusEnum;
use App\Enums\RequestTypeEnum;
use App\Exceptions\AdminInvolvedException;
use App\Exceptions\CannotRespondToRequestException;
use App\Exceptions\IdentityDocumentAccessDeniedException;
use App\Http\Resources\RequestResource;
use App\Models\Administrator;
use App\Models\Contact;
use App\Models\Counsellor;
use App\Models\File;
use App\Models\Guardianship;
use App\Models\Organization;
use App\Models\OrganizationInvoice;
use App\Models\OrganizationMember;
use App\Models\Report;
use App\Models\Request;
use App\Models\Suspension;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

// SCRUM-587 (M3): requests waiting on an administrator -- refunds, age verifications, date-of-birth changes, counsellor
// verifications -- are never answered by one they involve: their own, a ward's, a counsellor caring for them, or a
// refund of a payment for care they're in. The queues show such rows only as "involved" (no detail, never found by a
// search or a day range), the to-do counts leave them out and say how many wait for another administrator, and a
// ward's identity document is not theirs to open.

beforeEach(function () {
    Notification::fake();
    Http::fake(['*' => Http::response(['status' => true, 'data' => ['status' => 'pending']], 200)]);
    Cache::flush();
});

function aarrAdmin(): User
{
    return User::factory()->adult()->has(Administrator::factory())->create();
}

function aarrWardOf(User $guardian, array $attributes = []): User
{
    $ward = User::factory()->adult()->create($attributes);
    Guardianship::query()->create(['guardian_id' => $guardian->id, 'ward_id' => $ward->id, 'ward_was_minor_at_creation' => false]);

    return $ward;
}

// A pending refund request from $client for a payment for $client's therapy.
function aarrRefund(User $client, string $name = 'aarr Payer'): Request
{
    $client->update(['firstName' => $name]);
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
    $therapy = Therapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $client->id, 'counsellor_id' => $counsellor->id]);
    $transaction = Transaction::factory()->create(['for_type' => Therapy::class, 'for_id' => $therapy->id, 'user_id' => $client->id, 'status' => 'SUCCESS', 'amount' => 5000, 'currency' => 'GHS']);

    return CreateRequestAction::new()->execute(CreateRequestDTO::new()->fromArray([
        'from' => $client, 'to' => null, 'for' => $transaction, 'type' => RequestTypeEnum::refund->value,
        'data' => ['reason' => 'aarr reason'],
    ]));
}

function aarrRespond(User $admin, Request $request): void
{
    EnsureUserCanRespondToRequestAction::new()->execute(RequestResponseDTO::new()->fromArray(['user' => $admin, 'request' => $request]));
}

test('a refund for their own payment, a ward\'s, or a payment for care they\'re in is never theirs to answer', function () {
    $admin = aarrAdmin();
    $own = aarrRefund($admin);
    $wards = aarrRefund(aarrWardOf($admin));

    expect(fn () => aarrRespond($admin, $own))->toThrow(CannotRespondToRequestException::class)
        ->and(fn () => aarrRespond($admin, $wards))->toThrow(AdminInvolvedException::class, __('admin.involvement.request'));

    $outsider = aarrAdmin();
    aarrRespond($outsider, $own);
    aarrRespond($outsider, $wards);
    expect(true)->toBeTrue();
});

test('the refund list shows an involved refund only as involved, and a search or a day range never finds it', function () {
    $admin = aarrAdmin();
    $wards = aarrRefund(aarrWardOf($admin), 'Aarrward');
    $other = aarrRefund(User::factory()->adult()->create(), 'Aarrother');

    $rows = $this->actingAs($admin)->get(route('administrator.refund_requests'))->assertOk()->viewData('page')['props']['refundRequests']['data'];
    $byId = collect($rows)->keyBy('id');

    expect($byId[$wards->id])->toBe(['id' => $wards->id, 'status' => RequestStatusEnum::pending->value, 'type' => RequestTypeEnum::refund->value, 'involved' => true])
        ->and($byId[$other->id]['reason'])->toBe('aarr reason');

    $found = fn (string $query) => collect($this->actingAs($admin)->get(route('administrator.refund_requests').$query)->viewData('page')['props']['refundRequests']['data'])->pluck('id')->all();

    expect($found('?search=Aarrward'))->toBe([])
        ->and($found('?from='.now()->toDateString()))->toBe([$other->id])
        ->and(collect($this->actingAs(aarrAdmin())->get(route('administrator.refund_requests').'?search=Aarrward')->viewData('page')['props']['refundRequests']['data'])->pluck('id')->all())->toBe([$wards->id]);
});

test('the requests queue shows a ward\'s age verification only as involved, and the counts leave it out', function () {
    $admin = aarrAdmin();
    $ward = aarrWardOf($admin, ['firstName' => 'Aarrkid']);
    $request = Request::factory()->create(['type' => RequestTypeEnum::ageVerification->value, 'status' => RequestStatusEnum::pending->value, 'from_type' => User::class, 'from_id' => $ward->id, 'for_type' => User::class, 'for_id' => $ward->id, 'data' => ['attestation' => 'x']]);

    $row = collect($this->actingAs($admin)->get(route('administrator.requests'))->assertOk()->viewData('page')['props']['requests']['data'])->firstWhere('id', $request->id);
    expect($row['involved'])->toBeTrue()->and($row['from'])->toBeNull()->and($row['createdAt'])->toBeNull();

    $searched = $this->actingAs($admin)->get(route('administrator.requests').'?search=Aarrkid')->viewData('page')['props']['requests']['data'];
    expect($searched)->toBe([]);

    $counts = GetAdminToDoCountsAction::new()->counts($admin, overview: true);
    expect($counts['ageVerifications'])->toBe(0)
        ->and($counts['waitingForAnotherAdmin'])->toBe(1)
        ->and(GetAdminToDoCountsAction::new()->counts(aarrAdmin())['ageVerifications'])->toBe(1);
});

test('a ward\'s identity document is not theirs to open; another administrator\'s it is, and the person\'s own', function () {
    $admin = aarrAdmin();
    $ward = aarrWardOf($admin);
    $request = Request::factory()->create(['type' => RequestTypeEnum::ageVerification->value, 'status' => RequestStatusEnum::pending->value, 'from_type' => User::class, 'from_id' => $ward->id, 'for_type' => User::class, 'for_id' => $ward->id, 'data' => ['attestation' => 'x']]);
    $file = File::factory()->create();
    $request->files()->attach($file->id);
    $view = fn (User $who) => EnsureUserCanViewIdentityDocumentAction::new()->execute($who, $request->fresh(), $file);

    expect(fn () => $view($admin))->toThrow(IdentityDocumentAccessDeniedException::class);
    $view(aarrAdmin());
    $view($ward);
});

function aarrSuper(): User
{
    return User::factory()->adult()->has(Administrator::factory()->state(['type' => AdministratorTypeEnum::super->value]))->create();
}

test('a verification request sent `to` an involved super administrator is still not theirs to answer, and shows them only as involved, anywhere', function () {
    $super = aarrSuper();
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
    Therapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $super->id, 'counsellor_id' => $counsellor->id]);
    $request = Request::factory()->create(['type' => RequestTypeEnum::counsellor->value, 'status' => RequestStatusEnum::pending->value, 'from_type' => Counsellor::class, 'from_id' => $counsellor->id, 'for_type' => Counsellor::class, 'for_id' => $counsellor->id, 'to_type' => User::class, 'to_id' => $super->id, 'data' => []]);

    expect(fn () => aarrRespond($super, $request))->toThrow(AdminInvolvedException::class, __('admin.involvement.request'))
        ->and(EnsureUserCanRespondToRequestAction::new()->userCanRespond($super, $request))->toBeFalse();

    $httpRequest = HttpRequest::create('/requests');
    $httpRequest->setUserResolver(fn () => $super);
    $row = (new RequestResource($request))->toArray($httpRequest);
    expect($row['involved'])->toBeTrue()->and($row['from'])->toBeNull()->and($row['isRespondent'])->toBeFalse();

    aarrRespond(aarrAdmin(), $request);
});

test('a refund for a therapy the administrator counsels is not theirs to answer', function () {
    $admin = aarrAdmin();
    $request = aarrRefund(User::factory()->adult()->create());
    Therapy::query()->whereKey($request->for->for_id)->update(['counsellor_id' => Counsellor::factory()->create(['user_id' => $admin->id])->id]);

    expect(fn () => aarrRespond($admin, $request->fresh()))->toThrow(AdminInvolvedException::class);
    aarrRespond(aarrAdmin(), $request->fresh());
});

test('a refund not about care goes by the organisation rule, never failing closed for everyone; nor does a care subject erased from the database', function () {
    $organization = Organization::factory()->create();
    $runner = aarrAdmin();
    $organization->admins()->attach($runner->id, ['role' => OrganizationAdminRoleEnum::admin->value]);
    $invoice = OrganizationInvoice::factory()->create(['organization_id' => $organization->id]);
    $payer = User::factory()->adult()->create();
    $transaction = Transaction::factory()->create(['for_type' => OrganizationInvoice::class, 'for_id' => $invoice->id, 'user_id' => $payer->id, 'status' => 'SUCCESS', 'amount' => 100, 'currency' => 'GHS']);
    $request = CreateRequestAction::new()->execute(CreateRequestDTO::new()->fromArray(['from' => $payer, 'to' => null, 'for' => $transaction, 'type' => RequestTypeEnum::refund->value, 'data' => ['reason' => 'x']]));

    expect($request->involvesAdmin($runner))->toBeTrue()
        ->and($request->fresh()->involvesAdmin(aarrAdmin()))->toBeFalse();

    $erased = aarrRefund(User::factory()->adult()->create());
    DB::table('therapies')->where('id', $erased->for->for_id)->delete();
    aarrRespond(aarrAdmin(), $erased->fresh());
    expect(true)->toBeTrue();
});

test('an organisation verification request involves an administrator who runs or belongs to that organisation', function () {
    $organization = Organization::factory()->create();
    $member = aarrAdmin();
    OrganizationMember::factory()->create(['organization_id' => $organization->id, 'user_id' => aarrWardOf($member)->id, 'status' => OrganizationMemberStatusEnum::active->value]);
    $request = Request::factory()->create(['type' => RequestTypeEnum::organization->value, 'status' => RequestStatusEnum::pending->value, 'from_type' => User::class, 'from_id' => User::factory()->create()->id, 'for_type' => Organization::class, 'for_id' => $organization->id, 'data' => []]);

    expect(fn () => aarrRespond($member, $request))->toThrow(AdminInvolvedException::class)
        ->and($request->fresh()->involvesAdmin(aarrAdmin()))->toBeFalse();
});

test('every badge leaves out what involves the viewer, two administrators in the same cache generation get their own counts, and the badges route says so', function () {
    $admin = aarrAdmin();
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
    Therapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $admin->id, 'counsellor_id' => $counsellor->id]);
    $ward = aarrWardOf($admin);

    $contact = Contact::factory()->make(['content' => 'x', 'type' => 'GENERAL']);
    $contact->forceFill(['name' => null, 'email' => null])->addedby()->associate($ward);
    $contact->save();
    $report = Report::factory()->create(['addedby_type' => User::class, 'addedby_id' => User::factory()->create()->id, 'data' => ['counsellorId' => $counsellor->id], 'status' => ReportStatusEnum::open->value]);
    Suspension::create(['user_id' => $counsellor->user_id, 'report_id' => $report->id, 'scope' => 'counsellor', 'starts_at' => now()->subMinute(), 'public_reason' => 'x', 'appealed_at' => now()]);
    aarrRefund($ward);

    $other = aarrAdmin();
    $mine = GetAdminToDoCountsAction::new()->counts($admin, overview: true);
    $theirs = GetAdminToDoCountsAction::new()->counts($other, overview: true);

    foreach (['supportMessages', 'reports', 'suspensionAppeals', 'refundRequests'] as $key) {
        expect($mine[$key])->toBe($theirs[$key] - 1, $key);
    }
    expect($mine['waitingForAnotherAdmin'])->toBe(4)->and($theirs['waitingForAnotherAdmin'])->toBe(0);

    $badges = $this->actingAs($admin)->getJson(route('admin.badges'))->assertOk()->json('badges');
    expect($badges['supportMessages'])->toBe($mine['supportMessages'])
        ->and($badges['reports'])->toBe($mine['reports'])
        ->and($badges['suspensionAppeals'])->toBe($mine['suspensionAppeals']);
});

test('a guardian-administrator still answers a date-of-birth change addressed to them, as the guardian, unmasked', function () {
    $guardian = aarrAdmin();
    $ward = aarrWardOf($guardian, ['dob' => now()->subYears(15)->toDateString()]);
    $request = Request::factory()->create([
        'type' => RequestTypeEnum::dobChange->value, 'status' => RequestStatusEnum::pending->value,
        'from_type' => User::class, 'from_id' => $ward->id, 'for_type' => User::class, 'for_id' => $ward->id,
        'to_type' => User::class, 'to_id' => $guardian->id,
        'data' => ['newDob' => now()->subYears(19)->toDateString(), 'priorDob' => now()->subYears(15)->toDateString()],
    ]);

    expect(EnsureUserCanRespondToRequestAction::new()->userCanRespond($guardian, $request))->toBeTrue()
        ->and($request->masksForAdmin($guardian))->toBeFalse();
    aarrRespond($guardian, $request);
});

test('an uninvolved super administrator named as a verification request\'s `to` answers it as an administrator', function () {
    $super = aarrSuper();
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
    $request = Request::factory()->create(['type' => RequestTypeEnum::counsellor->value, 'status' => RequestStatusEnum::pending->value, 'from_type' => Counsellor::class, 'from_id' => $counsellor->id, 'for_type' => Counsellor::class, 'for_id' => $counsellor->id, 'to_type' => User::class, 'to_id' => $super->id, 'data' => []]);

    expect(EnsureUserCanRespondToRequestAction::new()->userCanRespond($super, $request))->toBeTrue()
        ->and($request->masksForAdmin($super))->toBeFalse();
    aarrRespond($super, $request);
});
