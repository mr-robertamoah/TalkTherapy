<?php

use App\Actions\Organization\CreateOrganizationCounsellorAffiliationAction;
use App\Actions\Organization\CreateOrganizationMemberAction;
use App\Actions\Organization\GetRetainerCoveringOrganizationAction;
use App\Enums\OrganizationAdminRoleEnum;
use App\Enums\OrganizationCounsellorStatusEnum;
use App\Enums\OrganizationMemberStatusEnum;
use App\Enums\RequestStatusEnum;
use App\Enums\RequestTypeEnum;
use App\Models\Counsellor;
use App\Models\Organization;
use App\Models\OrganizationCounsellor;
use App\Models\OrganizationMember;
use App\Models\OrganizationMemberBillingConfig;
use App\Models\Request;
use App\Models\User;
use App\Notifications\OrganizationCounsellorAffiliationEndedNotification;
use App\Notifications\OrganizationCounsellorCompensationChangeProposedNotification;
use App\Notifications\OrganizationMembershipEndedNotification;
use Database\Seeders\OrganizationLifecycleDemoSeeder;
use Illuminate\Support\Facades\Notification;

// SCRUM-519: creating an organisation from the UI, proposing a counsellor's terms, and ending a membership or a
// counsellor's affiliation -- only the organisation's owners and admins, never a member, another organisation's admin
// or a stranger.

/** @return array{Organization, User, User} the organisation, its owner and a plain admin */
function olcOrganization(): array
{
    $organization = Organization::factory()->create(['is_provider' => true, 'is_consumer' => true, 'verified_at' => now()]);
    $owner = User::factory()->create();
    $admin = User::factory()->create();
    $organization->admins()->attach($owner->id, ['role' => OrganizationAdminRoleEnum::owner->value]);
    $organization->admins()->attach($admin->id, ['role' => OrganizationAdminRoleEnum::admin->value]);

    return [$organization, $owner, $admin];
}

function olcMember(Organization $organization, array $attributes = []): OrganizationMember
{
    return OrganizationMember::factory()->create(['organization_id' => $organization->id, 'user_id' => User::factory()->create(['email_verified_at' => now()]), ...$attributes]);
}

function olcAffiliation(Organization $organization, string $status = 'PENDING'): OrganizationCounsellor
{
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()]);

    return OrganizationCounsellor::factory()->create(['organization_id' => $organization->id, 'counsellor_id' => $counsellor->id, 'status' => $status]);
}

// Who must never manage the organisation: one of its members, another organisation's owner, a stranger.
function olcOutsiders(Organization $organization): array
{
    [, $otherOwner] = olcOrganization();

    return [
        'member' => olcMember($organization)->user,
        'other org owner' => $otherOwner,
        'stranger' => User::factory()->create(),
    ];
}

function olcPendingTerms(OrganizationCounsellor $affiliation, User $proposer): Request
{
    $request = new Request([
        'type' => RequestTypeEnum::organizationCounsellorCompensationChange->value,
        'status' => RequestStatusEnum::pending->value,
        'round' => 1,
        'expires_at' => now()->addDays(7),
        'data' => ['type' => 'FREE', 'proposedById' => $proposer->id],
    ]);
    $request->from()->associate($affiliation->organization);
    $request->to()->associate($affiliation->counsellor);
    $request->for()->associate($affiliation);
    $request->save();

    return $request;
}

// --- creating an organisation ---

test('a signed-in person creates an organisation from the page form and lands on its dashboard as its owner, verification pending', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user)->post(route('organizations.store'), [
        'name' => 'Harbour Wellbeing',
        'legalName' => 'Harbour Wellbeing Ltd',
        'registrationNumber' => 'REG-OLC-1',
        'isProvider' => true,
        'isConsumer' => false,
    ]);

    $organization = Organization::query()->where('registration_number', 'REG-OLC-1')->firstOrFail();
    $response->assertRedirect(route('organizations.dashboard', ['organizationId' => $organization->id]))
        ->assertSessionHas('successAlert');
    expect($organization->isVerified())->toBeFalse()
        ->and($organization->admins()->whereKey($user->id)->first()->pivot->role)->toBe(OrganizationAdminRoleEnum::owner->value)
        ->and($organization->hasPendingVerificationRequest())->toBeTrue();

    $this->get(route('organizations.dashboard', ['organizationId' => $organization->id]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('Organization/Show')->where('organization.isVerified', false));
});

