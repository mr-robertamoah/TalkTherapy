<?php

use App\DTOs\OrganizationCounsellorCompensationDTO;
use App\Enums\OrganizationAdminRoleEnum;
use App\Enums\OrganizationCounsellorStatusEnum;
use App\Enums\RequestStatusEnum;
use App\Enums\RequestTypeEnum;
use App\Exceptions\OrganizationException;
use App\Models\Counsellor;
use App\Models\Organization;
use App\Models\OrganizationCounsellor;
use App\Models\OrganizationCounsellorCompensation;
use App\Models\Request;
use App\Models\User;
use App\Notifications\OrganizationCounsellorCompensationChangeAcceptedNotification;
use App\Notifications\OrganizationCounsellorCompensationChangeProposedNotification;
use App\Services\OrganizationCounsellorCompensationService;
use App\Support\RevenueShare;
use Database\Seeders\RevenueShareTermsDemoSeeder;
use Illuminate\Support\Facades\Notification;

// SCRUM-541 (P8-1): a verified provider organisation proposes a share of a counsellor's personal earnings
// (revenue_share_bps) through the existing compensation negotiation; the counsellor accepts or counters it. At most one
// organisation shares a counsellor's earnings at a time -- checked at propose, counter and accept.

/** @return array{Organization, User} a verified provider organisation (unless overridden) and its owner */
function rstOrganization(array $attributes = []): array
{
    $organization = Organization::factory()->create(['is_provider' => true, 'is_consumer' => false, 'verified_at' => now(), ...$attributes]);
    $owner = User::factory()->create(['email_verified_at' => now()]);
    $organization->admins()->attach($owner->id, ['role' => OrganizationAdminRoleEnum::owner->value]);

    return [$organization, $owner];
}

function rstCounsellor(): Counsellor
{
    return Counsellor::factory()->create(['user_id' => User::factory()->create(['email_verified_at' => now()]), 'verified_at' => now()]);
}

function rstAffiliate(Organization $organization, Counsellor $counsellor, string $status = 'PENDING'): OrganizationCounsellor
{
    return OrganizationCounsellor::factory()->create(['organization_id' => $organization->id, 'counsellor_id' => $counsellor->id, 'status' => $status]);
}

// An ACTIVE affiliation whose latest agreed terms carry this share.
function rstAgreedShare(Organization $organization, User $owner, Counsellor $counsellor, ?int $bps = 1500): OrganizationCounsellor
{
    $affiliation = rstAffiliate($organization, $counsellor, OrganizationCounsellorStatusEnum::active->value);
    $affiliation->compensations()->create(['set_by_id' => $owner->id, 'type' => 'FREE', 'revenue_share_bps' => $bps, 'effective_from' => now()->subDay()]);

    return $affiliation;
}

function rstPropose(User $owner, OrganizationCounsellor $affiliation, array $terms = [])
{
    return test()->actingAs($owner)->postJson(
        route('organization_counsellors.compensations.store', ['organizationCounsellorId' => $affiliation->id]),
        ['type' => 'FREE', ...$terms],
    );
}

function rstRespond(User $user, Request $request, string $response = 'accepted')
{
    return test()->actingAs($user)->postJson(route('requests.respond', ['requestId' => $request->id]), ['response' => $response]);
}

function rstCounter(User $user, Request $request, array $terms = [])
{
    return test()->actingAs($user)->postJson(route('requests.compensation_counter_offer', ['requestId' => $request->id]), ['type' => 'FREE', ...$terms]);
}

function rstPending(OrganizationCounsellor $affiliation): ?Request
{
    return $affiliation->pendingCompensationRequest()->first();
}

// --- proposing ---

test('a verified provider proposes a share; the proposal carries it and the counsellor is told the %', function () {
    Notification::fake();
    [$organization, $owner] = rstOrganization();
    $affiliation = rstAffiliate($organization, rstCounsellor());

    rstPropose($owner, $affiliation, ['revenueShareBps' => 1550])
        ->assertOk()
        ->assertJsonPath('proposal.proposedTerms.revenueShareBps', 1550)
        ->assertJsonPath('proposal.revenueShareAllowed', true);

    expect(rstPending($affiliation)->data['revenueShareBps'])->toBe(1550);

    Notification::assertSentTo($affiliation->counsellor, OrganizationCounsellorCompensationChangeProposedNotification::class, function ($notification, $channels, $notifiable) {
        return str_contains(implode(' ', $notification->toMail($notifiable)->introLines), '15.5%');
    });
});

