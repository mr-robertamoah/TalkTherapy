<?php

use App\Actions\Therapy\EnsureUserHasAccessToTherapyAction;
use App\DTOs\GetTherapyDTO;
use App\Enums\ConstantsEnum;
use App\Enums\RequestStatusEnum;
use App\Enums\RequestTypeEnum;
use App\Exceptions\TherapyAccessDeniedException;
use App\Http\Resources\RequestResource;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\Request as TherapyRequest;
use App\Models\Therapy;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

// SCRUM-499 (TT-4.43a): a pending request opens a private therapy to a counsellor only when it is an invitation
// sent TO them (the client's choice) -- never their own offer. And on an offer about a therapy that isn't public,
// the client is masked (as an anonymous client is) for everyone but the client, with no therapy detail.

function oam_counsellor(): Counsellor
{
    return Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
}

function oam_therapy(User $client, array $overrides = []): Therapy
{
    return Therapy::factory()->create(array_merge([
        'addedby_type' => User::class,
        'addedby_id' => $client->id,
        'public' => true,
        'anonymous' => false,
        'name' => 'Grief after the move',
        'background_story' => 'A very private background story.',
    ], $overrides));
}

function oam_group(User $creator, array $overrides = []): GroupTherapy
{
    return GroupTherapy::factory()->create(array_merge([
        'addedby_type' => User::class,
        'addedby_id' => $creator->id,
        'public' => true,
        'anonymous' => false,
        'about' => 'A very private group description.',
    ], $overrides));
}

// A counsellor's offer to help (from them, to the client or the group's creator).
function oam_offer(Counsellor $counsellor, Therapy|GroupTherapy $for, User $client): TherapyRequest
{
    return TherapyRequest::query()->forceCreate([
        'data' => [],
        'type' => $for instanceof Therapy ? RequestTypeEnum::therapy->value : RequestTypeEnum::groupTherapy->value,
        'status' => RequestStatusEnum::pending->value,
        'from_type' => Counsellor::class,
        'from_id' => $counsellor->id,
        'to_type' => User::class,
        'to_id' => $client->id,
        'for_type' => $for::class,
        'for_id' => $for->id,
    ]);
}

// The client's (or the group creator's) invitation to a counsellor.
function oam_invitation(Counsellor $counsellor, Therapy|GroupTherapy $for, User $client): TherapyRequest
{
    return TherapyRequest::query()->forceCreate([
        'data' => [],
        'type' => $for instanceof Therapy ? RequestTypeEnum::therapy->value : RequestTypeEnum::groupTherapy->value,
        'status' => RequestStatusEnum::pending->value,
        'from_type' => User::class,
        'from_id' => $client->id,
        'to_type' => Counsellor::class,
        'to_id' => $counsellor->id,
        'for_type' => $for::class,
        'for_id' => $for->id,
    ]);
}

function oam_group_member(GroupTherapy $group): User
{
    $member = User::factory()->adult()->create();
    $group->allMemberships()->attach($member->id, ['anonymous' => false]);

    return $member;
}

function oam_access(User $user, Therapy|GroupTherapy $for): ?string
{
    $type = $for instanceof Therapy ? 'therapy' : 'groupTherapy';

    return EnsureUserHasAccessToTherapyAction::new()->execute(
        GetTherapyDTO::new()->fromArray(['user' => $user, $type => $for->fresh()]),
        $type,
    );
}

function oam_present(TherapyRequest $request, User $viewer): array
{
    return json_decode(json_encode(
        (new RequestResource($request->fresh()))->toArray(Request::create('/')->setUserResolver(fn () => $viewer))
    ), true);
}

// --- Access ---------------------------------------------------------------------------------------------------------