test('creating an organisation still answers a script with JSON', function () {
    $this->actingAs(User::factory()->create())
        ->postJson(route('organizations.store'), ['name' => 'Json Org', 'registrationNumber' => 'REG-OLC-JSON', 'isProvider' => false, 'isConsumer' => true])
        ->assertOk()
        ->assertJsonPath('organization.name', 'Json Org');
});

test('an organisation needs a name, a registration number and at least one role', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->from(route('organizations.mine.dashboard'))
        ->post(route('organizations.store'), ['name' => '', 'registrationNumber' => '', 'isProvider' => true, 'isConsumer' => false])
        ->assertSessionHasErrors(['name', 'registrationNumber']);

    $this->actingAs($user)->from(route('organizations.mine.dashboard'))
        ->post(route('organizations.store'), ['name' => 'Neither', 'registrationNumber' => 'REG-OLC-2', 'isProvider' => false, 'isConsumer' => false])
        ->assertRedirect(route('organizations.mine.dashboard'))
        ->assertSessionHasErrors('alert');

    expect(Organization::query()->where('registration_number', 'REG-OLC-2')->exists())->toBeFalse();
});

test('a guest cannot create an organisation', function () {
    $this->post(route('organizations.store'), ['name' => 'X', 'registrationNumber' => 'REG-OLC-3', 'isProvider' => true, 'isConsumer' => true])
        ->assertRedirect(route('login'));

    expect(Organization::query()->where('registration_number', 'REG-OLC-3')->exists())->toBeFalse();
});

// --- proposing terms ---

test('an owner or a plain admin proposes terms on a pending or active affiliation; the row then shows them awaiting the counsellor', function (string $who, string $status) {
    Notification::fake();
    [$organization, $owner, $admin] = olcOrganization();
    $affiliation = olcAffiliation($organization, $status);
    $actor = $who === 'owner' ? $owner : $admin;

    $this->actingAs($actor)
        ->postJson(route('organization_counsellors.compensations.store', ['organizationCounsellorId' => $affiliation->id]), ['type' => 'FIXED', 'amount' => 1500, 'currency' => 'USD'])
        ->assertOk();

    expect($affiliation->pendingCompensationRequest()->first()?->data['amount'])->toBe(150000); // SCRUM-607: typed as USD 1,500, saved in cents
    Notification::assertSentTo($affiliation->counsellor, OrganizationCounsellorCompensationChangeProposedNotification::class);

    $this->get(route('organizations.dashboard', ['organizationId' => $organization->id]))
        ->assertInertia(fn ($page) => $page->where('counsellors.data.0.pendingTerms.awaiting', 'COUNSELLOR'));
})->with(['owner', 'admin'])->with(['PENDING', 'ACTIVE']);

test('a negotiated-rate percentage needs the rate itself', function () {
    [$organization, $owner] = olcOrganization();
    $affiliation = olcAffiliation($organization);

    $this->actingAs($owner)
        ->postJson(route('organization_counsellors.compensations.store', ['organizationCounsellorId' => $affiliation->id]), ['type' => 'PERCENTAGE', 'percentage' => 40, 'basis' => 'NEGOTIATED_RATE'])
        ->assertStatus(422)
        ->assertJsonValidationErrors('negotiatedRateAmount');
});

test('no one outside the organisation\'s owners and admins can propose terms', function () {
    [$organization] = olcOrganization();
    $affiliation = olcAffiliation($organization);

    foreach (olcOutsiders($organization) as $outsider) {
        $this->actingAs($outsider)
            ->postJson(route('organization_counsellors.compensations.store', ['organizationCounsellorId' => $affiliation->id]), ['type' => 'FREE'])
            ->assertForbidden();
    }

    expect($affiliation->pendingCompensationRequest()->exists())->toBeFalse();
});

test('terms can\'t be proposed on an ended affiliation', function () {
    [$organization, $owner] = olcOrganization();
    $affiliation = olcAffiliation($organization, 'ENDED');

    $this->actingAs($owner)
        ->postJson(route('organization_counsellors.compensations.store', ['organizationCounsellorId' => $affiliation->id]), ['type' => 'FREE'])
        ->assertStatus(422)
        ->assertJsonPath('message', 'This affiliation has ended. Invite the counsellor again to agree new terms.');
});

