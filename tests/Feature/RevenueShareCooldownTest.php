<?php

use App\Actions\Organization\ExpireStaleCompensationRequestsAction;
use App\Enums\OrganizationAdminRoleEnum;
use App\Enums\OrganizationCounsellorStatusEnum;
use App\Enums\RequestStatusEnum;
use App\Models\Counsellor;
use App\Models\Organization;
use App\Models\OrganizationCounsellor;
use App\Models\Request;
use App\Models\User;
use Illuminate\Support\Facades\Notification;

// SCRUM-551: a counsellor has at most one revenue-share deal at a time, and a pending share offer holds that slot -- so
// once the counsellor turns down (rejects) a share an organisation offered them, that organisation can't offer them a
// share again for config('organization.revenue_share_rejection_cooldown_days') (14). Other organisations can, terms
// without a share are unaffected, and only the counsellor's own "no" starts it.

/** @return array{Organization, User} a verified provider organisation and its owner */
function rscdOrganization(): array
{
    $organization = Organization::factory()->create(['is_provider' => true, 'is_consumer' => false, 'verified_at' => now()]);
    $owner = User::factory()->create(['email_verified_at' => now()]);
    $organization->admins()->attach($owner->id, ['role' => OrganizationAdminRoleEnum::owner->value]);

    return [$organization, $owner];
}

function rscdCounsellor(): Counsellor
{
    return Counsellor::factory()->create(['user_id' => User::factory()->create(['email_verified_at' => now()]), 'verified_at' => now()]);
}

function rscdAffiliate(Organization $organization, Counsellor $counsellor): OrganizationCounsellor
{
    return OrganizationCounsellor::factory()->create([
        'organization_id' => $organization->id, 'counsellor_id' => $counsellor->id, 'status' => OrganizationCounsellorStatusEnum::active->value,
    ]);
}

function rscdPropose(User $owner, OrganizationCounsellor $affiliation, array $terms = [])
{
    return test()->actingAs($owner)->postJson(
        route('organization_counsellors.compensations.store', ['organizationCounsellorId' => $affiliation->id]),
        ['type' => 'FREE', ...$terms],
    );
}

function rscdRespond(User $user, Request $request, string $response)
{
    return test()->actingAs($user)->postJson(route('requests.respond', ['requestId' => $request->id]), ['response' => $response]);
}

function rscdCounter(User $user, Request $request, array $terms = [])
{
    return test()->actingAs($user)->postJson(route('requests.compensation_counter_offer', ['requestId' => $request->id]), ['type' => 'FREE', ...$terms]);
}

function rscdPending(OrganizationCounsellor $affiliation): ?Request
{
    return $affiliation->pendingCompensationRequest()->first();
}

// The organisation offers a share and the counsellor turns it down.
function rscdProposeAndReject(User $owner, OrganizationCounsellor $affiliation, int $bps = 1500): Request
{
    rscdPropose($owner, $affiliation, ['revenueShareBps' => $bps])->assertOk();
    $proposal = rscdPending($affiliation);
    rscdRespond($affiliation->counsellor->user, $proposal, 'rejected')->assertCreated();

    return $proposal->refresh();
}

function rscdIsCoolingOff($response): bool
{
    return $response->status() === 422
        && str_starts_with((string) ($response->json('message') ?? $response->json('error')), 'This counsellor recently turned down a revenue share from your organisation.');
}

beforeEach(fn () => Notification::fake());

test('after the counsellor turns a share down, the same organisation can\'t offer one again for 14 days -- then it can', function () {
    [$organization, $owner] = rscdOrganization();
    $affiliation = rscdAffiliate($organization, rscdCounsellor());
    $rejected = rscdProposeAndReject($owner, $affiliation);

    expect($rejected->status)->toBe(RequestStatusEnum::rejected->value);

    $response = rscdPropose($owner, $affiliation, ['revenueShareBps' => 1000]);
    expect(rscdIsCoolingOff($response))->toBeTrue()
        ->and($response->json('message'))->toContain($rejected->responded_at->copy()->addDays(14)->translatedFormat('j F Y'));

    $this->travel(13)->days();
    expect(rscdIsCoolingOff(rscdPropose($owner, $affiliation, ['revenueShareBps' => 1000])))->toBeTrue()
        ->and(rscdPending($affiliation))->toBeNull();

    $this->travel(1)->days();
    $this->travel(1)->minutes();
    rscdPropose($owner, $affiliation, ['revenueShareBps' => 1000])->assertOk();
    expect(rscdPending($affiliation)->data['revenueShareBps'])->toBe(1000);
});

