<?php

use App\Actions\Counsellor\EnsureCanDeleteCounsellorAction;
use App\Actions\Counsellor\EnsureCanUpdateCounsellorAction;
use App\Actions\Counsellor\EnsureUserCanSetCounsellorPricingAction;
use App\Actions\CounsellorVerification\EnsureCanRevokeCounsellorVerificationAction;
use App\Actions\License\EnsureUserCanViewLicenseDocumentAction;
use App\Actions\Payout\GetPayoutTargetCounsellorAction;
use App\Actions\Request\EnsureUserCanRespondToRequestAction;
use App\Actions\TwoFactor\ResetTwoFactorByAdminAction;
use App\DTOs\CounsellorPricingDTO;
use App\DTOs\CounsellorRecognitionDTO;
use App\DTOs\DeleteCounsellorDTO;
use App\DTOs\PlatformFeeWaiverDTO;
use App\DTOs\RequestResponseDTO;
use App\DTOs\TriggerPayoutDTO;
use App\DTOs\UpdateCounsellorDTO;
use App\Enums\AdministratorTypeEnum;
use App\Enums\CounsellorGroupTherapyStateEnum;
use App\Enums\LicensingAuthorityTypeEnum;
use App\Enums\LicensingTypeEnum;
use App\Enums\RequestStatusEnum;
use App\Enums\RequestTypeEnum;
use App\Enums\TherapyStatusEnum;
use App\Exceptions\AdminInvolvedException;
use App\Exceptions\CannotDeleteCounsellorException;
use App\Exceptions\LicenseDocumentAccessDeniedException;
use App\Http\Resources\AdminCounsellorResource;
use App\Http\Resources\AdminCounsellorVerificationRequestResource;
use App\Models\Administrator;
use App\Models\Counsellor;
use App\Models\File;
use App\Models\GroupTherapy;
use App\Models\Guardianship;
use App\Models\License;
use App\Models\LicensingAuthority;
use App\Models\Report;
use App\Models\Request;
use App\Models\Suspension;
use App\Models\Therapy;
use App\Models\User;
use App\Services\CounsellorRecognitionService;
use App\Services\PlatformFeeWaiverService;
use App\Support\AdminAuthority;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Facades\Notification;

// SCRUM-587 (M3): an administrator never acts on a counsellor caring for them or a ward right now -- verifying,
// revoking, recognising, fee waivers, pricing, payouts, their profile or account, ringing them for someone else's
// urgent help, a report or suspension about them. Refused with "You're a client of this counsellor..."; another
// administrator (one the counsellor isn't caring for) still can. The lock lifts once that care has ended.

beforeEach(fn () => Notification::fake());

function aacgAdmin(bool $super = true): User
{
    return User::factory()->adult()->has(Administrator::factory()->state(['type' => $super ? AdministratorTypeEnum::super->value : AdministratorTypeEnum::normal->value]))->create();
}

function aacgCounsellor(): Counsellor
{
    return Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
}

// [an administrator, a counsellor caring for them (or for $for: 'ward', 'group'), the therapy or group]
function aacgCared(string $for = 'self'): array
{
    $admin = aacgAdmin();
    $counsellor = aacgCounsellor();

    if ($for === 'group') {
        $group = GroupTherapy::factory()->create(['addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id, 'status' => TherapyStatusEnum::in_session->value]);
        $group->counsellors()->attach($counsellor->id, ['state' => CounsellorGroupTherapyStateEnum::active->value, 'role' => 'NORMAL']);
        $group->users()->attach($admin->id, ['anonymous' => true, 'background_story' => 'x']);

        return [$admin, $counsellor, $group];
    }

    $client = $admin;
    if ($for === 'ward') {
        $client = User::factory()->adult()->create();
        Guardianship::query()->create(['guardian_id' => $admin->id, 'ward_id' => $client->id, 'ward_was_minor_at_creation' => false]);
    }

    $therapy = Therapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $client->id, 'counsellor_id' => $counsellor->id, 'status' => TherapyStatusEnum::in_session->value]);

    return [$admin, $counsellor, $therapy];
}

