<?php

use App\Actions\Therapy\EnsureUserHasAccessToTherapyAction;
use App\Actions\Therapy\GetTherapiesOpenToOffersAction;
use App\Enums\RequestStatusEnum;
use App\Enums\RequestTypeEnum;
use App\Enums\TherapyStatusEnum;
use App\Http\Resources\TherapyOfferPreviewResource;
use App\Http\Resources\TherapyResource;
use App\Models\Counsellor;
use App\Models\Guardianship;
use App\Models\Religion;
use App\Models\Report;
use App\Models\Request as TherapyRequest;
use App\Models\Session;
use App\Models\Suspension;
use App\Models\Therapy;
use App\Models\TherapyCase;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

// SCRUM-501 (TT-4.43c): the counsellor's list of private therapies open to offers, the preview of one on its page
// (EnsureUserHasAccessToTherapyAction::PREVIEW_OFFER, TherapyOfferPreviewResource), and that neither ever shows the client
// or leaks into the public lists.

function otu_counsellor(): Counsellor
{
    return Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
}

function otu_case(): TherapyCase
{
    return TherapyCase::query()->create(['name' => 'Otu case '.uniqid()]);
}

function otu_minor(bool $withGuardian = true): User
{
    $minor = User::factory()->create(['dob' => now()->subYears(15)->toDateString()]);

    if ($withGuardian) {
        Guardianship::query()->create(['guardian_id' => User::factory()->adult()->create()->id, 'ward_id' => $minor->id]);
    }

    return $minor;
}

// A private therapy waiting for a counsellor, open to offers unless told otherwise.
function otu_therapy(?User $client = null, array $overrides = []): Therapy
{
    $client ??= User::factory()->adult()->create(['firstName' => 'Otuclientname', 'username' => 'otu_client_'.uniqid()]);

    return Therapy::factory()->create(array_merge([
        'addedby_type' => User::class,
        'addedby_id' => $client->id,
        'public' => false,
        'open_to_offers' => true,
        'offers_show_story' => false,
        'anonymous' => false,
        'allow_in_person' => false,
        'status' => TherapyStatusEnum::pending->value,
        'counsellor_id' => null,
        'session_type' => 'ONCE',
        'payment_type' => 'PAID',
        'payment_data' => ['per' => 'PER_THERAPY', 'amount' => 50, 'currency' => config('currencies.supported')[0], 'inPersonAmount' => '', 'strictPaymentGate' => true],
        'name' => 'Otu therapy '.uniqid(),
        'background_story' => 'Otu private background story.',
    ], $overrides));
}

function otu_offer(Counsellor $counsellor, Therapy $therapy): TherapyRequest
{
    return TherapyRequest::query()->forceCreate([
        'data' => [],
        'type' => RequestTypeEnum::therapy->value,
        'status' => RequestStatusEnum::pending->value,
        'from_type' => Counsellor::class,
        'from_id' => $counsellor->id,
        'to_type' => User::class,
        'to_id' => $therapy->addedby_id,
        'for_type' => Therapy::class,
        'for_id' => $therapy->id,
    ]);
}

function otu_suspend(Counsellor $counsellor): void
{
    $report = Report::factory()->create(['addedby_id' => User::factory()->adult()->create()->id, 'addedby_type' => User::class, 'reportable_id' => $counsellor->user_id, 'reportable_type' => User::class]);
    Suspension::query()->create(['user_id' => $counsellor->user_id, 'report_id' => $report->id, 'scope' => 'counsellor', 'starts_at' => now()->subMinute(), 'public_reason' => 'Conduct']);
}

function otu_list(Counsellor $counsellor, array $query = []): array
{
    return test()->actingAs(User::query()->find($counsellor->user_id))
        ->getJson(route('counsellor.open_to_offers', $query))
        ->assertSuccessful()
        ->json();
}

function otu_ids(array $list): array
{
    return collect($list['data'])->pluck('id')->sort()->values()->all();
}

// The flash message a refused page visit leaves (the page redirects home).
function otu_refusal(?User $viewer, int $therapyId, string $route = 'therapies.get'): ?string
{
    $test = $viewer ? test()->actingAs($viewer) : test();

    return $test->get(route($route, ['therapyId' => $therapyId]))->assertRedirect(route('home'))->getSession()->get('message');
}

// --- The list ---------------------------------------------------------------------------------------------------------