test('a counsellor who offered on a public therapy is refused once the client makes it private', function () {
    $client = User::factory()->adult()->create();
    $counsellor = oam_counsellor();
    $therapy = oam_therapy($client);
    oam_offer($counsellor, $therapy, $client);

    // While public, anyone may see it.
    expect(oam_access($counsellor->user, $therapy))->toBeNull();

    $therapy->update(['public' => false]);

    expect(fn () => oam_access($counsellor->user, $therapy))
        ->toThrow(TherapyAccessDeniedException::class, 'You are not allowed to access this therapy.');
});

test('a counsellor who offered on a public group is refused once it is made private, with no preview', function () {
    $creator = User::factory()->adult()->create();
    $counsellor = oam_counsellor();
    $group = oam_group($creator);
    oam_offer($counsellor, $group, $creator);

    $group->update(['public' => false]);

    expect(fn () => oam_access($counsellor->user, $group))
        ->toThrow(TherapyAccessDeniedException::class, 'You are not allowed to access this group therapy.');

    // The group page's preview modes are for a member invitation link or a former member, not an offer.
    expect(fn () => EnsureUserHasAccessToTherapyAction::new()->execute(
        GetTherapyDTO::new()->fromArray(['user' => $counsellor->user, 'groupTherapy' => $group->fresh(), 'allowPreview' => true]),
        'groupTherapy',
    ))->toThrow(TherapyAccessDeniedException::class);
});

test('a client\'s invitation still opens a private 1:1 therapy to the invited counsellor', function () {
    $client = User::factory()->adult()->create();
    $counsellor = oam_counsellor();
    $therapy = oam_therapy($client, ['public' => false]);
    oam_invitation($counsellor, $therapy, $client);

    expect(oam_access($counsellor->user, $therapy))->toBeNull();

    // Another counsellor, invited to nothing, is still refused.
    expect(fn () => oam_access(oam_counsellor()->user, $therapy))->toThrow(TherapyAccessDeniedException::class);
});

test('a group creator\'s invitation still opens a private group to the invited counsellor', function () {
    $creator = User::factory()->adult()->create();
    $counsellor = oam_counsellor();
    $group = oam_group($creator, ['public' => false]);
    oam_invitation($counsellor, $group, $creator);

    expect(oam_access($counsellor->user, $group))->toBeNull();
});

test('an answered invitation no longer opens a private therapy', function () {
    $client = User::factory()->adult()->create();
    $counsellor = oam_counsellor();
    $therapy = oam_therapy($client, ['public' => false]);
    oam_invitation($counsellor, $therapy, $client)->update(['status' => RequestStatusEnum::rejected->value]);

    expect(fn () => oam_access($counsellor->user, $therapy))->toThrow(TherapyAccessDeniedException::class);
});

test('hasPendingInvitationFor counts invitations to the counsellor only; hasPendingRequestFor still counts both', function () {
    $client = User::factory()->adult()->create();
    $offerer = oam_counsellor();
    $invited = oam_counsellor();
    $therapy = oam_therapy($client);
    oam_offer($offerer, $therapy, $client);
    oam_invitation($invited, $therapy, $client);

    expect($offerer->hasPendingInvitationFor($therapy))->toBeFalse()
        ->and($offerer->hasPendingRequestFor($therapy))->toBeTrue()
        ->and($invited->hasPendingInvitationFor($therapy))->toBeTrue()
        ->and($invited->hasPendingRequestFor($therapy))->toBeTrue();
});

// --- Masking --------------------------------------------------------------------------------------------------------

test('the offering counsellor sees the client of a private therapy masked, and no therapy detail', function () {
    $client = User::factory()->adult()->create();
    $counsellor = oam_counsellor();
    $therapy = oam_therapy($client);
    $offer = oam_offer($counsellor, $therapy, $client);

    // Public: SCRUM-602 (re-check) -- the offering counsellor sees the client as "Member" until they take part.
    expect(oam_present($offer, $counsellor->user)['to'])->toBe(Therapy::memberView());

    $therapy->update(['public' => false]);
    $seen = oam_present($offer, $counsellor->user);

    expect($seen['to'])->toBe(['id' => null, 'fullName' => ConstantsEnum::anonymousUserLabel->value, 'isUser' => true])
        ->and($seen['for'])->toBe(['id' => $therapy->id, 'name' => null, 'public' => false])
        ->and($seen['canViewFor'])->toBeFalse()
        ->and($seen['direction'])->toBe('offer')
        ->and(json_encode($seen))->not->toContain($therapy->name)
        ->and(json_encode($seen))->not->toContain($client->name)
        ->and(json_encode($seen))->not->toContain('A very private background story.');
});