test('the counsellor accepts: the new compensation row holds the share, and the proposer is told the agreed %', function () {
    Notification::fake();
    [$organization, $owner] = rstOrganization();
    $affiliation = rstAffiliate($organization, rstCounsellor());
    rstPropose($owner, $affiliation, ['revenueShareBps' => 1500])->assertOk();

    rstRespond($affiliation->counsellor->user, rstPending($affiliation))->assertCreated();

    $compensation = $affiliation->refresh()->latestCompensation;
    expect($compensation->revenue_share_bps)->toBe(1500)
        ->and($affiliation->status)->toBe(OrganizationCounsellorStatusEnum::active->value);

    Notification::assertSentTo($owner, OrganizationCounsellorCompensationChangeAcceptedNotification::class, function ($notification, $channels, $notifiable) {
        return str_contains(implode(' ', $notification->toMail($notifiable)->introLines), '15%');
    });
});

test('the counsellor counters with a different share, and the organisation accepts that', function () {
    Notification::fake();
    [$organization, $owner] = rstOrganization();
    $affiliation = rstAffiliate($organization, rstCounsellor());
    rstPropose($owner, $affiliation, ['revenueShareBps' => 2000])->assertOk();
    $proposal = rstPending($affiliation);

    rstCounter($affiliation->counsellor->user, $proposal, ['revenueShareBps' => 1000])
        ->assertOk()
        ->assertJsonPath('proposal.proposedTerms.revenueShareBps', 1000);

    $counter = rstPending($affiliation);
    expect($proposal->refresh()->status)->toBe(RequestStatusEnum::rejected->value)
        ->and($counter->data['revenueShareBps'])->toBe(1000)
        ->and($counter->to_type)->toBe(Organization::class);

    rstRespond($owner, $counter)->assertCreated();

    expect($affiliation->refresh()->latestCompensation->revenue_share_bps)->toBe(1000);
});

test('the counsellor can counter without a share, and the agreed terms then carry none', function () {
    Notification::fake();
    [$organization, $owner] = rstOrganization();
    $affiliation = rstAffiliate($organization, rstCounsellor());
    rstPropose($owner, $affiliation, ['revenueShareBps' => 2000])->assertOk();

    rstCounter($affiliation->counsellor->user, rstPending($affiliation))->assertOk();
    rstRespond($owner, rstPending($affiliation))->assertCreated();

    expect($affiliation->refresh()->latestCompensation->revenue_share_bps)->toBeNull();
});

test('a 0% share is no share: stored as null', function () {
    Notification::fake();
    [$organization, $owner] = rstOrganization();
    $affiliation = rstAffiliate($organization, rstCounsellor());

    rstPropose($owner, $affiliation, ['revenueShareBps' => 0])->assertOk()->assertJsonPath('proposal.proposedTerms.revenueShareBps', null);
    expect(rstPending($affiliation)->data['revenueShareBps'])->toBeNull();

    rstRespond($affiliation->counsellor->user, rstPending($affiliation))->assertCreated();
    expect($affiliation->refresh()->latestCompensation->revenue_share_bps)->toBeNull();
});

test('a share over 100% or below 0% is refused, through the form and the service alike', function (int $bps) {
    [$organization, $owner] = rstOrganization();
    $affiliation = rstAffiliate($organization, rstCounsellor());

    rstPropose($owner, $affiliation, ['revenueShareBps' => $bps])->assertStatus(422)->assertJsonValidationErrors('revenueShareBps');

    expect(fn () => OrganizationCounsellorCompensationService::new()->proposeCompensationChange(
        OrganizationCounsellorCompensationDTO::new()->fromArray(['user' => $owner, 'organizationCounsellor' => $affiliation, 'type' => 'FREE', 'revenueShareBps' => $bps])
    ))->toThrow(OrganizationException::class, __('organizations.revenue_share.errors.out_of_range'));

    expect(rstPending($affiliation))->toBeNull();
})->with([10001, -1]);

