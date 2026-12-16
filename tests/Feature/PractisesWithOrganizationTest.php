<?php

use App\Actions\Organization\GetCounsellorPractisesWithAction;
use App\Enums\CounsellorGroupTherapyStateEnum;
use App\Enums\OrganizationCounsellorCompensationTypeEnum;
use App\Enums\OrganizationCounsellorStatusEnum;
use App\Enums\TherapyPaymentTypeEnum;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\Organization;
use App\Models\OrganizationCounsellor;
use App\Models\OrganizationCounsellorCompensation;
use App\Models\Report;
use App\Models\Suspension;
use App\Models\Therapy;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Inertia\Testing\AssertableInertia;

// SCRUM-547 (P8-7): clients are told "Practises with {organisation}" -- on the counsellor's public profile and in a paid
// therapy's payment section -- while a revenue-share agreement is active, exactly as the split would apply at checkout
// now (ResolveCounsellorRevenueShareTermsAction, flag on). The organisation's display name only: no share, amount,
// percentage or compensation type in any prop. Helpers are file-local and pwo_-prefixed (the suite runs --parallel).

beforeEach(function () {
    config(['payments.organization_revenue_share.enabled' => true]);
});

function pwo_counsellor(string $name = 'Dr. Pwo Counsellor'): Counsellor
{
    return Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id, 'name' => $name]);
}

function pwo_provider(array $attributes = []): Organization
{
    return Organization::factory()->create([
        'name' => 'Pwo Care Clinic', 'legal_name' => 'Pwo Care Clinic Holdings Ltd', 'registration_number' => 'REG-PWO-001',
        'is_provider' => true, 'is_consumer' => false, 'verified_at' => now()->subMonth(),
        ...$attributes,
    ]);
}

function pwo_terms(Counsellor $counsellor, Organization $organization, ?int $bps = 2000, string $status = 'ACTIVE'): OrganizationCounsellorCompensation
{
    $affiliation = OrganizationCounsellor::query()->firstOrCreate(
        ['organization_id' => $organization->id, 'counsellor_id' => $counsellor->id],
        ['status' => $status, 'source' => 'INVITED'],
    );

    return OrganizationCounsellorCompensation::factory()->create([
        'organization_counsellor_id' => $affiliation->id,
        'type' => OrganizationCounsellorCompensationTypeEnum::free->value,
        'revenue_share_bps' => $bps,
        'effective_from' => now()->subWeek(),
    ]);
}

function pwo_props($test, string $url, ?User $viewer = null): array
{
    $test = $viewer ? $test->actingAs($viewer) : $test;
    $props = null;

    $test->get($url)->assertOk()->assertInertia(function (AssertableInertia $page) use (&$props) {
        $props = $page->toArray()['props'];
    });

    return json_decode(json_encode($props), true);
}

function pwo_profile($test, Counsellor $counsellor, ?User $viewer = null): array
{
    return pwo_props($test, route('counsellor.show', ['counsellorId' => $counsellor->id]), $viewer);
}

// A paid therapy the client started with $counsellor; returns [therapy, client].
function pwo_therapy(Counsellor $counsellor, string $paymentType = 'PAID'): array
{
    $client = User::factory()->adult()->create();
    $therapy = Therapy::factory()->create([
        'addedby_type' => User::class, 'addedby_id' => $client->id, 'counsellor_id' => $counsellor->id,
        'payment_type' => $paymentType, 'anonymous' => false, 'public' => false,
        'payment_data' => ['per' => 'PER_THERAPY', 'amount' => 100, 'currency' => 'GHS'],
    ]);

    return [$therapy, $client];
}

// Recursively, every key in $props -- to prove no terms field is ever sent.
function pwo_keys(array $props): array
{
    $keys = [];
    foreach ($props as $key => $value) {
        $keys[] = (string) $key;
        if (is_array($value)) {
            $keys = [...$keys, ...pwo_keys($value)];
        }
    }

    return $keys;
}

function pwo_expect_no_terms(array $props): void
{
    $keys = array_map('strtolower', pwo_keys($props));
    foreach (['bps', 'share', 'percent', 'compensation', 'amount'] as $fragment) {
        $leaks = array_filter($keys, fn (string $key) => str_contains($key, $fragment) && ! in_array($key, ['amount', 'inpersonamount', 'shareequally', 'shareable'], true));
        expect($leaks)->toBe([], "a prop key containing \"{$fragment}\"");
    }

    $json = json_encode($props);
    expect($json)->not->toContain('Pwo Care Clinic Holdings Ltd')
        ->and($json)->not->toContain('REG-PWO-001')
        ->and($json)->not->toContain('20%');
}