// --- ending a membership ---

test('an owner or a plain admin ends a membership; the member is told, with the reason', function (string $who) {
    Notification::fake();
    [$organization, $owner, $admin] = olcOrganization();
    $membership = olcMember($organization);
    $actor = $who === 'owner' ? $owner : $admin;

    $this->actingAs($actor)
        ->postJson(route('organization_members.end', ['organizationMemberId' => $membership->id]), ['reason' => '  Contract over  '])
        ->assertOk()
        ->assertJsonPath('member.status', OrganizationMemberStatusEnum::ended->value)
        ->assertJsonPath('member.endReason', 'Contract over');

    $membership->refresh();
    expect($membership->status)->toBe(OrganizationMemberStatusEnum::ended->value)
        ->and($membership->ended_by_id)->toBe($actor->id)
        ->and($membership->ended_at)->not->toBeNull()
        ->and($membership->end_reason)->toBe('Contract over');
    Notification::assertSentTo($membership->user, OrganizationMembershipEndedNotification::class,
        fn ($notification, $channels) => in_array('mail', $channels, true) && $notification->toArray($membership->user)['reason'] === 'Contract over');
})->with(['owner', 'admin']);

test('the reason is optional, and capped', function () {
    Notification::fake();
    [$organization, $owner] = olcOrganization();
    $membership = olcMember($organization);

    $this->actingAs($owner)
        ->postJson(route('organization_members.end', ['organizationMemberId' => $membership->id]), ['reason' => str_repeat('x', 1001)])
        ->assertStatus(422)->assertJsonValidationErrors('reason');

    $this->actingAs($owner)
        ->postJson(route('organization_members.end', ['organizationMemberId' => $membership->id]), ['reason' => '   '])
        ->assertOk();

    expect($membership->refresh()->end_reason)->toBeNull();
});

test('no one outside the organisation\'s owners and admins can end a membership -- nor tell a missing one from a forbidden one', function () {
    Notification::fake();
    [$organization] = olcOrganization();
    $membership = olcMember($organization);

    foreach (olcOutsiders($organization) as $outsider) {
        $this->actingAs($outsider)
            ->postJson(route('organization_members.end', ['organizationMemberId' => $membership->id]))
            ->assertForbidden();
    }
    // The member can't end their own membership this way either (only the organisation can).
    $this->actingAs($membership->user)
        ->postJson(route('organization_members.end', ['organizationMemberId' => $membership->id]))
        ->assertForbidden();

    $this->actingAs(User::factory()->create())
        ->postJson(route('organization_members.end', ['organizationMemberId' => 999999]))
        ->assertForbidden()
        ->assertJsonPath('message', 'You are not authorized to manage this organization.');

    expect($membership->refresh()->status)->toBe(OrganizationMemberStatusEnum::active->value);
    Notification::assertNothingSent();
});

test('a membership that has ended can\'t be ended again', function () {
    Notification::fake();
    [$organization, $owner] = olcOrganization();
    $membership = olcMember($organization, ['status' => OrganizationMemberStatusEnum::ended->value]);

    $this->actingAs($owner)
        ->postJson(route('organization_members.end', ['organizationMemberId' => $membership->id]))
        ->assertStatus(422)
        ->assertJsonPath('message', 'This membership has already ended.');

    Notification::assertNothingSent();
});

test('once ended, the organisation\'s retainer no longer covers the member', function () {
    Notification::fake();
    [$organization, $owner] = olcOrganization();
    $membership = olcMember($organization);
    OrganizationMemberBillingConfig::factory()->create(['organization_member_id' => $membership->id]);
    olcAffiliation($organization, OrganizationCounsellorStatusEnum::active->value);

    expect(GetRetainerCoveringOrganizationAction::new()->coverageFor($membership->user))->toHaveCount(1);

    $this->actingAs($owner)->postJson(route('organization_members.end', ['organizationMemberId' => $membership->id]))->assertOk();

    expect(GetRetainerCoveringOrganizationAction::new()->coverageFor($membership->user))->toHaveCount(0);
});