test('100% is allowed (the "clinic pays the salary" case)', function () {
    Notification::fake();
    [$organization, $owner] = rstOrganization();

    rstPropose($owner, rstAffiliate($organization, rstCounsellor()), ['revenueShareBps' => 10000])->assertOk();
});

test('only a verified provider may propose a share', function (array $attributes) {
    [$organization, $owner] = rstOrganization($attributes);
    $affiliation = rstAffiliate($organization, rstCounsellor());

    rstPropose($owner, $affiliation, ['revenueShareBps' => 1500])
        ->assertStatus(422)
        ->assertJsonPath('message', __('organizations.revenue_share.errors.not_allowed'));

    expect(rstPending($affiliation))->toBeNull();
})->with([
    'not a provider' => [['is_provider' => false, 'is_consumer' => true]],
    'not verified' => [['verified_at' => null]],
]);

test('a soft-deleted organisation cannot take a share', function () {
    [$organization] = rstOrganization();
    expect($organization->canTakeRevenueShare())->toBeTrue();

    $organization->delete();

    expect($organization->canTakeRevenueShare())->toBeFalse();
});

test('a counsellor cannot counter with a share to an organisation that cannot take one', function () {
    Notification::fake();
    [$organization, $owner] = rstOrganization(['is_provider' => false, 'is_consumer' => true]);
    $affiliation = rstAffiliate($organization, rstCounsellor());
    rstPropose($owner, $affiliation)->assertOk();
    $proposal = rstPending($affiliation);

    rstCounter($affiliation->counsellor->user, $proposal, ['revenueShareBps' => 500])
        ->assertStatus(422)
        ->assertJsonPath('message', __('organizations.revenue_share.errors.not_allowed'));

    expect($proposal->refresh()->status)->toBe(RequestStatusEnum::pending->value);
});

test('an organisation that stopped being a provider since proposing cannot have its share accepted', function () {
    Notification::fake();
    [$organization, $owner] = rstOrganization();
    $affiliation = rstAffiliate($organization, rstCounsellor());
    rstPropose($owner, $affiliation, ['revenueShareBps' => 1500])->assertOk();
    $organization->update(['is_provider' => false, 'is_consumer' => true]);

    rstRespond($affiliation->counsellor->user, rstPending($affiliation))->assertStatus(422);

    expect($affiliation->compensations()->exists())->toBeFalse()
        ->and(rstPending($affiliation))->not->toBeNull();
});

// --- one revenue-share agreement per counsellor ---

test('a share is refused at propose time while another organisation already shares the counsellor\'s earnings', function () {
    $counsellor = rstCounsellor();
    [$first, $firstOwner] = rstOrganization();
    rstAgreedShare($first, $firstOwner, $counsellor);
    [$second, $secondOwner] = rstOrganization();
    $affiliation = rstAffiliate($second, $counsellor, OrganizationCounsellorStatusEnum::active->value);

    rstPropose($secondOwner, $affiliation, ['revenueShareBps' => 1000])
        ->assertStatus(422)
        ->assertJsonPath('message', __('organizations.revenue_share.errors.unavailable'));

    expect(rstPending($affiliation))->toBeNull();
});

test('a share is refused at counter time while another organisation already shares the counsellor\'s earnings', function () {
    Notification::fake();
    $counsellor = rstCounsellor();
    [$first, $firstOwner] = rstOrganization();
    rstAgreedShare($first, $firstOwner, $counsellor);
    [$second, $secondOwner] = rstOrganization();
    $affiliation = rstAffiliate($second, $counsellor);
    rstPropose($secondOwner, $affiliation)->assertOk();
    $proposal = rstPending($affiliation);

    rstCounter($counsellor->user, $proposal, ['revenueShareBps' => 500])
        ->assertStatus(422)
        ->assertJsonPath('message', __('organizations.revenue_share.errors.unavailable'));

    // The organisation's own counter of the counsellor's counter is checked the same way.
    rstCounter($counsellor->user, $proposal)->assertOk();
    rstCounter($secondOwner, rstPending($affiliation), ['revenueShareBps' => 500])
        ->assertStatus(422)
        ->assertJsonPath('message', __('organizations.revenue_share.errors.unavailable'));

    expect($proposal->refresh()->status)->toBe(RequestStatusEnum::rejected->value)
        ->and(rstPending($affiliation)->data['revenueShareBps'])->toBeNull();
});

