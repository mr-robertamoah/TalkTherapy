<?php

use App\Actions\Admin\EnsureCanReviewOrganizationsAction;
use App\Actions\Admin\GetAdminToDoCountsAction;
use App\Actions\Admin\GetOrganizationForAdminAction;
use App\Actions\Admin\GetOrganizationsForAdminAction;
use App\Enums\AdministratorTypeEnum;
use App\Enums\LicensingAuthorityTypeEnum;
use App\Enums\LicensingTypeEnum;
use App\Enums\OrganizationAdminRoleEnum;
use App\Enums\RequestStatusEnum;
use App\Enums\RequestTypeEnum;
use App\Exceptions\OrganizationException;
use App\Http\Middleware\EnsureUserIsAdmin;
use App\Models\Administrator;
use App\Models\Counsellor;
use App\Models\License;
use App\Models\LicensingAuthority;
use App\Models\Organization;
use App\Models\Request;
use App\Models\User;
use App\Notifications\CounsellorVerificationRequestRejectedNotification;
use App\Notifications\OrganizationVerificationRequestRejectedNotification;
use App\Support\AdminListFilters;
use App\Support\AdminNavigation;
use App\Support\AdminRequestQueue;
use Database\Seeders\AdminOrganizationDemoSeeder;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Facades\Notification;

// SCRUM-526: Admin > People > Organisations and an organisation's admin page (administrators only), and a reason
// required to reject a counsellor's or an organisation's verification -- kept, shown and sent to whoever asked.
// Helpers are file-local and aop-prefixed (--parallel).

function aopAdmin(string $type = 'NORMAL'): User
{
    return User::factory()->adult()->has(Administrator::factory()->state(['type' => $type]))->create();
}

function aopOrganization(array $attributes = [], ?User $owner = null): Organization
{
    $organization = Organization::factory()->create([
        'name' => 'Harbour Wellbeing',
        'legal_name' => 'Harbour Wellbeing Trust Ltd',
        'registration_number' => 'CS-0042',
        'verified_at' => null,
        ...$attributes,
    ]);

    if ($owner) {
        $organization->admins()->attach($owner->id, ['role' => OrganizationAdminRoleEnum::owner->value]);
    }

    return $organization;
}

function aopVerificationRequest(Organization $organization, string $status = 'PENDING', array $data = []): Request
{
    $request = new Request([
        'type' => RequestTypeEnum::organization->value,
        'status' => $status,
        'data' => ['legalName' => $organization->legal_name, 'registrationNumber' => $organization->registration_number, ...$data],
    ]);
    $request->from()->associate($organization);
    $request->for()->associate($organization);
    $request->save();

    return $request;
}

function aopCounsellorRequest(): array
{
    $counsellor = Counsellor::factory()->unverified()->create(['user_id' => User::factory()->adult()->create(['email_verified_at' => now()])->id]);
    $authority = LicensingAuthority::factory()->create(['name' => 'Board', 'type' => LicensingAuthorityTypeEnum::values()[0], 'license_type' => LicensingTypeEnum::values()[0]]);
    $licences = collect(['GHA-1', 'GPC-1'])->map(fn (string $number) => License::factory()->create([
        'number' => $number,
        'licensing_authority_id' => $authority->id,
        'for_type' => Counsellor::class, 'for_id' => $counsellor->id,
        'addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id,
    ]));

    $request = new Request([
        'type' => RequestTypeEnum::counsellor->value,
        'status' => RequestStatusEnum::pending->value,
        'data' => ['nationalIdLicense' => $licences[0]->id, 'otherLicense' => $licences[1]->id],
    ]);
    $request->from()->associate($counsellor);
    $request->for()->associate($counsellor);
    $request->save();

    return [$counsellor, $request];
}