test('the public profile says which organisation the counsellor practises with, to anyone, signed out too', function () {
    $counsellor = pwo_counsellor();
    pwo_terms($counsellor, pwo_provider());

    $signedOut = pwo_profile($this, $counsellor);
    expect($signedOut['practisesWithOrganization'])->toBe('Pwo Care Clinic');
    pwo_expect_no_terms($signedOut);

    expect(pwo_profile($this, $counsellor, User::factory()->adult()->create())['practisesWithOrganization'])->toBe('Pwo Care Clinic');
});

test('the therapy payment section names the counsellor\'s organisation and nothing about the terms', function () {
    $counsellor = pwo_counsellor();
    pwo_terms($counsellor, pwo_provider());
    [$therapy, $client] = pwo_therapy($counsellor);

    $props = pwo_props($this, route('therapies.get', ['therapyId' => $therapy->id]), $client);

    expect($props['practisesWith'])->toBe([['counsellorName' => 'Dr. Pwo Counsellor', 'organizationName' => 'Pwo Care Clinic']]);
    expect(array_keys($props['practisesWith'][0]))->toBe(['counsellorName', 'organizationName']);
    pwo_expect_no_terms($props);
});

test('a free therapy has nothing to pay, so nothing is said', function () {
    $counsellor = pwo_counsellor();
    pwo_terms($counsellor, pwo_provider());
    [$therapy, $client] = pwo_therapy($counsellor, TherapyPaymentTypeEnum::free->value);

    expect(pwo_props($this, route('therapies.get', ['therapyId' => $therapy->id]), $client)['practisesWith'])->toBe([]);
});

// A paid group started by a client, with $counsellors as [Counsellor, pivot state]; returns [group, client].
function pwo_group(array $counsellors, bool $public = true): array
{
    $client = User::factory()->adult()->create();
    $group = GroupTherapy::factory()->create([
        'addedby_type' => User::class, 'addedby_id' => $client->id, 'anonymous' => false, 'public' => $public,
        'allow_anyone' => false, 'payment_type' => TherapyPaymentTypeEnum::paid->value,
        'payment_data' => ['per' => 'PER_THERAPY', 'amount' => 100, 'currency' => 'GHS', 'shareEqually' => true],
    ]);
    foreach ($counsellors as [$counsellor, $state]) {
        $group->counsellors()->attach($counsellor->id, ['state' => $state, 'role' => 'NORMAL']);
    }

    return [$group, $client];
}

test('a group\'s payment section names each active counsellor that shares with an organisation', function () {
    $sharing = pwo_counsellor('Dr. Pwo Sharing');
    $notSharing = pwo_counsellor('Dr. Pwo Not Sharing');
    $inactive = pwo_counsellor('Dr. Pwo Inactive');
    pwo_terms($sharing, pwo_provider());
    pwo_terms($inactive, pwo_provider(['name' => 'Pwo Other Clinic']));

    [$group, $client] = pwo_group([
        [$sharing, CounsellorGroupTherapyStateEnum::active->value],
        [$notSharing, CounsellorGroupTherapyStateEnum::active->value],
        [$inactive, CounsellorGroupTherapyStateEnum::inactive->value],
    ]);

    $props = pwo_props($this, route('group.therapies.get', ['groupTherapyId' => $group->id]), $client);

    expect($props['practisesWith'])->toBe([['counsellorName' => 'Dr. Pwo Sharing', 'organizationName' => 'Pwo Care Clinic']]);
    pwo_expect_no_terms($props);
});

test('a group\'s preview (a former member of a private group) says nothing', function () {
    $sharing = pwo_counsellor('Dr. Pwo Sharing');
    pwo_terms($sharing, pwo_provider());
    [$group] = pwo_group([[$sharing, CounsellorGroupTherapyStateEnum::active->value]], public: false);

    $former = User::factory()->adult()->create();
    $group->allMemberships()->attach($former->id, ['anonymous' => false, 'was_minor_at_join' => false, 'left_at' => now()->subDay()]);

    $props = pwo_props($this, route('group.therapies.get', ['groupTherapyId' => $group->id]), $former);

    expect($props['preview'])->toBe('former_member')
        ->and($props['practisesWith'])->toBe([]);
    pwo_expect_no_terms($props);
});