test('terms without a share can be offered during the cooldown', function () {
    [$organization, $owner] = rscdOrganization();
    $affiliation = rscdAffiliate($organization, rscdCounsellor());
    rscdProposeAndReject($owner, $affiliation);

    rscdPropose($owner, $affiliation)->assertOk();
    rscdPropose($owner, $affiliation, ['revenueShareBps' => 0])->assertStatus(422); // one pending at a time, as before
});

test('the counsellor is free at once: another organisation can offer a share during the cooldown, and it can be agreed', function () {
    $counsellor = rscdCounsellor();
    [$first, $firstOwner] = rscdOrganization();
    rscdProposeAndReject($firstOwner, rscdAffiliate($first, $counsellor));

    [$second, $secondOwner] = rscdOrganization();
    $affiliation = rscdAffiliate($second, $counsellor);
    rscdPropose($secondOwner, $affiliation, ['revenueShareBps' => 1200])->assertOk();
    rscdRespond($counsellor->user, rscdPending($affiliation), 'accepted')->assertCreated();

    expect($affiliation->refresh()->latestCompensation->revenue_share_bps)->toBe(1200);
});

test('the cooled-off organisation is told about its own offer only, never about another organisation\'s deal', function () {
    $counsellor = rscdCounsellor();
    [$first, $firstOwner] = rscdOrganization();
    $affiliation = rscdAffiliate($first, $counsellor);
    rscdProposeAndReject($firstOwner, $affiliation);

    // Another organisation now shares the counsellor's earnings: the first one still hears only about its cooldown...
    [$second, $secondOwner] = rscdOrganization();
    $other = rscdAffiliate($second, $counsellor);
    rscdPropose($secondOwner, $other, ['revenueShareBps' => 1200])->assertOk();
    rscdRespond($counsellor->user, rscdPending($other), 'accepted')->assertCreated();

    $response = rscdPropose($firstOwner, $affiliation, ['revenueShareBps' => 1000]);
    expect(rscdIsCoolingOff($response))->toBeTrue()
        ->and($response->json('message'))->not->toContain($second->name);

    // ...and after it, the usual one-share refusal, worded as ever.
    $this->travel(15)->days();
    rscdPropose($firstOwner, $affiliation, ['revenueShareBps' => 1000])
        ->assertStatus(422)->assertJsonPath('message', __('organizations.revenue_share.errors.unavailable'));
});

test('the organisation can\'t counter with a share during the cooldown; the counsellor\'s own counter with one is fine', function () {
    [$organization, $owner] = rscdOrganization();
    $affiliation = rscdAffiliate($organization, rscdCounsellor());
    $counsellorUser = $affiliation->counsellor->user;
    rscdProposeAndReject($owner, $affiliation);

    // A fresh negotiation without a share; the counsellor counters (no share), and the organisation counters back.
    rscdPropose($owner, $affiliation)->assertOk();
    rscdCounter($counsellorUser, rscdPending($affiliation))->assertOk();
    $counsellorsCounter = rscdPending($affiliation);

    expect(rscdIsCoolingOff(rscdCounter($owner, $counsellorsCounter, ['revenueShareBps' => 1000])))->toBeTrue()
        ->and($counsellorsCounter->refresh()->status)->toBe(RequestStatusEnum::pending->value);

    // Without a share, the organisation's counter goes through; the counsellor may then offer a share themselves.
    rscdCounter($owner, $counsellorsCounter)->assertOk();
    rscdCounter($counsellorUser, rscdPending($affiliation), ['revenueShareBps' => 800])->assertOk();
    rscdRespond($owner, rscdPending($affiliation), 'accepted')->assertCreated();

    expect($affiliation->refresh()->latestCompensation->revenue_share_bps)->toBe(800);
});