test('a share is refused at accept time when another organisation\'s share was agreed after it was proposed', function () {
    Notification::fake();
    $counsellor = rstCounsellor();
    [$first, $firstOwner] = rstOrganization();
    $affiliation = rstAffiliate($first, $counsellor);
    rstPropose($firstOwner, $affiliation, ['revenueShareBps' => 1500])->assertOk();
    $proposal = rstPending($affiliation);

    [$second, $secondOwner] = rstOrganization();
    rstAgreedShare($second, $secondOwner, $counsellor);

    rstRespond($counsellor->user, $proposal)
        ->assertStatus(422)
        ->assertJsonPath('error', __('organizations.revenue_share.errors.unavailable'));

    expect($affiliation->compensations()->exists())->toBeFalse()
        ->and($proposal->refresh()->status)->toBe(RequestStatusEnum::pending->value);
    Notification::assertNotSentTo($firstOwner, OrganizationCounsellorCompensationChangeAcceptedNotification::class);

    // Declining is never blocked.
    rstRespond($counsellor->user, $proposal, 'rejected')->assertCreated();
});

test('another organisation\'s share proposal still pending blocks a second one', function () {
    Notification::fake();
    $counsellor = rstCounsellor();
    [$first, $firstOwner] = rstOrganization();
    rstPropose($firstOwner, rstAffiliate($first, $counsellor), ['revenueShareBps' => 1500])->assertOk();
    [$second, $secondOwner] = rstOrganization();
    $affiliation = rstAffiliate($second, $counsellor);

    rstPropose($secondOwner, $affiliation, ['revenueShareBps' => 1000])
        ->assertStatus(422)
        ->assertJsonPath('message', __('organizations.revenue_share.errors.unavailable'));

    // Terms without a share are unaffected.
    rstPropose($secondOwner, $affiliation)->assertOk();
});

test('a pending proposal from another organisation without a share does not block', function () {
    Notification::fake();
    $counsellor = rstCounsellor();
    [$first, $firstOwner] = rstOrganization();
    rstPropose($firstOwner, rstAffiliate($first, $counsellor))->assertOk();
    [$second, $secondOwner] = rstOrganization();

    rstPropose($secondOwner, rstAffiliate($second, $counsellor), ['revenueShareBps' => 1000])->assertOk();
});

test('renegotiating the share with the same organisation is allowed', function () {
    Notification::fake();
    $counsellor = rstCounsellor();
    [$organization, $owner] = rstOrganization();
    $affiliation = rstAgreedShare($organization, $owner, $counsellor, 1500);

    rstPropose($owner, $affiliation, ['revenueShareBps' => 2000])->assertOk();
    rstRespond($counsellor->user, rstPending($affiliation))->assertCreated();

    expect($affiliation->refresh()->latestCompensation->revenue_share_bps)->toBe(2000)
        ->and($affiliation->compensations()->count())->toBe(2);
});

test('an ended affiliation, or one whose latest terms dropped the share, does not count as sharing', function (string $state) {
    Notification::fake();
    $counsellor = rstCounsellor();
    [$first, $firstOwner] = rstOrganization();
    $old = rstAgreedShare($first, $firstOwner, $counsellor);

    match ($state) {
        'ended' => $old->end($firstOwner, null),
        'share dropped' => $old->compensations()->create(['set_by_id' => $firstOwner->id, 'type' => 'FREE', 'revenue_share_bps' => null, 'effective_from' => now()]),
        'organisation deleted' => $first->delete(),
    };

    [$second, $secondOwner] = rstOrganization();

    rstPropose($secondOwner, rstAffiliate($second, $counsellor), ['revenueShareBps' => 1000])->assertOk();
})->with(['ended', 'share dropped', 'organisation deleted']);

test('proposing without a share still works for any organisation, even while the counsellor shares with another', function (array $attributes) {
    Notification::fake();
    $counsellor = rstCounsellor();
    [$first, $firstOwner] = rstOrganization();
    rstAgreedShare($first, $firstOwner, $counsellor);
    [$second, $secondOwner] = rstOrganization($attributes);
    $affiliation = rstAffiliate($second, $counsellor);

    rstPropose($secondOwner, $affiliation, ['type' => 'FIXED', 'amount' => 1500, 'currency' => 'USD'])->assertOk();
    rstRespond($counsellor->user, rstPending($affiliation))->assertCreated();

    expect($affiliation->refresh()->latestCompensation->amount)->toBe(150000) // SCRUM-607: typed as USD 1,500, saved in cents
        ->and($affiliation->latestCompensation->revenue_share_bps)->toBeNull();
})->with([
    'verified provider' => [[]],
    'not verified' => [['verified_at' => null]],
]);