test('the client still sees the offering counsellor, and themselves, on a private therapy', function () {
    $client = User::factory()->adult()->create();
    $counsellor = oam_counsellor();
    $therapy = oam_therapy($client, ['public' => false]);
    $offer = oam_offer($counsellor, $therapy, $client);

    $seen = oam_present($offer, $client);

    expect($seen['from']['id'])->toBe($counsellor->id)
        ->and($seen['from']['name'])->toBe($counsellor->getName())
        ->and($seen['to']['fullName'])->toBe($client->name)
        ->and($seen['for']['backgroundStory'])->toBe('A very private background story.')
        ->and($seen['canViewFor'])->toBeTrue();
});

test('the offering counsellor sees the creator of a private group masked, and no group detail', function () {
    $creator = User::factory()->adult()->create();
    $counsellor = oam_counsellor();
    $group = oam_group($creator, ['public' => false]);
    $offer = oam_offer($counsellor, $group, $creator);

    $seen = oam_present($offer, $counsellor->user);

    expect($seen['to']['fullName'])->toBe(ConstantsEnum::anonymousUserLabel->value)
        ->and($seen['to']['id'])->toBeNull()
        ->and($seen['for'])->toBe(['id' => $group->id, 'name' => null, 'public' => false])
        ->and($seen['canViewFor'])->toBeFalse()
        ->and(json_encode($seen))->not->toContain($creator->name);
});

test('once the offer is accepted the counsellor sees the client normally', function () {
    $client = User::factory()->adult()->create();
    $counsellor = oam_counsellor();
    $therapy = oam_therapy($client, ['public' => false]);
    $offer = oam_offer($counsellor, $therapy, $client);
    $offer->update(['status' => RequestStatusEnum::accepted->value]);
    $therapy->update(['counsellor_id' => $counsellor->id]);

    $seen = oam_present($offer, $counsellor->user);

    expect($seen['to']['fullName'])->toBe($client->name)
        ->and($seen['for']['backgroundStory'])->toBe('A very private background story.');
});

test('an invitation to a counsellor on a private therapy is not masked by the offer rule', function () {
    $client = User::factory()->adult()->create();
    $counsellor = oam_counsellor();
    $therapy = oam_therapy($client, ['public' => false]);
    $invitation = oam_invitation($counsellor, $therapy, $client);

    $seen = oam_present($invitation, $counsellor->user);

    expect($seen['for']['backgroundStory'])->toBe('A very private background story.')
        ->and($seen['direction'])->toBe('invite');
});

test('a rejected offer on a private therapy stays masked', function () {
    $client = User::factory()->adult()->create();
    $counsellor = oam_counsellor();
    $therapy = oam_therapy($client, ['public' => false]);
    $offer = oam_offer($counsellor, $therapy, $client);
    $offer->update(['status' => RequestStatusEnum::rejected->value]);

    $seen = oam_present($offer, $counsellor->user);

    expect($seen['to']['fullName'])->toBe(ConstantsEnum::anonymousUserLabel->value)
        ->and($seen['for']['name'])->toBeNull()
        ->and($seen['canViewFor'])->toBeFalse();
});