test('a counter-offer is not a "no": the organisation\'s share stays open to it', function () {
    [$organization, $owner] = rscdOrganization();
    $affiliation = rscdAffiliate($organization, rscdCounsellor());
    rscdPropose($owner, $affiliation, ['revenueShareBps' => 2000])->assertOk();
    $proposal = rscdPending($affiliation);

    // The counsellor counters without a share -- the proposal it replaces is REJECTED, but no one answered it.
    rscdCounter($affiliation->counsellor->user, $proposal)->assertOk();
    expect($proposal->refresh())->status->toBe(RequestStatusEnum::rejected->value)->responded_by_id->toBeNull();

    rscdCounter($owner, rscdPending($affiliation), ['revenueShareBps' => 1500])->assertOk();
    expect(rscdPending($affiliation)->data['revenueShareBps'])->toBe(1500);
});

test('an offer that expired unanswered starts no cooldown', function () {
    [$organization, $owner] = rscdOrganization();
    $affiliation = rscdAffiliate($organization, rscdCounsellor());
    rscdPropose($owner, $affiliation, ['revenueShareBps' => 1500])->assertOk();
    $proposal = rscdPending($affiliation);

    $this->travel(8)->days();
    ExpireStaleCompensationRequestsAction::new()->execute();
    expect($proposal->refresh()->status)->toBe(RequestStatusEnum::rejected->value);

    rscdPropose($owner, $affiliation, ['revenueShareBps' => 1500])->assertOk();
});

test('the organisation turning down the counsellor\'s share starts no cooldown for it', function () {
    [$organization, $owner] = rscdOrganization();
    $affiliation = rscdAffiliate($organization, rscdCounsellor());
    rscdPropose($owner, $affiliation)->assertOk();
    rscdCounter($affiliation->counsellor->user, rscdPending($affiliation), ['revenueShareBps' => 500])->assertOk();
    rscdRespond($owner, rscdPending($affiliation), 'rejected')->assertCreated();

    rscdPropose($owner, $affiliation, ['revenueShareBps' => 1500])->assertOk();
});

test('turning down terms without a share starts no cooldown', function () {
    [$organization, $owner] = rscdOrganization();
    $affiliation = rscdAffiliate($organization, rscdCounsellor());
    rscdPropose($owner, $affiliation)->assertOk();
    rscdRespond($affiliation->counsellor->user, rscdPending($affiliation), 'rejected')->assertCreated();

    rscdPropose($owner, $affiliation, ['revenueShareBps' => 1500])->assertOk();
});

test('the cooldown follows its config, and 0 turns it off', function () {
    [$organization, $owner] = rscdOrganization();
    $affiliation = rscdAffiliate($organization, rscdCounsellor());
    rscdProposeAndReject($owner, $affiliation);

    config(['organization.revenue_share_rejection_cooldown_days' => 3]);
    $this->travel(2)->days();
    expect(rscdIsCoolingOff(rscdPropose($owner, $affiliation, ['revenueShareBps' => 1000])))->toBeTrue();

    config(['organization.revenue_share_rejection_cooldown_days' => 0]);
    rscdPropose($owner, $affiliation, ['revenueShareBps' => 1000])->assertOk();
});

test('the organisation can\'t get round the cooldown by countering its own pending offer', function () {
    [$organization, $owner] = rscdOrganization();
    $affiliation = rscdAffiliate($organization, rscdCounsellor());
    rscdProposeAndReject($owner, $affiliation);

    // A fresh offer without a share is allowed; countering it itself with a share is not.
    rscdPropose($owner, $affiliation)->assertOk();
    $own = rscdPending($affiliation);

    rscdCounter($owner, $own, ['revenueShareBps' => 1000])->assertStatus(422);

    expect($own->refresh()->status)->toBe(RequestStatusEnum::pending->value)
        ->and($own->data['revenueShareBps'])->toBeNull();
});