test('a counter with a share is refused while another organisation\'s share proposal is pending', function () {
    Notification::fake();
    $counsellor = rstCounsellor();
    [$first, $firstOwner] = rstOrganization();
    rstPropose($firstOwner, rstAffiliate($first, $counsellor), ['revenueShareBps' => 1500])->assertOk();
    [$second, $secondOwner] = rstOrganization();
    $affiliation = rstAffiliate($second, $counsellor);
    rstPropose($secondOwner, $affiliation)->assertOk();
    $proposal = rstPending($affiliation);

    rstCounter($counsellor->user, $proposal, ['revenueShareBps' => 500])
        ->assertStatus(422)
        ->assertJsonPath('message', __('organizations.revenue_share.errors.unavailable'));

    expect($proposal->refresh()->status)->toBe(RequestStatusEnum::pending->value);
});

test('an organisation\'s own counter with a share is refused when it cannot take one', function () {
    Notification::fake();
    [$organization, $owner] = rstOrganization(['is_provider' => false, 'is_consumer' => true]);
    $affiliation = rstAffiliate($organization, rstCounsellor());
    rstPropose($owner, $affiliation)->assertOk();
    rstCounter($affiliation->counsellor->user, rstPending($affiliation))->assertOk();
    $counter = rstPending($affiliation);

    rstCounter($owner, $counter, ['revenueShareBps' => 500])
        ->assertStatus(422)
        ->assertJsonPath('message', __('organizations.revenue_share.errors.not_allowed'));

    expect($counter->refresh()->status)->toBe(RequestStatusEnum::pending->value);
});

test('accepting is refused when two organisations\' share proposals are both pending', function () {
    Notification::fake();
    $counsellor = rstCounsellor();
    $requests = [];
    foreach ([1500, 2000] as $bps) {
        [$organization, $owner] = rstOrganization();
        $affiliation = rstAffiliate($organization, $counsellor);
        // Seeded directly: the propose path would refuse the second one.
        $request = new Request([
            'type' => RequestTypeEnum::organizationCounsellorCompensationChange->value,
            'status' => RequestStatusEnum::pending->value,
            'round' => 1,
            'expires_at' => now()->addDays(7),
            'data' => ['type' => 'FREE', 'revenueShareBps' => $bps, 'proposedById' => $owner->id],
        ]);
        $request->from()->associate($organization);
        $request->to()->associate($counsellor);
        $request->for()->associate($affiliation);
        $request->save();
        $requests[] = [$request, $affiliation];
    }

    [$request, $affiliation] = $requests[0];
    rstRespond($counsellor->user, $request)
        ->assertStatus(422)
        ->assertJsonPath('error', __('organizations.revenue_share.errors.unavailable'));

    expect($affiliation->compensations()->exists())->toBeFalse()
        ->and($request->refresh()->status)->toBe(RequestStatusEnum::pending->value);
});

test('a share must be a whole number of basis points on both endpoints -- no fractions, strings of them, or booleans', function (mixed $value) {
    Notification::fake();
    [$organization, $owner] = rstOrganization();
    $affiliation = rstAffiliate($organization, rstCounsellor());

    rstPropose($owner, $affiliation, ['revenueShareBps' => $value])->assertStatus(422)->assertJsonValidationErrors('revenueShareBps');
    expect(rstPending($affiliation))->toBeNull();

    rstPropose($owner, $affiliation)->assertOk();
    $proposal = rstPending($affiliation);
    rstCounter($affiliation->counsellor->user, $proposal, ['revenueShareBps' => $value])->assertStatus(422)->assertJsonValidationErrors('revenueShareBps');
    expect($proposal->refresh()->status)->toBe(RequestStatusEnum::pending->value);
})->with([
    'a fraction' => [12.5],
    'a fraction as text' => ['12.5'],
    'true' => [true],
    'false' => [false],
]);