test('the dashboard\'s member list shows an ended membership as ended', function () {
    Notification::fake();
    [$organization, $owner] = olcOrganization();
    $membership = olcMember($organization);
    $this->actingAs($owner)->postJson(route('organization_members.end', ['organizationMemberId' => $membership->id]))->assertOk();

    $this->get(route('organizations.dashboard', ['organizationId' => $organization->id]))
        ->assertInertia(fn ($page) => $page
            ->where('members.data.0.status', OrganizationMemberStatusEnum::ended->value)
            ->where('members.data.0.endedAt', fn ($endedAt) => $endedAt !== null));
});

test('a person whose membership ended joins again with the same row, active', function () {
    [$organization] = olcOrganization();
    $membership = olcMember($organization, ['status' => OrganizationMemberStatusEnum::ended->value, 'ended_at' => now(), 'end_reason' => 'x']);
    $accepted = (new Request(['type' => RequestTypeEnum::organizationMemberApplication->value]))
        ->setRelation('for', $organization)->setRelation('from', $membership->user)->setRelation('to', $organization);

    $rejoined = CreateOrganizationMemberAction::new()->execute($accepted);

    expect($rejoined->id)->toBe($membership->id)
        ->and($rejoined->status)->toBe(OrganizationMemberStatusEnum::active->value)
        ->and($rejoined->source)->toBe('APPLIED')
        ->and($rejoined->ended_at)->toBeNull()
        ->and($rejoined->end_reason)->toBeNull();
});

// --- ending a counsellor's affiliation ---

test('an owner or a plain admin ends an affiliation; a negotiation still waiting closes, and the counsellor is told', function (string $who, string $status) {
    Notification::fake();
    [$organization, $owner, $admin] = olcOrganization();
    $affiliation = olcAffiliation($organization, $status);
    $negotiation = olcPendingTerms($affiliation, $owner);
    $actor = $who === 'owner' ? $owner : $admin;

    $this->actingAs($actor)
        ->postJson(route('organization_counsellors.end', ['organizationCounsellorId' => $affiliation->id]), ['reason' => 'Programme closed'])
        ->assertOk()
        ->assertJsonPath('counsellor.status', OrganizationCounsellorStatusEnum::ended->value)
        ->assertJsonPath('counsellor.pendingTerms', null);

    $affiliation->refresh();
    expect($affiliation->status)->toBe(OrganizationCounsellorStatusEnum::ended->value)
        ->and($affiliation->ended_by_id)->toBe($actor->id)
        ->and($affiliation->end_reason)->toBe('Programme closed')
        ->and($negotiation->refresh()->status)->toBe(RequestStatusEnum::inconsequencial->value)
        ->and($negotiation->responded_at)->not->toBeNull();
    Notification::assertSentTo($affiliation->counsellor, OrganizationCounsellorAffiliationEndedNotification::class);
})->with(['owner', 'admin'])->with(['PENDING', 'ACTIVE']);

test('no one outside the organisation\'s owners and admins can end an affiliation', function () {
    Notification::fake();
    [$organization] = olcOrganization();
    $affiliation = olcAffiliation($organization, OrganizationCounsellorStatusEnum::active->value);

    $outsiders = [...olcOutsiders($organization), 'the counsellor' => $affiliation->counsellor->user];
    foreach ($outsiders as $outsider) {
        $this->actingAs($outsider)
            ->postJson(route('organization_counsellors.end', ['organizationCounsellorId' => $affiliation->id]))
            ->assertForbidden();
    }

    $this->actingAs(User::factory()->create())
        ->postJson(route('organization_counsellors.end', ['organizationCounsellorId' => 999999]))
        ->assertForbidden();

    expect($affiliation->refresh()->status)->toBe(OrganizationCounsellorStatusEnum::active->value);
    Notification::assertNothingSent();
});

test('an affiliation that has ended can\'t be ended again', function () {
    [$organization, $owner] = olcOrganization();
    $affiliation = olcAffiliation($organization, OrganizationCounsellorStatusEnum::ended->value);

    $this->actingAs($owner)
        ->postJson(route('organization_counsellors.end', ['organizationCounsellorId' => $affiliation->id]))
        ->assertStatus(422)
        ->assertJsonPath('message', 'This affiliation has already ended.');
});