test('a counsellor who may take on clients gets the private therapies open to offers, and nothing else', function () {
    $counsellor = otu_counsellor();
    $adult = User::factory()->adult()->create();
    $blockedMinor = otu_minor();
    $ward = otu_minor(withGuardian: false);
    Guardianship::query()->create(['guardian_id' => $counsellor->user_id, 'ward_id' => $ward->id]);

    $listed = [otu_therapy($adult), otu_therapy(otu_minor()), otu_therapy($adult, ['anonymous' => true])];
    $excluded = [
        otu_therapy($adult, ['open_to_offers' => false]),
        otu_therapy($adult, ['public' => true]),
        otu_therapy($adult, ['status' => TherapyStatusEnum::ended->value]),
        otu_therapy($adult, ['counsellor_id' => otu_counsellor()->id]),
        otu_therapy($adult, ['is_help_chat' => true]),
        otu_therapy(User::query()->find($counsellor->user_id)),
        otu_therapy($blockedMinor, ['offers_closed_by_guardian_at' => now()]),
        otu_therapy(otu_minor(withGuardian: false)),
        otu_therapy($ward),
    ];

    expect(otu_ids(otu_list($counsellor)))->toBe(collect($listed)->pluck('id')->sort()->values()->all())
        ->and($excluded)->toHaveCount(9);
});

test('anyone else gets one refusal, whatever the reason', function () {
    $therapy = otu_therapy();
    $unverified = Counsellor::factory()->unverified()->create(['user_id' => User::factory()->adult()->create()->id]);
    $lapsed = Counsellor::factory()->lapsed()->create(['user_id' => User::factory()->adult()->create()->id]);
    $suspended = otu_counsellor();
    otu_suspend($suspended);

    foreach ([User::factory()->adult()->create(), $unverified->user, $lapsed->user, User::query()->find($suspended->user_id)] as $viewer) {
        test()->actingAs($viewer)->getJson(route('counsellor.open_to_offers'))
            ->assertStatus(403)
            ->assertExactJson(['message' => GetTherapiesOpenToOffersAction::NOT_AVAILABLE]);
    }

    auth()->logout();
    test()->getJson(route('counsellor.open_to_offers'))->assertUnauthorized();
    expect($therapy->exists)->toBeTrue();
});

test('matches come first, labelled only as a match, and a page is paged with the seed', function () {
    $case = otu_case();
    $counsellor = otu_counsellor();
    $counsellor->cases()->attach($case->id);
    $matching = otu_therapy();
    $matching->cases()->attach($case->id);
    $others = collect(range(1, GetTherapiesOpenToOffersAction::PER_PAGE))->map(fn () => otu_therapy());

    $first = otu_list($counsellor, ['seed' => 42]);
    $second = otu_list($counsellor, ['seed' => 42, 'page' => 2]);

    expect($first['data'][0]['id'])->toBe($matching->id)
        ->and($first['data'][0]['viewer'])->toBe(['action' => 'offer', 'reason' => null, 'matchesPreferences' => true])
        ->and(collect($first['data'])->skip(1)->pluck('viewer.matchesPreferences')->unique()->all())->toBe([false])
        ->and($first['data'])->toHaveCount(GetTherapiesOpenToOffersAction::PER_PAGE)
        ->and($first['meta']['total'])->toBe($others->count() + 1)
        ->and($second['data'])->toHaveCount(1)
        ->and(array_intersect(collect($first['data'])->pluck('id')->all(), collect($second['data'])->pluck('id')->all()))->toBe([]);
});

test('a counsellor\'s religion never ranks or labels a therapy', function () {
    $religion = Religion::query()->create(['name' => 'Otu religion '.uniqid()]);
    $client = User::factory()->adult()->create(['settings' => ['religions' => [$religion->id]]]);
    $therapy = otu_therapy($client);
    $counsellor = otu_counsellor();
    $counsellor->religions()->attach($religion->id);
    // A case of theirs that the therapy doesn't have, so the match isn't empty.
    $counsellor->cases()->attach(otu_case()->id);

    $row = collect(otu_list($counsellor)['data'])->firstWhere('id', $therapy->id);

    expect($row['viewer']['matchesPreferences'])->toBeFalse();
});