test('a re-affiliated organisation\'s old share does not block the organisation the counsellor now shares with', function () {
    Notification::fake();
    $counsellor = rstCounsellor();
    [$first, $firstOwner] = rstOrganization();
    $old = rstAgreedShare($first, $firstOwner, $counsellor, 1500);
    $old->end($firstOwner, null);

    [$second, $secondOwner] = rstOrganization();
    $current = rstAffiliate($second, $counsellor);
    rstPropose($secondOwner, $current, ['revenueShareBps' => 1000])->assertOk();
    rstRespond($counsellor->user, rstPending($current))->assertCreated();

    // The first organisation invites them again: the same row, PENDING, still carrying its old 15% rows.
    $old->refresh()->reaffiliate('INVITED');
    expect($old->latestCompensation->revenue_share_bps)->toBe(1500);

    // The second can still renegotiate, keeping a share.
    rstPropose($secondOwner, $current, ['revenueShareBps' => 1200])->assertOk();
    rstRespond($counsellor->user, rstPending($current))->assertCreated();
    expect($current->refresh()->latestCompensation->revenue_share_bps)->toBe(1200);

    // And the first can't propose a new share while the second's stands.
    rstPropose($firstOwner, $old, ['revenueShareBps' => 500])
        ->assertStatus(422)
        ->assertJsonPath('message', __('organizations.revenue_share.errors.unavailable'));
});

// --- who sees it ---