test('a guest is sent to sign in, and a non-admin home -- an organisation\'s own owner too', function () {
    $owner = User::factory()->adult()->create();
    $organization = aopOrganization(owner: $owner);

    $this->get(route('administrator.organizations'))->assertRedirect(route('login'));
    $this->get(route('administrator.organizations.show', ['organization' => $organization->id]))->assertRedirect(route('login'));

    foreach ([User::factory()->adult()->create(), $owner] as $person) {
        $this->actingAs($person)->get(route('administrator.organizations'))
            ->assertRedirect(route('home'))->assertSessionHas('message', EnsureUserIsAdmin::MESSAGE);
        $this->actingAs($person)->get(route('administrator.organizations.show', ['organization' => $organization->id]))
            ->assertRedirect(route('home'))->assertSessionHas('message', EnsureUserIsAdmin::MESSAGE);
    }
});

test('the actions refuse anyone who isn\'t an administrator, however they are called', function () {
    $organization = aopOrganization();

    foreach ([null, User::factory()->adult()->create()] as $viewer) {
        expect(fn () => GetOrganizationsForAdminAction::new()->execute($viewer, AdminListFilters::fromRequest(HttpRequest::create('/'))))->toThrow(OrganizationException::class)
            ->and(fn () => GetOrganizationForAdminAction::new()->execute($viewer, $organization))->toThrow(OrganizationException::class)
            ->and(fn () => EnsureCanReviewOrganizationsAction::new()->execute($viewer))->toThrow(OrganizationException::class);
    }
});

test('an administrator lists organisations -- waiting ones first -- and searches them by name, legal name or registration number', function () {
    $verified = aopOrganization(['name' => 'Calm Waters', 'legal_name' => 'Calm Waters Ltd', 'registration_number' => 'CW-1', 'verified_at' => now()]);
    $waiting = aopOrganization();
    aopVerificationRequest($waiting);
    $admin = aopAdmin();

    $this->actingAs($admin)->get(route('administrator.organizations'))->assertOk()->assertInertia(fn ($page) => $page
        ->component('Admin/People/Organizations')
        ->has('organizations.data', 2)
        ->where('organizations.data.0.id', $waiting->id)
        ->where('organizations.data.0.pendingVerification', true)
        ->where('organizations.data.0.registrationNumber', 'CS-0042')
        ->where('organizations.data.1.id', $verified->id)
        ->where('organizations.filters', []));

    foreach (['Harbour', 'Trust Ltd', 'CS-0042'] as $term) {
        $this->get(route('administrator.organizations', ['search' => $term]))->assertInertia(fn ($page) => $page
            ->has('organizations.data', 1)->where('organizations.data.0.id', $waiting->id));
    }

    $this->get(route('administrator.organizations', ['status' => 'pending']))->assertInertia(fn ($page) => $page
        ->has('organizations.data', 1)->where('organizations.data.0.id', $waiting->id)->where('organizations.filters.status', 'pending'));
    $this->get(route('administrator.organizations', ['status' => 'verified']))->assertInertia(fn ($page) => $page
        ->has('organizations.data', 1)->where('organizations.data.0.id', $verified->id));
    // Anything else lists them all.
    $this->get(route('administrator.organizations', ['status' => 'nonsense']))->assertInertia(fn ($page) => $page
        ->has('organizations.data', 2)->where('organizations.filters', []));
});

test('an organisation\'s page has what is needed to verify it, its admins by name only', function () {
    $owner = User::factory()->adult()->create(['username' => 'harbour_owner', 'gender' => 'FEMALE', 'country' => 'Ghana']);
    $organization = aopOrganization(['email' => 'hello@harbour.example.com', 'phone' => '0200000000'], $owner);
    $old = aopVerificationRequest($organization, RequestStatusEnum::rejected->value, ['rejectionReason' => 'Number not found']);
    $pending = aopVerificationRequest($organization);

    $this->actingAs(aopAdmin())->get(route('administrator.organizations.show', ['organization' => $organization->id]))->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Admin/People/OrganizationShow')
            ->where('organization.legalName', 'Harbour Wellbeing Trust Ltd')
            ->where('organization.registrationNumber', 'CS-0042')
            ->where('organization.email', 'hello@harbour.example.com')
            ->where('organization.verification.pendingRequestId', $pending->id)
            ->has('organization.verification.requests', 2)
            ->where('organization.verification.requests.0.id', $pending->id)
            ->where('organization.verification.requests.1.id', $old->id)
            ->where('organization.verification.requests.1.rejectionReason', 'Number not found')
            ->has('organization.admins', 1)
            ->where('organization.admins.0.username', 'harbour_owner')
            ->where('organization.admins.0.role', OrganizationAdminRoleEnum::owner->value)
            ->missing('organization.admins.0.email')
            ->missing('organization.admins.0.gender')
            ->missing('organization.admins.0.dob')
            ->has('organization.billing'));

    $this->get(route('administrator.organizations.show', ['organization' => 999999]))->assertNotFound();
});