test('a page of the list costs the same number of queries for one therapy or several, minors included', function () {
    $counsellor = otu_counsellor();
    $counsellor->cases()->attach(($case = otu_case())->id);
    $viewer = User::query()->find($counsellor->user_id);

    $count = function () use ($counsellor, $viewer) {
        $counsellor = $counsellor->fresh();
        $viewer = $viewer->fresh();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $page = GetTherapiesOpenToOffersAction::new()->execute($counsellor, $viewer, 7);
        TherapyOfferPreviewResource::collection($page->items())->resolve();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return [$page->total(), $queries];
    };

    otu_therapy(otu_minor())->cases()->attach($case->id);
    [$one, $few] = $count();

    otu_therapy(otu_minor())->cases()->attach($case->id);
    otu_therapy(otu_minor());
    otu_therapy();
    [$four, $many] = $count();

    expect([$one, $four])->toBe([1, 4])->and($many)->toBe($few);
});

test('the dashboard shows the first page to a counsellor who may take on clients, and nothing to one who may not', function () {
    $therapy = otu_therapy();
    $counsellor = otu_counsellor();
    $lapsed = Counsellor::factory()->lapsed()->create(['user_id' => User::factory()->adult()->create()->id]);

    $dashboard = fn (User $user) => test()->actingAs($user)->get(route('counsellor.dashboard'))->assertOk()->viewData('page')['props']['dashboard'];

    $shown = $dashboard(User::query()->find($counsellor->user_id))['openToOffers'];
    expect($shown['total'])->toBe(1)
        ->and($shown['items'][0]['id'])->toBe($therapy->id)
        ->and($shown['items'][0]['isPreview'])->toBeTrue()
        ->and($shown['seed'])->toBeInt()
        ->and($shown['hasMore'])->toBeFalse()
        ->and($dashboard($lapsed->user)['openToOffers'])->toBeNull();
});

test('a private therapy open to offers never appears on Home, the public list or the guest feed', function () {
    $therapy = otu_therapy(null, ['name' => 'Otu never public']);
    $counsellor = otu_counsellor();

    expect(Therapy::query()->publicForOutsider(null)->whereKey($therapy->id)->exists())->toBeFalse()
        ->and(Therapy::query()->publicForOutsider(User::query()->find($counsellor->user_id))->whereKey($therapy->id)->exists())->toBeFalse();

    foreach ([null, User::query()->find($counsellor->user_id)] as $viewer) {
        foreach (['api.therapies.random', 'api.therapies.public'] as $route) {
            $response = ($viewer ? test()->actingAs($viewer) : test())->getJson(route($route));
            $response->assertOk();
            expect($response->getContent())->not->toContain('Otu never public');
        }

        auth()->logout();
    }
});

// --- The preview ------------------------------------------------------------------------------------------------------