function aacgRefused(Closure $run): void
{
    expect($run)->toThrow(AdminInvolvedException::class, __('admin.involvement.counsellor'));
}

test('the guard refuses an administrator a counsellor is caring for, through their therapy, a ward\'s or a group', function (string $for) {
    [$admin, $counsellor] = aacgCared($for);

    aacgRefused(fn () => AdminAuthority::refuseIfCaredForBy($admin, $counsellor));
    expect(AdminAuthority::overCounsellor($admin, $counsellor))->toBeFalse()
        ->and(AdminAuthority::caredForBy($admin, $counsellor))->toBeTrue()
        ->and(AdminAuthority::overCounsellor(aacgAdmin(), $counsellor))->toBeTrue();
})->with(['self', 'ward', 'group']);

test('verification: no answering their verification request, revoking it, or verifying them directly', function () {
    [$admin, $counsellor] = aacgCared();
    $request = Request::factory()->create(['type' => RequestTypeEnum::counsellor->value, 'status' => RequestStatusEnum::pending->value, 'from_type' => Counsellor::class, 'from_id' => $counsellor->id, 'for_type' => Counsellor::class, 'for_id' => $counsellor->id, 'data' => []]);
    $respond = fn (User $who) => EnsureUserCanRespondToRequestAction::new()->execute(RequestResponseDTO::new()->fromArray(['user' => $who, 'request' => $request]));

    expect(fn () => $respond($admin))->toThrow(AdminInvolvedException::class, __('admin.involvement.request'));
    $respond(aacgAdmin());

    aacgRefused(fn () => EnsureCanRevokeCounsellorVerificationAction::new()->execute($admin, $counsellor, 'A reason that is long enough.'));
    expect(EnsureCanRevokeCounsellorVerificationAction::new()->execute(aacgAdmin(), $counsellor, 'A reason that is long enough.'))->toBe('A reason that is long enough.');

    $this->actingAs($admin)->postJson(route('admin.account_setup.counsellors.verify', ['counsellorId' => $counsellor->id]), ['reason' => 'A reason that is long enough.'])
        ->assertForbidden()->assertJsonPath('message', __('admin.involvement.counsellor'));
});

test('their counsellor\'s statistics and verification history are not theirs to see', function () {
    [$admin, $counsellor] = aacgCared();

    $this->actingAs($admin)->getJson(route('admin.counsellors.stats', ['counsellorId' => $counsellor->id]))
        ->assertForbidden()->assertJsonPath('message', __('admin.involvement.counsellor'));
    $this->actingAs($admin)->getJson(route('admin.counsellors.verification.events', ['counsellorId' => $counsellor->id]))->assertNotFound();
    $this->actingAs(aacgAdmin())->getJson(route('admin.counsellors.verification.events', ['counsellorId' => $counsellor->id]))->assertOk();
});

test('recognition and fee waivers: never deciding on their own counsellor', function () {
    [$admin, $counsellor] = aacgCared();
    $month = now()->format('Y-m');

    aacgRefused(fn () => CounsellorRecognitionService::new()->skip(CounsellorRecognitionDTO::new()->fromArray(['user' => $admin, 'counsellorId' => $counsellor->id, 'month' => $month])));
    aacgRefused(fn () => PlatformFeeWaiverService::new()->getForCounsellorForAdmin(PlatformFeeWaiverDTO::new()->fromArray(['user' => $admin, 'counsellorId' => $counsellor->id])));
    expect(PlatformFeeWaiverService::new()->getForCounsellorForAdmin(PlatformFeeWaiverDTO::new()->fromArray(['user' => aacgAdmin(), 'counsellorId' => $counsellor->id]))['counsellor']->id)->toBe($counsellor->id);
});