test('rejecting an organisation\'s verification needs a reason, which is kept and sent to its owner and admins', function () {
    Notification::fake();
    $owner = User::factory()->adult()->create(['email_verified_at' => now()]);
    $organization = aopOrganization(owner: $owner);
    $coAdmin = User::factory()->adult()->create();
    $organization->admins()->attach($coAdmin->id, ['role' => OrganizationAdminRoleEnum::admin->value]);
    $request = aopVerificationRequest($organization);
    $admin = aopAdmin();

    $this->actingAs($admin)->postJson(route('requests.respond', ['requestId' => $request->id]), ['response' => 'rejected'])
        ->assertStatus(422)->assertJsonPath('error', 'A reason is required to reject a verification request.');
    $this->postJson(route('requests.respond', ['requestId' => $request->id]), ['response' => 'rejected', 'reason' => '   '])->assertStatus(422);
    $this->postJson(route('requests.respond', ['requestId' => $request->id]), ['response' => 'rejected', 'reason' => str_repeat('a', 1001)])->assertStatus(422);
    expect($request->fresh()->status)->toBe(RequestStatusEnum::pending->value);
    Notification::assertNothingSent();

    $this->postJson(route('requests.respond', ['requestId' => $request->id]), ['response' => 'rejected', 'reason' => '  Registration number not found.  '])
        ->assertSuccessful()
        ->assertJsonPath('request.rejectionReason', 'Registration number not found.');

    $request->refresh();
    expect($request->status)->toBe(RequestStatusEnum::rejected->value)
        ->and($request->data['rejectionReason'])->toBe('Registration number not found.')
        ->and($request->data['legalName'])->toBe('Harbour Wellbeing Trust Ltd')
        ->and($request->responded_by_id)->toBe($admin->id)
        ->and($organization->fresh()->isVerified())->toBeFalse();

    foreach ([$owner, $coAdmin] as $person) {
        Notification::assertSentTo($person, OrganizationVerificationRequestRejectedNotification::class, function ($notification, $channels) use ($person) {
            $mail = $notification->toMail($person);

            return in_array('database', $channels, true)
                && in_array('Registration number not found.', $mail->introLines, true)
                && str_contains(OrganizationVerificationRequestRejectedNotification::present($notification->toArray($person))->message, 'Registration number not found.');
        });
    }
});

test('approving an organisation verifies it, with no reason needed and nobody told it was rejected', function () {
    Notification::fake();
    $organization = aopOrganization(owner: User::factory()->adult()->create());
    $request = aopVerificationRequest($organization);

    $this->actingAs(aopAdmin())->postJson(route('requests.respond', ['requestId' => $request->id]), ['response' => 'accepted'])->assertSuccessful();

    expect($organization->fresh()->isVerified())->toBeTrue();
    Notification::assertNotSentTo($organization->admins, OrganizationVerificationRequestRejectedNotification::class);
});

test('nobody but an administrator answers an organisation\'s verification -- not its own owner', function () {
    $owner = User::factory()->adult()->create();
    $organization = aopOrganization(owner: $owner);
    $request = aopVerificationRequest($organization);

    foreach ([$owner, User::factory()->adult()->create()] as $person) {
        $this->actingAs($person)->postJson(route('requests.respond', ['requestId' => $request->id]), ['response' => 'accepted'])
            ->assertStatus(422);
    }

    expect($request->fresh()->status)->toBe(RequestStatusEnum::pending->value)
        ->and($organization->fresh()->isVerified())->toBeFalse();
});