test('a page visit (not a script) to end one goes back, its refusal as an alert', function () {
    [$organization] = olcOrganization();
    $affiliation = olcAffiliation($organization);

    $this->actingAs(User::factory()->create())->from('/somewhere')
        ->post(route('organization_counsellors.end', ['organizationCounsellorId' => $affiliation->id]))
        ->assertRedirect('/somewhere')
        ->assertSessionHasErrors('alert');
});

test('a counsellor whose affiliation ended is affiliated again on a new invitation, back to pending', function () {
    [$organization] = olcOrganization();
    $affiliation = olcAffiliation($organization, OrganizationCounsellorStatusEnum::ended->value);
    $accepted = (new Request(['type' => RequestTypeEnum::organizationCounsellorInvite->value]))
        ->setRelation('for', $organization)->setRelation('from', $organization)->setRelation('to', $affiliation->counsellor);

    $again = CreateOrganizationCounsellorAffiliationAction::new()->execute($accepted);

    expect($again->id)->toBe($affiliation->id)
        ->and($again->status)->toBe(OrganizationCounsellorStatusEnum::pending->value)
        ->and($again->ended_at)->toBeNull();
});

// --- the demo data ---

// --- the admin-typed reason in the emails ---

test('an end reason can\'t add a heading or a link to the email', function (Closure $notifiable, Closure $notification) {
    [$organization] = olcOrganization();
    $reason = "Budget cut\n# You are reinstated\n[Click here](https://example.com)";

    $html = (string) $notification($organization, $reason)->toMail($notifiable($organization))->render();

    expect($html)->toContain('Budget cut')
        ->not->toMatch('/<h[1-6][^>]*>\s*You are reinstated/')
        ->not->toContain('href="https://example.com"');
})->with([
    'a membership' => [fn (Organization $organization) => olcMember($organization)->user, fn (Organization $organization, string $reason) => new OrganizationMembershipEndedNotification($organization, $reason)],
    'an affiliation' => [fn (Organization $organization) => olcAffiliation($organization)->counsellor, fn (Organization $organization, string $reason) => new OrganizationCounsellorAffiliationEndedNotification($organization, $reason)],
]);

test('the demo seeder makes the lifecycle organisation in the states the feature doc names, and runs again without duplicates', function () {
    $this->seed(OrganizationLifecycleDemoSeeder::class);
    $this->seed(OrganizationLifecycleDemoSeeder::class);

    $organization = Organization::query()->where('name', OrganizationLifecycleDemoSeeder::ORGANIZATION)->sole();
    $user = fn (string $username) => User::query()->where('username', $username)->sole();
    $affiliationOf = fn (string $username) => OrganizationCounsellor::query()->where('organization_id', $organization->id)->where('counsellor_id', $user($username)->counsellor->id)->sole();
    $membershipOf = fn (string $username) => OrganizationMember::query()->where('organization_id', $organization->id)->where('user_id', $user($username)->id)->sole();

    expect($organization->isVerified())->toBeTrue()
        ->and($organization->admins()->whereKey($user('org_lifecycle_owner')->id)->first()->pivot->role)->toBe(OrganizationAdminRoleEnum::owner->value)
        ->and($organization->admins()->whereKey($user('org_lifecycle_admin')->id)->first()->pivot->role)->toBe(OrganizationAdminRoleEnum::admin->value)
        ->and($affiliationOf('org_lifecycle_terms_counsellor')->status)->toBe(OrganizationCounsellorStatusEnum::pending->value)
        ->and($affiliationOf('org_lifecycle_terms_counsellor')->pendingCompensationRequest()->exists())->toBeFalse()
        ->and($affiliationOf('org_lifecycle_active_counsellor')->status)->toBe(OrganizationCounsellorStatusEnum::active->value)
        ->and($membershipOf('org_lifecycle_member')->status)->toBe(OrganizationMemberStatusEnum::active->value)
        ->and($membershipOf('org_lifecycle_former_member')->status)->toBe(OrganizationMemberStatusEnum::ended->value)
        ->and($user('org_lifecycle_outsider')->organizationMemberships()->exists())->toBeFalse()
        ->and($user('org_lifecycle_active_counsellor')->counsellor->isVerified())->toBeTrue();
});