test('pricing, payouts, their profile and deleting it: refused for the client-admin, allowed for another', function () {
    [$admin, $counsellor] = aacgCared();
    $runs = fn (User $who) => [
        fn () => EnsureUserCanSetCounsellorPricingAction::new()->execute(CounsellorPricingDTO::new()->fromArray(['user' => $who, 'counsellor' => $counsellor])),
        fn () => GetPayoutTargetCounsellorAction::new()->execute(TriggerPayoutDTO::new()->fromArray(['user' => $who, 'counsellorId' => $counsellor->id])),
        fn () => EnsureCanUpdateCounsellorAction::new()->execute(UpdateCounsellorDTO::new()->fromArray(['user' => $who, 'counsellor' => $counsellor])),
        fn () => EnsureCanDeleteCounsellorAction::new()->execute(DeleteCounsellorDTO::new()->fromArray(['user' => $who, 'counsellor' => $counsellor])),
    ];

    foreach ($runs($admin) as $run) {
        aacgRefused($run);
    }

    // Another administrator gets past the involvement check (deleting is then refused for its own reason: care is
    // running).
    $outsider = aacgAdmin();
    foreach ($runs($outsider) as $run) {
        try {
            $run();
        } catch (AdminInvolvedException $e) {
            $this->fail('An uninvolved administrator was refused as involved.');
        } catch (CannotDeleteCounsellorException) {
        }
    }
    expect(GetPayoutTargetCounsellorAction::new()->execute(TriggerPayoutDTO::new()->fromArray(['user' => $outsider, 'counsellorId' => $counsellor->id]))->id)->toBe($counsellor->id);
});

test('their counsellor\'s account: no edit, delete or two-factor reset, nor a ward\'s account', function () {
    [$admin, $counsellor] = aacgCared('ward');
    $ward = Guardianship::query()->where('guardian_id', $admin->id)->firstOrFail()->ward;

    $this->actingAs($admin)->deleteJson(route('admin.users.delete', ['userId' => $counsellor->user_id]))
        ->assertForbidden()->assertJsonPath('message', __('admin.involvement.counsellor'));
    expect(fn () => ResetTwoFactorByAdminAction::new()->execute($admin, $counsellor->user, null))
        ->toThrow(AdminInvolvedException::class, __('admin.involvement.counsellor'));
    expect(fn () => AdminAuthority::mayActOnPerson($admin, $ward))->toThrow(AdminInvolvedException::class, __('admin.involvement.person'))
        ->and(AdminAuthority::mayActOnPerson(aacgAdmin(), $ward))->toBeTrue()
        ->and(User::query()->find($counsellor->user_id))->not->toBeNull();
});

test('a report or suspension about their counsellor involves them', function () {
    [$admin, $counsellor] = aacgCared();
    $report = Report::factory()->create(['addedby_type' => User::class, 'addedby_id' => User::factory()->create()->id, 'data' => ['counsellorId' => $counsellor->id]]);
    $suspension = Suspension::create(['user_id' => $counsellor->user_id, 'report_id' => $report->id, 'scope' => 'counsellor', 'starts_at' => now()->subMinute(), 'public_reason' => 'aacg']);

    expect($report->involves($admin))->toBeTrue()
        ->and($suspension->involves($admin))->toBeTrue()
        ->and($report->fresh()->involves(aacgAdmin()))->toBeFalse()
        ->and($suspension->fresh()->involves(aacgAdmin()))->toBeFalse();
});

test('the lock lifts once their care with that counsellor has ended', function () {
    [$admin, $counsellor, $therapy] = aacgCared();
    $therapy->update(['status' => TherapyStatusEnum::ended->value]);
    AdminAuthority::forgetAll();

    expect(AdminAuthority::overCounsellor($admin, $counsellor))->toBeTrue();
    EnsureCanRevokeCounsellorVerificationAction::new()->execute($admin, $counsellor, 'A reason that is long enough.');
});