test('an unverified or suspended counsellor\'s profile says nothing, but their therapy\'s payment section still does', function (Closure $setUp) {
    $counsellor = pwo_counsellor();
    pwo_terms($counsellor, pwo_provider());
    [$therapy, $client] = pwo_therapy($counsellor);
    $setUp($counsellor);

    expect(pwo_profile($this, $counsellor)['practisesWithOrganization'])->toBeNull()
        ->and(pwo_props($this, route('therapies.get', ['therapyId' => $therapy->id]), $client)['practisesWith'])
        ->toBe([['counsellorName' => 'Dr. Pwo Counsellor', 'organizationName' => 'Pwo Care Clinic']]);
})->with([
    'unverified' => [fn (Counsellor $counsellor) => $counsellor->forceFill(['verified_at' => null, 'verification_expires_at' => null])->save()],
    'suspended' => [function (Counsellor $counsellor) {
        $report = new Report(['description' => 'x', 'data' => []]);
        $report->addedby()->associate(User::factory()->create());
        $report->save();
        Suspension::create(['user_id' => $counsellor->user_id, 'report_id' => $report->id, 'scope' => 'counsellor', 'starts_at' => now(), 'public_reason' => 'For the test.']);
    }],
]);

test('nothing is said with the revenue share switched off', function () {
    config(['payments.organization_revenue_share.enabled' => false]);
    $counsellor = pwo_counsellor();
    pwo_terms($counsellor, pwo_provider());
    [$therapy, $client] = pwo_therapy($counsellor);

    expect(pwo_profile($this, $counsellor)['practisesWithOrganization'])->toBeNull()
        ->and(pwo_props($this, route('therapies.get', ['therapyId' => $therapy->id]), $client)['practisesWith'])->toBe([]);
});

test('nothing is said when the agreement isn\'t active', function (Closure $setUp) {
    $counsellor = pwo_counsellor();
    $setUp($counsellor);
    [$therapy, $client] = pwo_therapy($counsellor);

    expect(GetCounsellorPractisesWithAction::new()->execute($counsellor))->toBeNull()
        ->and(pwo_profile($this, $counsellor)['practisesWithOrganization'])->toBeNull()
        ->and(pwo_props($this, route('therapies.get', ['therapyId' => $therapy->id]), $client)['practisesWith'])->toBe([]);
})->with([
    'no affiliation' => [fn (Counsellor $counsellor) => null],
    'ended affiliation' => [fn (Counsellor $counsellor) => pwo_terms($counsellor, pwo_provider(), status: OrganizationCounsellorStatusEnum::ended->value)],
    'pending affiliation' => [fn (Counsellor $counsellor) => pwo_terms($counsellor, pwo_provider(), status: OrganizationCounsellorStatusEnum::pending->value)],
    'unverified organisation' => [fn (Counsellor $counsellor) => pwo_terms($counsellor, pwo_provider(['verified_at' => null]))],
    'deleted organisation' => [function (Counsellor $counsellor) {
        $organization = pwo_provider();
        pwo_terms($counsellor, $organization);
        $organization->delete();
    }],
    'not a provider' => [fn (Counsellor $counsellor) => pwo_terms($counsellor, pwo_provider(['is_provider' => false, 'is_consumer' => true]))],
    'zero share' => [fn (Counsellor $counsellor) => pwo_terms($counsellor, pwo_provider(), bps: 0)],
    'no share' => [fn (Counsellor $counsellor) => pwo_terms($counsellor, pwo_provider(), bps: null)],
    'newer terms without a share' => [function (Counsellor $counsellor) {
        $organization = pwo_provider();
        pwo_terms($counsellor, $organization)->update(['effective_from' => now()->subMonth()]);
        pwo_terms($counsellor, $organization, bps: null);
    }],
]);

test('with more than one qualifying organisation, the one the split would use is named', function () {
    $counsellor = pwo_counsellor();
    pwo_terms($counsellor, pwo_provider(['name' => 'Pwo Older Clinic']))->update(['effective_from' => now()->subMonth()]);
    pwo_terms($counsellor, pwo_provider(['name' => 'Pwo Newer Clinic']));

    expect(pwo_profile($this, $counsellor)['practisesWithOrganization'])->toBe('Pwo Newer Clinic');
});

test('page views don\'t flood the log: the more-than-one-organisation warning is written once an hour per counsellor', function () {
    Log::spy();
    $counsellor = pwo_counsellor();
    pwo_terms($counsellor, pwo_provider(['name' => 'Pwo Older Clinic']))->update(['effective_from' => now()->subMonth()]);
    pwo_terms($counsellor, pwo_provider(['name' => 'Pwo Newer Clinic']));

    pwo_profile($this, $counsellor);
    pwo_profile($this, $counsellor);

    Log::shouldHaveReceived('warning')->withArgs(fn ($message) => str_contains($message, 'More than one organisation'))->once();

    $this->travel(61)->minutes();
    pwo_profile($this, $counsellor);

    Log::shouldHaveReceived('warning')->withArgs(fn ($message) => str_contains($message, 'More than one organisation'))->twice();
});