test('once a group offer is accepted the counsellor sees the creator and the group normally', function () {
    $creator = User::factory()->adult()->create();
    $counsellor = oam_counsellor();
    $group = oam_group($creator, ['public' => false]);
    $offer = oam_offer($counsellor, $group, $creator);
    $offer->update(['status' => RequestStatusEnum::accepted->value]);
    $group->counsellors()->attach($counsellor->id, ['state' => 'ACTIVE', 'role' => 'NORMAL']);

    $seen = oam_present($offer, $counsellor->user);

    expect($seen['to']['fullName'])->toBe($creator->name)
        ->and($seen['for']['name'])->toBe($group->name)
        ->and($seen['canViewFor'])->toBeTrue();
});

test('an offer on a private group created by a counsellor masks the creator too', function () {
    $creatorCounsellor = oam_counsellor();
    $offerer = oam_counsellor();
    $group = GroupTherapy::factory()->create([
        'addedby_type' => Counsellor::class,
        'addedby_id' => $creatorCounsellor->id,
        'public' => false,
    ]);
    $offer = oam_offer($offerer, $group, $creatorCounsellor->user);

    $seen = oam_present($offer, $offerer->user);

    expect($seen['to'])->toBe(['id' => null, 'fullName' => ConstantsEnum::anonymousUserLabel->value, 'isUser' => true])
        ->and($seen['for']['name'])->toBeNull();

    // The creator still sees themselves.
    expect(oam_present($offer, $creatorCounsellor->user)['to']['fullName'])->toBe($creatorCounsellor->user->name);
});

test('the requests list masks private-group offers with a constant number of queries', function () {
    $counsellor = oam_counsellor();
    $offerOn = function () use ($counsellor) {
        $creator = User::factory()->adult()->create();
        $group = oam_group($creator, ['public' => false]);
        oam_offer($counsellor, $group, $creator);
        oam_group_member($group);

        return [$group, $creator];
    };
    $list = function () use ($counsellor) {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $data = test()->actingAs($counsellor->user)
            ->getJson(route('requests.get', ['status' => RequestStatusEnum::pending->value]))
            ->assertOk()
            ->json('data');
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return [$data, $queries];
    };

    [$group, $creator] = $offerOn();
    $list(); // The first request of the test also records the visit and resolves the user twice.
    [$one, $queriesForOne] = $list();

    expect($one)->toHaveCount(1)
        ->and($one[0]['to'])->toBe(['id' => null, 'fullName' => ConstantsEnum::anonymousUserLabel->value, 'isUser' => true])
        ->and($one[0]['for'])->toBe(['id' => $group->id, 'name' => null, 'public' => false])
        ->and($one[0]['canViewFor'])->toBeFalse()
        ->and(json_encode($one))->not->toContain($creator->name);

    $offerOn();
    $offerOn();
    [$three, $queriesForThree] = $list();

    expect($three)->toHaveCount(3)
        ->and(collect($three)->pluck('for.name')->filter()->all())->toBe([])
        ->and(collect($three)->pluck('to.id')->filter()->all())->toBe([])
        ->and($queriesForThree)->toBe($queriesForOne);
});

// --- One refusal for "private" and "doesn't exist" (security review) -------------------------------------------------

test('a missing therapy or group page gives the same refusal as a private one', function () {
    $owner = User::factory()->adult()->create();
    $outsider = User::factory()->adult()->create();
    $therapy = oam_therapy($owner, ['public' => false]);
    $group = oam_group($owner, ['public' => false]);
    $missing = 999999;

    $flash = fn (string $route, array $params) => test()->actingAs($outsider)->get(route($route, $params))
        ->assertRedirect(route('home'))
        ->getSession()->get('message');

    expect($flash('therapies.get', ['therapyId' => $missing]))
        ->toBe($flash('therapies.get', ['therapyId' => $therapy->id]))
        ->toBe(EnsureUserHasAccessToTherapyAction::DENIED);
    expect($flash('group.therapies.get', ['groupTherapyId' => $missing]))
        ->toBe($flash('group.therapies.get', ['groupTherapyId' => $group->id]))
        ->toBe(EnsureUserHasAccessToTherapyAction::GROUP_DENIED);
});