test('their counsellor\'s payout overview is not theirs to see; the admin lists mark that counsellor involved', function () {
    [$admin, $counsellor] = aacgCared();
    $unrelated = aacgCounsellor();

    $this->actingAs($admin)->getJson(route('admin.payouts.counsellor-overview', ['counsellorId' => $counsellor->id]))
        ->assertForbidden()->assertJsonPath('message', __('admin.involvement.counsellor'));

    $rows = collect($this->actingAs($admin)->get(route('administrator.counsellors'))->assertOk()->viewData('page')['props']['counsellors']['data']);
    expect($rows->firstWhere('id', $counsellor->id)['viewerInvolved'])->toBeTrue()
        ->and($rows->firstWhere('id', $unrelated->id)['viewerInvolved'])->toBeFalse();

    $other = collect($this->actingAs(aacgAdmin())->get(route('administrator.counsellors'))->viewData('page')['props']['counsellors']['data']);
    expect($other->firstWhere('id', $counsellor->id)['viewerInvolved'])->toBeFalse();
});

test('their counsellor\'s licence documents, contact details and revocation are not theirs to see', function () {
    [$admin, $counsellor] = aacgCared();
    $license = License::factory()->create([
        'number' => 'AACG-1',
        'licensing_authority_id' => LicensingAuthority::factory()->create(['name' => 'aacg Board', 'type' => LicensingAuthorityTypeEnum::values()[0], 'license_type' => LicensingTypeEnum::values()[0]])->id,
        'for_type' => Counsellor::class, 'for_id' => $counsellor->id,
        'addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id,
    ]);
    $file = File::factory()->create(['name' => 'id.jpg', 'path' => 'licenses', 'storage' => 'license_documents', 'mime' => 'image/jpeg']);
    $license->files()->attach($file->id);

    expect(fn () => EnsureUserCanViewLicenseDocumentAction::new()->execute($admin, $license, $file))->toThrow(LicenseDocumentAccessDeniedException::class);
    EnsureUserCanViewLicenseDocumentAction::new()->execute(aacgAdmin(), $license, $file);

    $request = Request::factory()->create(['type' => RequestTypeEnum::counsellor->value, 'status' => RequestStatusEnum::pending->value, 'from_type' => Counsellor::class, 'from_id' => $counsellor->id, 'for_type' => Counsellor::class, 'for_id' => $counsellor->id, 'data' => ['nationalIdLicense' => $license->id]]);
    $as = function (User $viewer) {
        $http = HttpRequest::create('/');
        $http->setUserResolver(fn () => $viewer);

        return $http;
    };
    $row = (new AdminCounsellorVerificationRequestResource($request))->toArray($as($admin));
    expect($row['viewerInvolved'])->toBeTrue()
        ->and($row)->not->toHaveKey('nationalIdLicense')
        ->and($row['counsellor'])->not->toHaveKey('phone')->not->toHaveKey('email');

    $counsellor->forceFill(['verification_revoked_at' => now()])->save();
    expect((new AdminCounsellorResource($counsellor->fresh()))->resolve($as($admin)))->not->toHaveKey('revocation')
        ->and((new AdminCounsellorResource($counsellor->fresh()))->resolve($as(aacgAdmin())))->toHaveKey('revocation');
});

test('a ward\'s own counsellor profile counts as involved on the admin rows, not only one caring for them', function () {
    $admin = aacgAdmin();
    $ward = User::factory()->adult()->create();
    Guardianship::query()->create(['guardian_id' => $admin->id, 'ward_id' => $ward->id, 'ward_was_minor_at_creation' => false]);
    $wardsProfile = Counsellor::factory()->create(['user_id' => $ward->id]);
    $own = Counsellor::factory()->create(['user_id' => $admin->id]);
    $http = HttpRequest::create('/');
    $http->setUserResolver(fn () => $admin);

    expect(AdminAuthority::involvedWithCounsellor($admin, $wardsProfile))->toBeTrue()
        ->and(AdminAuthority::involvedWithCounsellor($admin, $own))->toBeFalse()
        ->and((new AdminCounsellorResource($wardsProfile))->resolve($http)['viewerInvolved'])->toBeTrue();
});