test('the counsellor sees the agreed share on their organisations page', function () {
    $counsellor = rstCounsellor();
    [$organization, $owner] = rstOrganization();
    rstAgreedShare($organization, $owner, $counsellor, 1250);

    $this->actingAs($counsellor->user)
        ->getJson(route('organizations.mine.counsellor_affiliations'))
        ->assertOk()
        ->assertJsonPath('data.0.compensation.revenueShareBps', 1250);

    $this->get(route('organizations.mine.dashboard'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('affiliations.data.0.compensation.revenueShareBps', 1250));
});

test('the organisation\'s own admins see it; another organisation\'s admin does not', function () {
    $counsellor = rstCounsellor();
    [$organization, $owner] = rstOrganization();
    $affiliation = rstAgreedShare($organization, $owner, $counsellor, 1250);
    [$other, $otherOwner] = rstOrganization();
    rstAffiliate($other, $counsellor, OrganizationCounsellorStatusEnum::active->value)
        ->compensations()->create(['set_by_id' => $otherOwner->id, 'type' => 'FREE', 'effective_from' => now()]);

    $this->actingAs($owner)
        ->getJson(route('organization_counsellors.compensations.index', ['organizationCounsellorId' => $affiliation->id]))
        ->assertOk()
        ->assertJsonPath('0.revenueShareBps', 1250);
    $this->get(route('organizations.dashboard', ['organizationId' => $organization->id]))
        ->assertInertia(fn ($page) => $page->where('counsellors.data.0.compensation.revenueShareBps', 1250)->where('organization.canTakeRevenueShare', true));

    $this->actingAs($otherOwner)
        ->getJson(route('organization_counsellors.compensations.index', ['organizationCounsellorId' => $affiliation->id]))
        ->assertStatus(403);
    $this->actingAs($otherOwner)
        ->getJson(route('organization_counsellors.compensations.negotiation_state', ['organizationCounsellorId' => $affiliation->id]))
        ->assertStatus(403);
    $this->actingAs($otherOwner)
        ->getJson(route('organizations.counsellors.index', ['organizationId' => $organization->id]))
        ->assertForbidden();
    // Their own list shows only their own terms -- no share.
    $this->get(route('organizations.dashboard', ['organizationId' => $other->id]))
        ->assertInertia(fn ($page) => $page->has('counsellors.data', 1)->where('counsellors.data.0.compensation.revenueShareBps', null));
});

test('the negotiation state and both request queues show the proposed share', function () {
    Notification::fake();
    [$organization, $owner] = rstOrganization();
    $affiliation = rstAffiliate($organization, rstCounsellor());
    rstPropose($owner, $affiliation, ['revenueShareBps' => 1500])->assertOk();

    $this->actingAs($affiliation->counsellor->user)
        ->getJson(route('organization_counsellors.compensations.negotiation_state', ['organizationCounsellorId' => $affiliation->id]))
        ->assertOk()
        ->assertJsonPath('proposedTerms.revenueShareBps', 1500);
    $this->getJson(route('organizations.mine.requests'))
        ->assertOk()
        ->assertJsonPath('data.0.proposedTerms.revenueShareBps', 1500)
        ->assertJsonPath('data.0.revenueShareAllowed', true);

    $this->actingAs($owner)
        ->getJson(route('organizations.requests.index', ['organizationId' => $organization->id]))
        ->assertOk()
        ->assertJsonPath('data.0.proposedTerms.revenueShareBps', 1500)
        ->assertJsonPath('data.0.revenueShareAllowed', true)
        ->assertJsonMissingPath('data.0.proposedTerms.proposedById');
});

test('an organisation that cannot take a share is told so on its dashboard and in its negotiations', function () {
    Notification::fake();
    [$organization, $owner] = rstOrganization(['verified_at' => null]);
    $affiliation = rstAffiliate($organization, rstCounsellor());

    $this->actingAs($owner)
        ->get(route('organizations.dashboard', ['organizationId' => $organization->id]))
        ->assertInertia(fn ($page) => $page->where('organization.canTakeRevenueShare', false));

    rstPropose($owner, $affiliation)->assertOk()->assertJsonPath('proposal.revenueShareAllowed', false);
});

test('a share as people see it: at most two decimals, no trailing zeros', function () {
    expect(RevenueShare::percent(1500))->toBe('15')
        ->and(RevenueShare::percent(1250))->toBe('12.5')
        ->and(RevenueShare::percent(25))->toBe('0.25')
        ->and(RevenueShare::percent(10000))->toBe('100');
});

test('the compensation row stores the share as an integer', function () {
    [$organization, $owner] = rstOrganization();
    $affiliation = rstAgreedShare($organization, $owner, rstCounsellor(), 3333);

    expect(OrganizationCounsellorCompensation::query()->where('organization_counsellor_id', $affiliation->id)->sole()->revenue_share_bps)->toBe(3333);
});

// --- demo data ---

test('the demo seeder makes the revenue-share states the feature doc names, and runs again without duplicates', function () {
    $this->seed(RevenueShareTermsDemoSeeder::class);
    $this->seed(RevenueShareTermsDemoSeeder::class);

    $clinic = Organization::query()->where('name', RevenueShareTermsDemoSeeder::CLINIC)->sole();
    $second = Organization::query()->where('name', RevenueShareTermsDemoSeeder::SECOND_CLINIC)->sole();
    $unverified = Organization::query()->where('name', RevenueShareTermsDemoSeeder::UNVERIFIED_CLINIC)->sole();
    $counsellor = fn (string $username) => User::query()->where('username', $username)->sole()->counsellor;
    $affiliation = fn (Organization $organization, string $username) => OrganizationCounsellor::query()
        ->where('organization_id', $organization->id)->where('counsellor_id', $counsellor($username)->id)->sole();

    expect($clinic->canTakeRevenueShare())->toBeTrue()
        ->and($second->canTakeRevenueShare())->toBeTrue()
        ->and($unverified->canTakeRevenueShare())->toBeFalse()
        ->and($affiliation($clinic, 'revshare_demo_agreed_counsellor')->latestCompensation->revenue_share_bps)->toBe(1500)
        ->and($affiliation($second, 'revshare_demo_agreed_counsellor')->latestCompensation->revenue_share_bps)->toBeNull()
        ->and($affiliation($clinic, 'revshare_demo_pending_counsellor')->pendingCompensationRequest()->sole()->data['revenueShareBps'])->toBe(1250)
        ->and($affiliation($clinic, 'revshare_demo_new_counsellor')->status)->toBe(OrganizationCounsellorStatusEnum::pending->value)
        ->and(Request::query()->where('type', RequestTypeEnum::organizationCounsellorCompensationChange->value)->count())->toBe(1);

    // The second clinic is refused a share for the counsellor who already shares with the first.
    $this->actingAs(User::query()->where('username', 'revshare_demo_other_owner')->sole());
    rstPropose(auth()->user(), $affiliation($second, 'revshare_demo_agreed_counsellor'), ['revenueShareBps' => 1000])
        ->assertStatus(422)
        ->assertJsonPath('message', __('organizations.revenue_share.errors.unavailable'));
});