test('rejecting a counsellor\'s verification needs a reason, which is kept, shown to admins and sent to the counsellor', function () {
    Notification::fake();
    [$counsellor, $request] = aopCounsellorRequest();
    $admin = aopAdmin();

    $this->actingAs($admin)->postJson(route('requests.respond', ['requestId' => $request->id]), ['response' => 'rejected'])
        ->assertStatus(422)->assertJsonPath('error', 'A reason is required to reject a verification request.');
    expect($request->fresh()->status)->toBe(RequestStatusEnum::pending->value);

    $this->postJson(route('requests.respond', ['requestId' => $request->id]), ['response' => 'rejected', 'reason' => 'The licence photo is unreadable.'])
        ->assertSuccessful();

    expect($request->fresh()->status)->toBe(RequestStatusEnum::rejected->value)
        ->and($request->fresh()->data['rejectionReason'])->toBe('The licence photo is unreadable.');

    Notification::assertSentTo($counsellor, CounsellorVerificationRequestRejectedNotification::class, function ($notification) use ($counsellor) {
        return in_array('The licence photo is unreadable.', $notification->toMail($counsellor)->introLines, true);
    });

    $this->get(route('administrator.counsellor_verification', ['status' => 'REJECTED']))
        ->assertInertia(fn ($page) => $page->where('requests.data.0.rejectionReason', 'The licence photo is unreadable.'));
});

test('a reason in an email can\'t become a heading or a list', function () {
    $owner = User::factory()->adult()->create(['email_verified_at' => now()]);
    $organization = aopOrganization(owner: $owner);

    $mail = (new OrganizationVerificationRequestRejectedNotification($organization, "# Heading\nsecond line"))->toMail($owner);

    expect(collect($mail->introLines)->first(fn ($line) => str_contains($line, 'Heading')))->not->toStartWith('#');
});

test('the Organisations sidebar item carries the waiting verifications\' badge, and the queue links to the list', function () {
    aopVerificationRequest(aopOrganization());
    aopVerificationRequest(aopOrganization(['name' => 'Second']));
    GetAdminToDoCountsAction::forget();
    $admin = aopAdmin();

    $item = collect(AdminNavigation::for($admin))->firstWhere('key', 'people')['items'];
    $organisations = collect($item)->firstWhere('key', 'organizations');

    expect($organisations['route'])->toBe('administrator.organizations')
        ->and($organisations['countKey'])->toBe('organizationVerifications')
        ->and(GetAdminToDoCountsAction::new()->badges($admin)['organizationVerifications'])->toBe(2)
        ->and(AdminRequestQueue::page(RequestTypeEnum::organization->value)['route'])->toBe('administrator.organizations')
        ->and(AdminNavigation::for(User::factory()->adult()->create()))->toBe([]);

    $this->actingAs($admin)->getJson(route('admin.badges'))->assertOk()->assertJsonPath('badges.organizationVerifications', 2);
    $this->actingAs(User::factory()->adult()->create())->getJson(route('admin.badges'))->assertForbidden();
});

test('the demo seeder makes one organisation waiting and one rejected with a reason, and runs again without duplicates', function () {
    aopAdmin(AdministratorTypeEnum::super->value);

    $this->seed(AdminOrganizationDemoSeeder::class);
    $this->seed(AdminOrganizationDemoSeeder::class);

    $pending = Organization::query()->where('name', AdminOrganizationDemoSeeder::PENDING)->sole();
    $rejected = Organization::query()->where('name', AdminOrganizationDemoSeeder::REJECTED)->sole();

    expect($pending->sentRequests()->sole()->status)->toBe(RequestStatusEnum::pending->value)
        ->and($pending->admins()->count())->toBe(2)
        ->and($rejected->sentRequests()->sole()->data['rejectionReason'])->toBe(AdminOrganizationDemoSeeder::REJECTION_REASON);
});