test('a counsellor who may offer sees only the preview on the therapy\'s page', function () {
    $therapy = otu_therapy();
    $therapy->cases()->attach(otu_case()->id);
    $counsellor = otu_counsellor();

    $response = test()->actingAs(User::query()->find($counsellor->user_id))->get(route('therapies.get', ['therapyId' => $therapy->id]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('Therapy/Index')
            ->where('preview', EnsureUserHasAccessToTherapyAction::PREVIEW_OFFER)
            ->where('therapy.isPreview', true)
            ->where('therapy.viewer.action', 'offer')
            ->where('therapy.storyShown', false)
            ->missing('therapy.backgroundStory')
            ->missing('therapy.user')
            ->missing('recentSessions')
            ->missing('recentTopics')
            ->missing('sessionRecordings')
            ->missing('pendingRequest'));

    expect($response->getContent())->not->toContain('Otuclientname')
        ->not->toContain($therapy->addedby->username)
        ->not->toContain('Otu private background story.');
});

test('the preview is an allow-list, and the story is in it only when the client chose to show it', function () {
    $minor = otu_minor();
    $hidden = otu_therapy($minor, ['allow_in_person' => false]);
    $shown = otu_therapy(null, ['offers_show_story' => true, 'allow_in_person' => true, 'payment_data' => ['per' => 'PER_SESSION', 'amount' => 30, 'currency' => 'GHS', 'inPersonAmount' => 60, 'strictPaymentGate' => true]]);
    $counsellor = otu_counsellor();
    $page = GetTherapiesOpenToOffersAction::new()->execute($counsellor, User::query()->find($counsellor->user_id), 3);
    $rows = collect(json_decode(json_encode(TherapyOfferPreviewResource::collection($page->items())->resolve(Request::create('/'))), true))->keyBy('id');

    expect(array_keys($rows[$hidden->id]))->toBe(['id', 'name', 'cases', 'paymentType', 'paymentTerms', 'sessionType', 'allowInPerson', 'createdAt', 'storyShown', 'viewer', 'isPreview'])
        ->and($rows[$hidden->id]['paymentTerms'])->toBe(['per' => 'PER_THERAPY', 'amount' => 50, 'currency' => config('currencies.supported')[0]])
        ->and($rows[$shown->id]['backgroundStory'])->toBe('Otu private background story.')
        ->and($rows[$shown->id]['storyShown'])->toBeTrue()
        ->and($rows[$shown->id]['paymentTerms'])->toBe(['per' => 'PER_SESSION', 'amount' => 30, 'currency' => 'GHS', 'inPersonAmount' => 60]);
});

test('a private therapy not open to offers, a missing one and a blocked one get the identical refusal', function () {
    $counsellor = otu_counsellor();
    $viewer = User::query()->find($counsellor->user_id);
    $notOpen = otu_therapy(null, ['open_to_offers' => false]);
    $blocked = otu_therapy(otu_minor(), ['offers_closed_by_guardian_at' => now()]);
    $assigned = otu_therapy(null, ['counsellor_id' => otu_counsellor()->id]);

    $messages = collect([
        otu_refusal($viewer, $notOpen->id),
        otu_refusal($viewer, 999999),
        otu_refusal($viewer, $blocked->id),
        otu_refusal($viewer, $assigned->id),
    ]);

    expect($messages->unique()->all())->toBe([EnsureUserHasAccessToTherapyAction::DENIED]);
});

test('only a counsellor who may offer gets the preview: others get the same refusal as for a missing therapy', function () {
    $therapy = otu_therapy();
    $lapsed = Counsellor::factory()->lapsed()->create(['user_id' => User::factory()->adult()->create()->id]);
    $suspended = otu_counsellor();
    otu_suspend($suspended);

    $messages = collect([
        otu_refusal(null, $therapy->id),
        otu_refusal(User::factory()->adult()->create(), $therapy->id),
        otu_refusal($lapsed->user, $therapy->id),
        otu_refusal(User::query()->find($suspended->user_id), $therapy->id),
        otu_refusal(User::factory()->adult()->create(), 999999),
    ]);

    expect($messages->unique()->all())->toBe([EnsureUserHasAccessToTherapyAction::DENIED]);
});

test('a pending offer keeps the preview while the therapy still takes offers, never the chat', function () {
    $therapy = otu_therapy();
    $counsellor = otu_counsellor();
    $viewer = User::query()->find($counsellor->user_id);
    otu_offer($counsellor, $therapy);

    test()->actingAs($viewer)->get(route('therapies.get', ['therapyId' => $therapy->id]))
        ->assertInertia(fn ($page) => $page->where('preview', 'offer')->where('therapy.viewer.action', 'offerSent'));
    expect(otu_refusal($viewer, $therapy->id, 'therapies.chat'))->toBe(EnsureUserHasAccessToTherapyAction::DENIED);

    // Their verification lapses: the offer is still pending, so they still see what they offered on.
    $counsellor->forceFill(['verification_expires_at' => now()->subDay()])->save();
    test()->actingAs($viewer->fresh())->get(route('therapies.get', ['therapyId' => $therapy->id]))
        ->assertInertia(fn ($page) => $page->where('preview', 'offer'));

    // The client closes offers (which closes the offer too): refused.
    $therapy->forceFill(['open_to_offers' => false])->save();
    expect(otu_refusal($viewer->fresh(), $therapy->id))->toBe(EnsureUserHasAccessToTherapyAction::DENIED);
});

test('the client and an active guardian still get the full page, told which offer controls are theirs', function () {
    $minor = otu_minor();
    $guardian = User::query()->find(Guardianship::query()->where('ward_id', $minor->id)->value('guardian_id'));
    // No strict payment gate, so the client's page isn't a payment redirect.
    $therapy = otu_therapy($minor, ['payment_type' => 'FREE', 'payment_data' => null]);

    foreach ([[$minor, 'client'], [$guardian, 'guardian']] as [$viewer, $role]) {
        test()->actingAs($viewer)->get(route('therapies.get', ['therapyId' => $therapy->id]))
            ->assertInertia(fn ($page) => $page->where('therapy.offersViewer', $role)->where('therapy.openToOffers', true)->missing('preview'));
    }

    $present = fn (User $viewer) => json_decode(json_encode((new TherapyResource($therapy))->resolve(Request::create('/')->setUserResolver(fn () => $viewer))), true);
    expect($present(User::query()->find(otu_counsellor()->user_id)))->not->toHaveKey('offersViewer');
});

// --- Seed data --------------------------------------------------------------------------------------------------------

test('the seeded anonymous therapy open to offers hides its story, and the matching ones carry the counsellor\'s case', function () {
    $case = otu_case();
    (new DatabaseSeeder)->createOpenToOffersDemoData(User::factory()->adult()->create(), fn (string $username, string $first, array $extra = []) => User::factory()->adult()->create(['username' => $username, ...$extra]), $case);
    $counsellor = otu_counsellor();
    $counsellor->cases()->attach($case->id);
    $named = fn (string $name) => Therapy::query()->where('name', $name)->sole();

    $anonymous = $named('Discovery Demo Therapy (anonymous, open to offers)');
    $rows = collect(otu_list($counsellor)['data'])->keyBy('id');

    expect((bool) $anonymous->anonymous)->toBeTrue()
        ->and($anonymous->acceptsOffersFrom($counsellor))->toBeTrue()
        ->and($rows[$anonymous->id]['storyShown'])->toBeFalse()
        ->and($rows[$anonymous->id]['viewer']['matchesPreferences'])->toBeTrue()
        ->and($rows[$named('Discovery Demo Therapy (open to offers)')->id]['viewer']['matchesPreferences'])->toBeTrue()
        ->and($rows[$named('Discovery Demo Minor Therapy (open to offers)')->id]['viewer']['matchesPreferences'])->toBeFalse();
});

// --- Review fixes -----------------------------------------------------------------------------------------------------

test('a suspended counsellor loses the preview, even with a pending offer', function () {
    $therapy = otu_therapy();
    $counsellor = otu_counsellor();
    otu_offer($counsellor, $therapy);
    otu_suspend($counsellor);

    expect(otu_refusal(User::query()->find($counsellor->user_id), $therapy->id))->toBe(EnsureUserHasAccessToTherapyAction::DENIED);
});

test('the API route never gives the preview: an offering counsellor gets the generic denial', function () {
    $therapy = otu_therapy();
    $counsellor = otu_counsellor();

    $response = test()->actingAs(User::query()->find($counsellor->user_id))->getJson(route('api.therapies.get', ['therapyId' => $therapy->id]));

    expect($response->isRedirect(route('home')))->toBeTrue()
        ->and($response->getSession()->get('message'))->toBe(EnsureUserHasAccessToTherapyAction::DENIED);
});

test('a previewing counsellor is refused the therapy\'s sessions, topics and messages', function () {
    $therapy = otu_therapy(null, ['background_story' => 'Otu secret story']);
    $session = Session::factory()->create(['for_type' => Therapy::class, 'for_id' => $therapy->id, 'name' => 'Otu secret session']);
    $counsellor = otu_counsellor();
    $viewer = User::query()->find($counsellor->user_id);

    $responses = [
        'sessions list' => test()->actingAs($viewer)->getJson(route('api.sessions.get', ['therapyId' => $therapy->id])),
        'session create' => test()->actingAs($viewer)->postJson(route('api.sessions.create', ['therapyId' => $therapy->id]), ['name' => 'Mine', 'about' => 'Mine', 'type' => 'ONLINE', 'paymentType' => 'FREE', 'startTime' => now()->addDay()->toDateTimeString(), 'endTime' => now()->addDay()->addHour()->toDateTimeString()]),
        'topics list' => test()->actingAs($viewer)->getJson(route('api.topics.get', ['therapyId' => $therapy->id])),
        'topic create' => test()->actingAs($viewer)->postJson(route('api.topics.create', ['therapyId' => $therapy->id]), ['name' => 'Mine', 'description' => 'Mine']),
        'session messages' => test()->actingAs($viewer)->getJson(route('api.session.messages.get', ['sessionId' => $session->id])),
    ];

    // A refusal, or (the lists' long-standing answer to a non-participant) an empty list. Writes are always refused.
    foreach ($responses as $what => $response) {
        expect($response->getContent())->not->toContain('Otu secret');
        if ($response->status() < 400) {
            expect($response->json('data') ?? $response->json())->toBe([], $what);
        }
    }
    foreach (['session create', 'topic create'] as $what) {
        expect($responses[$what]->status())->toBe(422, $what)
            ->and($responses[$what]->json('errors'))->toBeNull();
    }

    expect(Session::query()->where('for_type', Therapy::class)->where('for_id', $therapy->id)->count())->toBe(1)
        ->and($therapy->topics()->count())->toBe(0);
});
