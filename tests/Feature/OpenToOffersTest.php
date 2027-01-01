<?php

use App\Actions\Counsellor\EnsureCounsellorOfferCapAction;
use App\Actions\CounsellorVerification\EnsureCounsellorMayTakeOnClientsAction;
use App\Actions\Guardianship\HandleGuardianLossAction;
use App\Actions\Guardianship\RemoveGuardianFromWardAction;
use App\Actions\Suspension\EnsureCanActAsCounsellorAction;
use App\Actions\Therapy\CloseOpenOffersOnTherapyAction;
use App\Actions\Therapy\EndTherapyAction;
use App\Actions\Therapy\EnsureCanOpenTherapyToOffersAction;
use App\Actions\Therapy\PreloadTherapyListAction;
use App\Actions\Therapy\ResolveTherapyCardStateAction;
use App\DTOs\AssistTherapyDTO;
use App\DTOs\CreateTherapyDTO;
use App\Enums\AdministratorTypeEnum;
use App\Enums\ConstantsEnum;
use App\Enums\RequestStatusEnum;
use App\Enums\RequestTypeEnum;
use App\Enums\TherapyStatusEnum;
use App\Exceptions\TherapyCreationDataIsNotValidException;
use App\Exceptions\TherapyException;
use App\Http\Resources\RequestResource;
use App\Http\Resources\TherapyResource;
use App\Models\Administrator;
use App\Models\Counsellor;
use App\Models\Guardianship;
use App\Models\Report;
use App\Models\Request as TherapyRequest;
use App\Models\SafeguardingException;
use App\Models\Suspension;
use App\Models\Therapy;
use App\Models\User;
use App\Notifications\TherapyOpenedToOffersGuardianNotification;
use App\Services\TherapyService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

// SCRUM-500 (TT-4.43b): a client can open a private individual therapy to offers from counsellors. One rule
// (Therapy::acceptsOffersFrom()) for the offer endpoint and the card; a minor needs an active guardian, who is told and
// can turn it off; turning it off (or making a public therapy private) closes pending offers, never invitations.

function oto_counsellor(): Counsellor
{
    return Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
}

function oto_minor(bool $withGuardian = true): User
{
    $minor = User::factory()->create(['dob' => now()->subYears(15)->toDateString()]);

    if ($withGuardian) {
        Guardianship::query()->create(['guardian_id' => User::factory()->adult()->create()->id, 'ward_id' => $minor->id]);
    }

    return $minor;
}

function oto_guardian_of(User $ward): User
{
    return User::query()->findOrFail(Guardianship::query()->where('ward_id', $ward->id)->value('guardian_id'));
}

// A private therapy waiting for a counsellor, open to offers unless told otherwise.
function oto_therapy(User $client, array $overrides = []): Therapy
{
    return Therapy::factory()->create(array_merge([
        'addedby_type' => User::class,
        'addedby_id' => $client->id,
        'public' => false,
        'open_to_offers' => true,
        'anonymous' => false,
        'status' => TherapyStatusEnum::pending->value,
        'counsellor_id' => null,
        'payment_type' => 'PAID',
        'payment_data' => ['per' => 'PER_THERAPY', 'amount' => 50, 'currency' => config('currencies.supported')[0], 'inPersonAmount' => '', 'strictPaymentGate' => false],
        'name' => 'Sleepless since spring',
        'background_story' => 'A very private background story.',
    ], $overrides));
}

function oto_offer(Counsellor $counsellor, Therapy $therapy, ?User $client = null): TherapyRequest
{
    return TherapyRequest::query()->forceCreate([
        'data' => [],
        'type' => RequestTypeEnum::therapy->value,
        'status' => RequestStatusEnum::pending->value,
        'from_type' => Counsellor::class,
        'from_id' => $counsellor->id,
        'to_type' => User::class,
        'to_id' => ($client ?? $therapy->addedby)->id,
        'for_type' => Therapy::class,
        'for_id' => $therapy->id,
    ]);
}

function oto_invitation(Counsellor $counsellor, Therapy $therapy): TherapyRequest
{
    return TherapyRequest::query()->forceCreate([
        'data' => [],
        'type' => RequestTypeEnum::therapy->value,
        'status' => RequestStatusEnum::pending->value,
        'from_type' => User::class,
        'from_id' => $therapy->addedby_id,
        'to_type' => Counsellor::class,
        'to_id' => $counsellor->id,
        'for_type' => Therapy::class,
        'for_id' => $therapy->id,
    ]);
}

function oto_offers_from(Counsellor $counsellor, Therapy $therapy)
{
    return TherapyRequest::query()->whereFor($therapy)->whereAssistanceOfferFrom($counsellor);
}

function oto_offer_over_http(Counsellor $counsellor, Therapy $therapy)
{
    return test()->actingAs($counsellor->user)->postJson(route('therapies.assist', ['therapyId' => $therapy->id]));
}

function oto_present(mixed $resource, User $viewer): array
{
    return json_decode(json_encode($resource->resolve(Request::create('/')->setUserResolver(fn () => $viewer))), true);
}

// --- Offering --------------------------------------------------------------------------------------------------------

test('a counsellor can offer on a private therapy that is open to offers', function () {
    $therapy = oto_therapy(User::factory()->adult()->create());
    $counsellor = oto_counsellor();

    oto_offer_over_http($counsellor, $therapy)->assertSuccessful();

    expect(oto_offers_from($counsellor, $therapy)->wherePending()->count())->toBe(1);
});

test('a private therapy that is not open refuses an offer with the same message as a missing therapy', function () {
    $therapy = oto_therapy(User::factory()->adult()->create(), ['open_to_offers' => false]);
    $counsellor = oto_counsellor();

    $closed = oto_offer_over_http($counsellor, $therapy)->assertStatus(422)->json('message');
    $missing = test()->actingAs($counsellor->user)->postJson(route('therapies.assist', ['therapyId' => 999999]))->assertStatus(422)->json('message');

    expect($closed)->toBe(TherapyException::NOT_ALLOWED)
        ->and($missing)->toBe($closed)
        ->and(oto_offers_from($counsellor, $therapy)->exists())->toBeFalse();
});

test('help chats, ended therapies and therapies with a counsellor refuse offers, generically', function (Closure $overrides) {
    $therapy = oto_therapy(User::factory()->adult()->create(), $overrides());
    $counsellor = oto_counsellor();

    oto_offer_over_http($counsellor, $therapy)->assertStatus(422)->assertJsonPath('message', TherapyException::NOT_ALLOWED);

    expect(oto_offers_from($counsellor, $therapy)->exists())->toBeFalse()
        ->and($therapy->fresh()->acceptsOffersFrom($counsellor))->toBeFalse();
})->with([
    'help chat' => [fn () => ['is_help_chat' => true]],
    'ended' => [fn () => ['status' => TherapyStatusEnum::ended->value]],
    'has a counsellor' => [fn () => ['counsellor_id' => oto_counsellor()->id, 'status' => TherapyStatusEnum::in_session->value]],
]);

test('an unverified counsellor is refused with the message about themselves', function () {
    $therapy = oto_therapy(User::factory()->adult()->create());
    $unverified = Counsellor::factory()->unverified()->create(['user_id' => User::factory()->adult()->create()->id]);

    oto_offer_over_http($unverified, $therapy)->assertStatus(422)->assertJsonPath('message', EnsureCounsellorMayTakeOnClientsAction::NOT_VERIFIED);
    // Review L3: told before the existence check, so a missing id gives the same answer (no oracle).
    test()->actingAs($unverified->user)->postJson(route('therapies.assist', ['therapyId' => 999999]))
        ->assertStatus(422)->assertJsonPath('message', EnsureCounsellorMayTakeOnClientsAction::NOT_VERIFIED);

    expect($therapy->acceptsOffersFrom($unverified))->toBeFalse()
        ->and(oto_offers_from($unverified, $therapy)->exists())->toBeFalse();
});

test('a counsellor whose counsellor role is suspended is refused, on a public therapy too', function () {
    $client = User::factory()->adult()->create();
    $private = oto_therapy($client);
    $public = oto_therapy($client, ['public' => true, 'open_to_offers' => false]);
    $suspended = oto_counsellor();
    $report = Report::factory()->create(['addedby_id' => $client->id, 'addedby_type' => User::class, 'reportable_id' => $suspended->user_id, 'reportable_type' => User::class]);
    Suspension::query()->create(['user_id' => $suspended->user_id, 'report_id' => $report->id, 'scope' => 'counsellor', 'starts_at' => now()->subMinute(), 'public_reason' => 'Conduct']);

    oto_offer_over_http($suspended, $private)->assertStatus(403)->assertJsonPath('message', EnsureCanActAsCounsellorAction::SUSPENDED);
    oto_offer_over_http($suspended, $public)->assertStatus(403);

    expect($private->acceptsOffersFrom($suspended->fresh()))->toBeFalse()
        ->and(TherapyRequest::query()->whereAssistanceOfferFrom($suspended)->exists())->toBeFalse();
});

test('a counsellor is never offered their own therapy as a client', function () {
    $counsellor = oto_counsellor();
    $therapy = oto_therapy($counsellor->user);

    expect($therapy->acceptsOffersFrom($counsellor))->toBeFalse()
        ->and(Therapy::query()->openToOffersFor($counsellor)->exists())->toBeFalse();
});

test('a minor with an active guardian can be offered on; one without is refused', function () {
    $guarded = oto_therapy(oto_minor());
    $unguarded = oto_therapy(oto_minor(withGuardian: false));
    $counsellor = oto_counsellor();

    oto_offer_over_http($counsellor, $guarded)->assertSuccessful();
    oto_offer_over_http($counsellor, $unguarded)->assertStatus(422)->assertJsonPath('message', TherapyException::NOT_ALLOWED);

    expect(oto_offers_from($counsellor, $guarded)->count())->toBe(1)
        ->and(oto_offers_from($counsellor, $unguarded)->exists())->toBeFalse();
});

test('re-offering after the client declines is allowed, as on a public therapy', function () {
    $therapy = oto_therapy(User::factory()->adult()->create());
    $counsellor = oto_counsellor();

    oto_offer_over_http($counsellor, $therapy)->assertSuccessful();
    // A second while the first is pending is refused.
    oto_offer_over_http($counsellor, $therapy)->assertStatus(422);

    oto_offers_from($counsellor, $therapy)->update(['status' => RequestStatusEnum::rejected->value, 'responded_at' => now()]);

    oto_offer_over_http($counsellor, $therapy)->assertSuccessful();
    expect(oto_offers_from($counsellor, $therapy)->wherePending()->count())->toBe(1);
});

test('the daily offer cap still applies, counting offers closed when a therapy stops accepting them', function () {
    config(['counsellor.daily_offer_cap' => 2]);
    $client = User::factory()->adult()->create();
    $counsellor = oto_counsellor();
    $first = oto_therapy($client);

    oto_offer_over_http($counsellor, $first)->assertSuccessful();
    test()->actingAs($client)->patchJson(route('api.therapies.update', ['therapyId' => $first->id]), ['openToOffers' => false])->assertSuccessful();
    expect(oto_offers_from($counsellor, $first)->value('status'))->toBe(RequestStatusEnum::inconsequencial->value);

    oto_offer_over_http($counsellor, oto_therapy($client))->assertSuccessful();
    oto_offer_over_http($counsellor, oto_therapy($client))->assertStatus(422)->assertJsonPath('message', EnsureCounsellorOfferCapAction::REACHED);
});

test('an offer re-checks the rule under the therapy lock, so one racing a switch-off is refused', function () {
    $therapy = oto_therapy(User::factory()->adult()->create());
    $counsellor = oto_counsellor();
    // The copy the request loaded still says open; the row was switched off before the offer took the lock.
    Therapy::query()->whereKey($therapy->id)->update(['open_to_offers' => false]);

    expect(fn () => TherapyService::new()->sendAssistanceRequest(AssistTherapyDTO::new()->fromArray([
        'user' => $counsellor->user, 'therapy' => $therapy,
    ])))->toThrow(TherapyException::class, TherapyException::NOT_ALLOWED);

    expect($therapy->open_to_offers)->toBeTrue()
        ->and(oto_offers_from($counsellor, $therapy)->exists())->toBeFalse();
});

test('an anonymous therapy can be open to offers, and the offering counsellor still sees the client masked', function () {
    $client = User::factory()->adult()->create();
    $therapy = oto_therapy($client, ['anonymous' => true]);
    $counsellor = oto_counsellor();

    oto_offer_over_http($counsellor, $therapy)->assertSuccessful();
    $seen = oto_present(new RequestResource(oto_offers_from($counsellor, $therapy)->sole()), $counsellor->user);

    expect($seen['to'])->toBe(['id' => null, 'fullName' => ConstantsEnum::anonymousUserLabel->value, 'isUser' => true])
        ->and($seen['for'])->toBe(['id' => $therapy->id, 'name' => null, 'public' => false])
        ->and(json_encode($seen))->not->toContain($client->name)
        ->and(json_encode($seen))->not->toContain('A very private background story.');
});

// --- Setting it -------------------------------------------------------------------------------------------------------

function oto_create_body(array $overrides = []): array
{
    return array_merge([
        'name' => 'oto therapy', 'backgroundStory' => 'oto story', 'anonymous' => false, 'allowInPerson' => false,
        'public' => false, 'sessionType' => 'ONCE', 'maxSessions' => 1, 'paymentType' => 'PAID', 'per' => 'PER_THERAPY', 'amount' => 50,
        'currency' => config('currencies.supported')[0], 'openToOffers' => true, 'offersShowStory' => true,
    ], $overrides);
}

test('a client can create a private therapy open to offers, with the story shown or not', function () {
    $client = User::factory()->adult()->create();

    test()->actingAs($client)->postJson(route('api.therapies.create'), oto_create_body())->assertSuccessful();
    test()->actingAs($client)->postJson(route('api.therapies.create'), oto_create_body(['name' => 'oto plain', 'openToOffers' => null, 'offersShowStory' => null]))->assertSuccessful();

    $open = Therapy::query()->where('name', 'oto therapy')->sole();
    $plain = Therapy::query()->where('name', 'oto plain')->sole();
    expect($open->open_to_offers)->toBeTrue()->and($open->offers_show_story)->toBeTrue()
        ->and($plain->open_to_offers)->toBeFalse()->and($plain->offers_show_story)->toBeFalse();
});

test('a minor with an active guardian can open a therapy to offers, and the guardian is told', function () {
    Notification::fake();
    $minor = oto_minor();
    $guardian = oto_guardian_of($minor);
    $therapy = oto_therapy($minor, ['open_to_offers' => false]);

    test()->actingAs($minor)->patchJson(route('api.therapies.update', ['therapyId' => $therapy->id]), ['openToOffers' => true])->assertSuccessful();

    expect($therapy->fresh()->open_to_offers)->toBeTrue();
    Notification::assertSentTo($guardian, TherapyOpenedToOffersGuardianNotification::class);

    // Resending it unchanged tells nobody again.
    test()->actingAs($minor)->patchJson(route('api.therapies.update', ['therapyId' => $therapy->id]), ['openToOffers' => true, 'name' => 'Renamed'])->assertSuccessful();
    Notification::assertSentToTimes($guardian, TherapyOpenedToOffersGuardianNotification::class, 1);
});

test('creating a minor\'s therapy open to offers tells their guardian; an adult\'s tells nobody', function () {
    Notification::fake();
    $minor = oto_minor();

    test()->actingAs($minor)->postJson(route('api.therapies.create'), oto_create_body())->assertSuccessful();
    test()->actingAs(User::factory()->adult()->create())->postJson(route('api.therapies.create'), oto_create_body(['name' => 'oto adult']))->assertSuccessful();

    Notification::assertSentTo(oto_guardian_of($minor), TherapyOpenedToOffersGuardianNotification::class);
    Notification::assertSentTimes(TherapyOpenedToOffersGuardianNotification::class, 1);
});

test('a minor without an active guardian can\'t open a therapy to offers, on creation or update', function () {
    Notification::fake();
    $minor = oto_minor(withGuardian: false);

    // Creating any therapy is refused them already (EnsureCanCreateTherapyAction); the rule refuses it on its own too.
    test()->actingAs($minor)->postJson(route('api.therapies.create'), oto_create_body())->assertStatus(422);
    expect(fn () => EnsureCanOpenTherapyToOffersAction::new()->execute(CreateTherapyDTO::new()->fromArray(['user' => $minor, 'openToOffers' => true])))
        ->toThrow(TherapyCreationDataIsNotValidException::class, EnsureCanOpenTherapyToOffersAction::REFUSED);

    // Paused for the missing guardian: no setting changes at all.
    $therapy = oto_therapy($minor, ['open_to_offers' => false]);
    test()->actingAs($minor)->patchJson(route('api.therapies.update', ['therapyId' => $therapy->id]), ['openToOffers' => true])->assertStatus(403);

    expect(Therapy::query()->where('name', 'oto therapy')->exists())->toBeFalse()
        ->and($therapy->fresh()->open_to_offers)->toBeFalse();
    Notification::assertNothingSent();
});

test('a safeguarding exception lets a minor act without a guardian, but not open a therapy to offers', function () {
    $minor = oto_minor(withGuardian: false);
    $super = User::factory()->adult()->create();
    SafeguardingException::query()->create([
        'ward_id' => $minor->id, 'granted_by' => $super->id, 'reason' => 'oto reason',
        'starts_at' => now()->subDay(), 'ends_at' => now()->addDays(10),
    ]);
    $therapy = oto_therapy($minor, ['open_to_offers' => false]);

    test()->actingAs($minor)->patchJson(route('api.therapies.update', ['therapyId' => $therapy->id]), ['name' => 'Renamed'])->assertSuccessful();
    test()->actingAs($minor)->patchJson(route('api.therapies.update', ['therapyId' => $therapy->id]), ['openToOffers' => true])
        ->assertStatus(422)->assertJsonPath('message', EnsureCanOpenTherapyToOffersAction::REFUSED);

    expect($therapy->fresh()->open_to_offers)->toBeFalse();
});

test('an ended therapy or a help chat can\'t be opened to offers', function () {
    $client = User::factory()->adult()->create();
    $ended = oto_therapy($client, ['open_to_offers' => false, 'status' => TherapyStatusEnum::ended->value]);
    $help = oto_therapy($client, ['open_to_offers' => false, 'is_help_chat' => true]);

    test()->actingAs($client)->patchJson(route('api.therapies.update', ['therapyId' => $ended->id]), ['openToOffers' => true])->assertStatus(422);
    test()->actingAs($client)->patchJson(route('api.therapies.update', ['therapyId' => $help->id]), ['openToOffers' => true])->assertStatus(422);

    expect($ended->fresh()->open_to_offers)->toBeFalse()->and($help->fresh()->open_to_offers)->toBeFalse();

    // And the rule on its own, should either path ever be reached another way.
    foreach ([$ended, $help] as $therapy) {
        expect(fn () => EnsureCanOpenTherapyToOffersAction::new()->execute(CreateTherapyDTO::new()->fromArray(['user' => $client, 'therapy' => $therapy, 'openToOffers' => true])))
            ->toThrow(TherapyCreationDataIsNotValidException::class, EnsureCanOpenTherapyToOffersAction::REFUSED);
    }
});

// --- The guardian's off switch ----------------------------------------------------------------------------------------

test('a guardian can turn open to offers off, closing pending offers, and can never turn it on', function () {
    $minor = oto_minor();
    $guardian = oto_guardian_of($minor);
    $therapy = oto_therapy($minor);
    $offer = oto_offer(oto_counsellor(), $therapy);
    $route = route('therapies.open_to_offers.close', ['therapyId' => $therapy->id]);

    test()->actingAs($guardian)->patchJson($route, ['openToOffers' => true])->assertStatus(422);
    expect($therapy->fresh()->open_to_offers)->toBeTrue();

    test()->actingAs($guardian)->patchJson($route, ['openToOffers' => false])->assertSuccessful();
    expect($therapy->fresh()->open_to_offers)->toBeFalse()
        ->and($offer->fresh()->status)->toBe(RequestStatusEnum::inconsequencial->value);

    test()->actingAs($guardian)->patchJson($route, ['openToOffers' => true])->assertStatus(422);
    expect($therapy->fresh()->open_to_offers)->toBeFalse();
});

test('only an active guardian of the client may use the off switch; others get the generic refusal', function () {
    $minor = oto_minor();
    $therapy = oto_therapy($minor);
    $route = route('therapies.open_to_offers.close', ['therapyId' => $therapy->id]);

    foreach ([User::factory()->adult()->create(), oto_counsellor()->user, $minor] as $outsider) {
        test()->actingAs($outsider)->patchJson($route, ['openToOffers' => false])->assertStatus(422)->assertJsonPath('message', TherapyException::NOT_ALLOWED);
    }

    test()->actingAs(User::factory()->adult()->create())->patchJson(route('therapies.open_to_offers.close', ['therapyId' => 999999]), ['openToOffers' => false])
        ->assertStatus(422)->assertJsonPath('message', TherapyException::NOT_ALLOWED);
    expect($therapy->fresh()->open_to_offers)->toBeTrue();
});

// --- Closing offers ---------------------------------------------------------------------------------------------------

test('switching it off closes pending offers and leaves the client\'s invitations alone', function () {
    $client = User::factory()->adult()->create();
    $therapy = oto_therapy($client);
    $offer = oto_offer(oto_counsellor(), $therapy);
    $invitation = oto_invitation(oto_counsellor(), $therapy);
    $declined = tap(oto_offer(oto_counsellor(), $therapy))->update(['status' => RequestStatusEnum::rejected->value]);

    test()->actingAs($client)->patchJson(route('api.therapies.update', ['therapyId' => $therapy->id]), ['openToOffers' => false])->assertSuccessful();

    $offer->refresh();
    expect($offer->status)->toBe(RequestStatusEnum::inconsequencial->value)
        ->and($offer->responded_at)->not->toBeNull()
        ->and($offer->data)->toBe(['reason' => CloseOpenOffersOnTherapyAction::REASON])
        ->and($invitation->fresh()->status)->toBe(RequestStatusEnum::pending->value)
        ->and($declined->fresh()->status)->toBe(RequestStatusEnum::rejected->value);
});

test('making a public therapy private closes pending offers unless it is open to offers', function () {
    $client = User::factory()->adult()->create();
    $closing = oto_therapy($client, ['public' => true, 'open_to_offers' => false]);
    $staying = oto_therapy($client, ['public' => true, 'open_to_offers' => true]);
    $closed = oto_offer(oto_counsellor(), $closing);
    $kept = oto_offer(oto_counsellor(), $staying);

    foreach ([$closing, $staying] as $therapy) {
        test()->actingAs($client)->patchJson(route('api.therapies.update', ['therapyId' => $therapy->id]), ['public' => false])->assertSuccessful();
    }

    expect($closed->fresh()->status)->toBe(RequestStatusEnum::inconsequencial->value)
        ->and($kept->fresh()->status)->toBe(RequestStatusEnum::pending->value);
});

test('an update that leaves it accepting offers closes nothing, and no notification is sent', function () {
    Notification::fake();
    $client = User::factory()->adult()->create();
    $therapy = oto_therapy($client);
    $offer = oto_offer(oto_counsellor(), $therapy);

    test()->actingAs($client)->patchJson(route('api.therapies.update', ['therapyId' => $therapy->id]), ['name' => 'New name', 'offersShowStory' => true])->assertSuccessful();

    expect($offer->fresh()->status)->toBe(RequestStatusEnum::pending->value)
        ->and($therapy->fresh()->offers_show_story)->toBeTrue();
    Notification::assertNothingSent();
});

// --- The card ---------------------------------------------------------------------------------------------------------

function oto_cards(Counsellor $counsellor, array $therapies): array
{
    $rows = PreloadTherapyListAction::new()->execute(Therapy::query()->whereKey(collect($therapies)->pluck('id'))->orderBy('id')->get());

    DB::flushQueryLog();
    DB::enableQueryLog();
    ResolveTherapyCardStateAction::new()->execute($rows, User::query()->find($counsellor->user_id));
    $queries = count(DB::getQueryLog());
    DB::disableQueryLog();

    return [$rows->map(fn (Therapy $therapy) => $therapy->viewerCard['action'])->all(), $queries];
}

test('the card offers on a private therapy open to offers and shows view otherwise', function () {
    $client = User::factory()->adult()->create();
    $counsellor = oto_counsellor();

    [$actions] = oto_cards($counsellor, [
        oto_therapy($client),
        oto_therapy($client, ['open_to_offers' => false]),
        oto_therapy(oto_minor(withGuardian: false)),
        oto_therapy($client, ['status' => TherapyStatusEnum::ended->value]),
    ]);

    expect($actions)->toBe(['offer', 'view', 'view', 'view']);
});

test('the card resolves minor clients\' guardian cover with a constant number of queries', function () {
    $counsellor = oto_counsellor();

    [$one, $queriesForOne] = oto_cards($counsellor, [oto_therapy(oto_minor())]);
    [$four, $queriesForFour] = oto_cards($counsellor, [oto_therapy(oto_minor()), oto_therapy(oto_minor()), oto_therapy(oto_minor(withGuardian: false)), oto_therapy(oto_minor())]);

    expect($one)->toBe(['offer'])
        ->and($four)->toBe(['offer', 'offer', 'view', 'offer'])
        ->and($queriesForFour)->toBe($queriesForOne);
});

// --- Who sees the settings --------------------------------------------------------------------------------------------

test('only the client, and an active guardian while it is on, see the offer settings', function () {
    $minor = oto_minor();
    $therapy = oto_therapy($minor, ['offers_show_story' => true]);
    $offering = oto_counsellor();
    oto_offer($offering, $therapy);

    $client = oto_present(new TherapyResource($therapy), $minor);
    $guardian = oto_present(new TherapyResource($therapy), oto_guardian_of($minor));

    expect($client)->toMatchArray(['openToOffers' => true, 'offersShowStory' => true])
        ->and($guardian)->toMatchArray(['openToOffers' => true, 'offersShowStory' => true])
        ->and(oto_present(new TherapyResource($therapy), $offering->user))->not->toHaveKey('openToOffers')
        ->and(oto_present(new TherapyResource($therapy), User::factory()->adult()->create()))->not->toHaveKey('openToOffers')
        ->and($therapy->toArray())->not->toHaveKey('open_to_offers');

    // Review L4/D6: an active guardian of a minor client sees them whether on or off (their switches), with the block.
    $therapy->update(['open_to_offers' => false, 'offers_closed_by_guardian_at' => now()]);
    expect(oto_present(new TherapyResource($therapy->fresh()), oto_guardian_of($minor)))->toMatchArray(['openToOffers' => false, 'offersClosedByGuardian' => true])
        ->and(oto_present(new TherapyResource($therapy->fresh()), $minor))->toMatchArray(['openToOffers' => false, 'offersClosedByGuardian' => true]);

    // Once the client is an adult, a guardian on record no longer gets them, and the block no longer counts.
    $minor->update(['dob' => now()->subYears(19)->toDateString()]);
    $adultTherapy = Therapy::query()->find($therapy->id);
    expect(oto_present(new TherapyResource($adultTherapy), oto_guardian_of($minor)))->not->toHaveKey('openToOffers')
        ->and(oto_present(new TherapyResource($adultTherapy), $minor))->toMatchArray(['offersClosedByGuardian' => false]);
});

// --- The list scope (SCRUM-501) ---------------------------------------------------------------------------------------

test('the open-to-offers scope lists exactly the private therapies the predicate accepts', function () {
    $counsellor = oto_counsellor();
    $adult = User::factory()->adult()->create();
    $therapies = [
        $open = oto_therapy($adult),
        oto_therapy($adult, ['open_to_offers' => false]),
        oto_therapy($adult, ['public' => true]),
        oto_therapy($adult, ['status' => TherapyStatusEnum::ended->value]),
        oto_therapy($adult, ['is_help_chat' => true]),
        oto_therapy($adult, ['counsellor_id' => oto_counsellor()->id]),
        $guarded = oto_therapy(oto_minor()),
        oto_therapy(oto_minor(withGuardian: false)),
        // Review should-fix 1: the counsellor's own therapy, no date of birth, turning 18 today, an administrator minor,
        // a minor under a safeguarding exception (no guardian), and the counsellor's own ward (review I3).
        oto_therapy($counsellor->user),
        oto_therapy(User::factory()->create(['dob' => null])),
        $eighteenToday = oto_therapy(User::factory()->create(['dob' => now()->subYearsNoOverflow(18)->toDateString()])),
        oto_therapy(User::factory()->create(['dob' => now()->subYearsNoOverflow(18)->addDay()->toDateString()])),
        oto_therapy(tap(oto_minor(withGuardian: false), fn (User $minor) => Administrator::factory()->create(['user_id' => $minor->id, 'type' => AdministratorTypeEnum::normal->value]))),
        oto_therapy(tap(oto_minor(withGuardian: false), fn (User $minor) => SafeguardingException::query()->create([
            'ward_id' => $minor->id, 'granted_by' => User::factory()->adult()->create()->id, 'reason' => 'oto reason',
            'starts_at' => now()->subDay(), 'ends_at' => now()->addDays(10),
        ]))),
        oto_therapy(tap(oto_minor(withGuardian: false), fn (User $ward) => Guardianship::query()->create(['guardian_id' => $counsellor->user_id, 'ward_id' => $ward->id]))),
    ];

    $listed = Therapy::query()->openToOffersFor($counsellor)->pluck('id')->sort()->values()->all();

    // SCRUM-589: an administrator with an under-18 date of birth and no guardian has no guardian cover, like any minor.
    expect($listed)->toBe(collect([$open->id, $guarded->id, $eighteenToday->id])->sort()->values()->all())
        ->and(Therapy::query()->openToOffersFor(Counsellor::factory()->unverified()->create(['user_id' => User::factory()->adult()->create()->id]))->exists())->toBeFalse();

    // Public ones aside (publicForOutsider lists those), the scope and the predicate agree -- no gap left.
    $suspended = oto_counsellor();
    $report = Report::factory()->create(['addedby_id' => $adult->id, 'addedby_type' => User::class, 'reportable_id' => $suspended->user_id, 'reportable_type' => User::class]);
    Suspension::query()->create(['user_id' => $suspended->user_id, 'report_id' => $report->id, 'scope' => 'counsellor', 'starts_at' => now()->subMinute(), 'public_reason' => 'Conduct']);
    expect(Therapy::query()->openToOffersFor($suspended)->exists())->toBeFalse()
        ->and($open->fresh()->acceptsOffersFrom($suspended->fresh()))->toBeFalse();

    foreach ($therapies as $therapy) {
        if (! $therapy->public) {
            expect($therapy->fresh()->acceptsOffersFrom($counsellor))->toBe(in_array($therapy->id, $listed, true));
        }
    }
});

test('the seeded private therapies are in the states the docs describe', function () {
    (new DatabaseSeeder)->createOpenToOffersDemoData(User::factory()->adult()->create(), fn (string $username, string $first, array $extra = []) => User::factory()->adult()->create(['username' => $username, ...$extra]));
    $counsellor = oto_counsellor();
    $named = fn (string $name) => Therapy::query()->where('name', $name)->sole();
    $minor = User::query()->where('username', 'discovery_demo_minor')->sole();

    expect($named('Discovery Demo Therapy (open to offers)')->acceptsOffersFrom($counsellor))->toBeTrue()
        ->and($named('Discovery Demo Therapy (private, not open)')->acceptsOffersFrom($counsellor))->toBeFalse()
        ->and($named('Discovery Demo Minor Therapy (open to offers)')->acceptsOffersFrom($counsellor))->toBeTrue()
        ->and($named('Discovery Demo Minor Therapy (offers off by guardian)')->offersBlockedByGuardian())->toBeTrue()
        ->and(User::query()->where('username', 'discovery_demo_guardian')->sole()->isActiveGuardianOf($minor))->toBeTrue();
});

// --- Review fixes -----------------------------------------------------------------------------------------------------

function oto_update(User $as, Therapy $therapy, array $body)
{
    return test()->actingAs($as)->patchJson(route('api.therapies.update', ['therapyId' => $therapy->id]), $body);
}

test('D6: a guardian\'s off sticks -- the minor can\'t turn offers or the story back on until the guardian allows it', function () {
    Notification::fake();
    $minor = oto_minor();
    $guardian = oto_guardian_of($minor);
    $therapy = oto_therapy($minor);

    test()->actingAs($guardian)->patchJson(route('therapies.open_to_offers.close', ['therapyId' => $therapy->id]), ['openToOffers' => false])->assertSuccessful();
    expect($therapy->fresh()->offers_closed_by_guardian_at)->not->toBeNull();

    oto_update($minor, $therapy, ['openToOffers' => true])->assertStatus(422)->assertJsonPath('message', EnsureCanOpenTherapyToOffersAction::BLOCKED_BY_GUARDIAN);
    oto_update($minor, $therapy, ['offersShowStory' => true])->assertStatus(422)->assertJsonPath('message', EnsureCanOpenTherapyToOffersAction::BLOCKED_BY_GUARDIAN);
    // Other settings still change.
    oto_update($minor, $therapy, ['name' => 'Renamed'])->assertSuccessful();

    // Lifting the block turns nothing on; the minor may then, and the guardian is told.
    test()->actingAs($guardian)->deleteJson(route('therapies.open_to_offers.allow', ['therapyId' => $therapy->id]))->assertSuccessful();
    $therapy->refresh();
    expect($therapy->offers_closed_by_guardian_at)->toBeNull()->and($therapy->open_to_offers)->toBeFalse();
    Notification::assertNothingSent();

    oto_update($minor, $therapy, ['openToOffers' => true])->assertSuccessful();
    expect($therapy->fresh()->open_to_offers)->toBeTrue();
    Notification::assertSentTo($guardian, TherapyOpenedToOffersGuardianNotification::class);
});

test('D6: the guardian can switch the story off alone, which blocks too; only an active guardian of a minor may lift it', function () {
    $minor = oto_minor();
    $guardian = oto_guardian_of($minor);
    $therapy = oto_therapy($minor, ['offers_show_story' => true]);
    $close = route('therapies.open_to_offers.close', ['therapyId' => $therapy->id]);
    $allow = route('therapies.open_to_offers.allow', ['therapyId' => $therapy->id]);

    test()->actingAs($guardian)->patchJson($close, ['offersShowStory' => true])->assertStatus(422);
    test()->actingAs($guardian)->patchJson($close, [])->assertStatus(422);
    test()->actingAs($guardian)->patchJson($close, ['offersShowStory' => false])->assertSuccessful();

    $therapy->refresh();
    expect($therapy->offers_show_story)->toBeFalse()->and($therapy->open_to_offers)->toBeTrue()->and($therapy->offersBlockedByGuardian())->toBeTrue();

    foreach ([$minor, User::factory()->adult()->create(), oto_counsellor()->user] as $outsider) {
        test()->actingAs($outsider)->deleteJson($allow)->assertStatus(422)->assertJsonPath('message', TherapyException::NOT_ALLOWED);
    }
    expect($therapy->fresh()->offersBlockedByGuardian())->toBeTrue();
});

test('D6 and L4: the block, and the guardian\'s switches, count only while the client is a minor', function () {
    $client = oto_minor();
    $guardian = oto_guardian_of($client);
    $therapy = oto_therapy($client, ['open_to_offers' => false, 'offers_closed_by_guardian_at' => now()]);
    $client->update(['dob' => now()->subYears(19)->toDateString()]);

    test()->actingAs($guardian)->patchJson(route('therapies.open_to_offers.close', ['therapyId' => $therapy->id]), ['openToOffers' => false])
        ->assertStatus(422)->assertJsonPath('message', TherapyException::NOT_ALLOWED);
    oto_update($client->fresh(), $therapy, ['openToOffers' => true])->assertSuccessful();
    expect($therapy->fresh()->open_to_offers)->toBeTrue();
});

test('M2: only the client turns the settings on; an administrator may only turn them off', function () {
    $client = User::factory()->adult()->create();
    $admin = User::factory()->adult()->create();
    Administrator::factory()->create(['user_id' => $admin->id, 'type' => AdministratorTypeEnum::normal->value]);
    $closed = oto_therapy($client, ['open_to_offers' => false]);
    $open = oto_therapy($client, ['offers_show_story' => true]);
    $offer = oto_offer(oto_counsellor(), $open);

    oto_update($admin, $closed, ['openToOffers' => true])->assertStatus(422)->assertJsonPath('message', TherapyException::NOT_ALLOWED);
    oto_update($admin, $closed, ['offersShowStory' => true])->assertStatus(422)->assertJsonPath('message', TherapyException::NOT_ALLOWED);
    expect($closed->fresh()->open_to_offers)->toBeFalse()->and($closed->fresh()->offers_show_story)->toBeFalse();

    oto_update($admin, $open, ['openToOffers' => false, 'offersShowStory' => false])->assertSuccessful();
    expect($open->fresh()->open_to_offers)->toBeFalse()
        ->and($open->fresh()->offers_show_story)->toBeFalse()
        ->and($offer->fresh()->status)->toBe(RequestStatusEnum::inconsequencial->value);
});

test('M1: losing the last active guardian switches offers off; restoring or re-linking one leaves them off', function () {
    Notification::fake();
    $minor = oto_minor();
    $guardian = oto_guardian_of($minor);
    $therapy = oto_therapy($minor, ['offers_show_story' => true]);
    $offer = oto_offer(oto_counsellor(), $therapy);
    $invitation = oto_invitation(oto_counsellor(), $therapy);

    RemoveGuardianFromWardAction::new()->execute($guardian, $minor, RemoveGuardianFromWardAction::GUARDIANSHIP_REMOVED);

    $therapy->refresh();
    expect($therapy->open_to_offers)->toBeFalse()
        ->and($therapy->offers_show_story)->toBeFalse()
        ->and($therapy->offers_closed_by_guardian_at)->toBeNull()
        ->and($offer->fresh()->status)->toBe(RequestStatusEnum::inconsequencial->value)
        ->and($invitation->fresh()->status)->toBe(RequestStatusEnum::pending->value);

    // Restored, then a new guardian linked: still off.
    Guardianship::query()->create(['guardian_id' => $guardian->id, 'ward_id' => $minor->id]);
    $newGuardian = User::factory()->adult()->create();
    Guardianship::query()->create(['guardian_id' => $newGuardian->id, 'ward_id' => $minor->id]);
    expect($therapy->fresh()->open_to_offers)->toBeFalse();

    // The minor turns it on again, and the new guardian is told then.
    oto_update(User::query()->find($minor->id), $therapy, ['openToOffers' => true])->assertSuccessful();
    Notification::assertSentTo($newGuardian, TherapyOpenedToOffersGuardianNotification::class);
});

test('M1: a date-of-birth correction that makes the client a minor without a guardian switches offers off', function () {
    $client = User::factory()->adult()->create();
    $therapy = oto_therapy($client);

    HandleGuardianLossAction::new()->around($client, HandleGuardianLossAction::DOB_CHANGED, fn () => $client->update(['dob' => now()->subYears(15)->toDateString()]));

    expect($therapy->fresh()->open_to_offers)->toBeFalse();
});

test('I1: a minor under a safeguarding exception (no guardian) is not offered on', function () {
    $minor = oto_minor(withGuardian: false);
    SafeguardingException::query()->create([
        'ward_id' => $minor->id, 'granted_by' => User::factory()->adult()->create()->id, 'reason' => 'oto reason',
        'starts_at' => now()->subDay(), 'ends_at' => now()->addDays(10),
    ]);
    $therapy = oto_therapy($minor);
    $counsellor = oto_counsellor();

    expect($minor->isPausedForMissingGuardian())->toBeFalse();
    oto_offer_over_http($counsellor, $therapy)->assertStatus(422)->assertJsonPath('message', TherapyException::NOT_ALLOWED);
    expect(oto_offers_from($counsellor, $therapy)->exists())->toBeFalse();
});

test('I3: a counsellor who is a guardian of the client can\'t offer', function () {
    $minor = oto_minor();
    $counsellor = oto_counsellor();
    Guardianship::query()->create(['guardian_id' => $counsellor->user_id, 'ward_id' => $minor->id]);
    $therapy = oto_therapy($minor);

    oto_offer_over_http($counsellor, $therapy)->assertStatus(422)->assertJsonPath('message', TherapyException::NOT_ALLOWED);
    expect(Therapy::query()->openToOffersFor($counsellor)->whereKey($therapy->id)->exists())->toBeFalse();
});

test('L1: on 29 February someone born on 1 March eighteen years before is still a minor, in SQL as in PHP', function () {
    $this->travelTo(Carbon\Carbon::parse('2028-02-29 12:00:00'));
    $client = User::factory()->create(['dob' => '2010-03-01']);
    $notYetAdultGuardian = User::factory()->create(['dob' => '2010-03-01']);
    Guardianship::query()->create(['guardian_id' => $notYetAdultGuardian->id, 'ward_id' => $client->id]);
    $therapy = oto_therapy($client);
    $counsellor = oto_counsellor();

    expect($client->isAdult())->toBeFalse()
        ->and(User::query()->whereKey($client->id)->whereAdult()->exists())->toBeFalse()
        ->and(User::query()->whereKey($client->id)->whereNotAdult()->exists())->toBeTrue()
        ->and($client->activeGuardianships()->exists())->toBeFalse()
        ->and($therapy->acceptsOffersFrom($counsellor))->toBeFalse()
        ->and(Therapy::query()->openToOffersFor($counsellor)->whereKey($therapy->id)->exists())->toBeFalse();

    $born28th = User::factory()->create(['dob' => '2010-02-28']);
    expect($born28th->isAdult())->toBeTrue()
        ->and(User::query()->whereKey($born28th->id)->whereAdult()->exists())->toBeTrue();
});

test('L5 and nit 3: guardians are told when it starts to matter -- not for a public therapy, and on turning the story on', function () {
    Notification::fake();
    $minor = oto_minor();
    $guardian = oto_guardian_of($minor);
    $public = oto_therapy($minor, ['public' => true, 'open_to_offers' => false, 'payment_type' => 'FREE', 'payment_data' => null]);
    $open = oto_therapy($minor);

    // Stored on a public therapy: nothing yet.
    oto_update($minor, $public, ['openToOffers' => true])->assertSuccessful();
    Notification::assertNothingSent();

    // The story turned on while privately open: told, with the story.
    oto_update($minor, $open, ['offersShowStory' => true])->assertSuccessful();
    Notification::assertSentTo($guardian, TherapyOpenedToOffersGuardianNotification::class, fn ($notification) => $notification->toArray($guardian)['shows_story'] === true);
    Notification::assertSentToTimes($guardian, TherapyOpenedToOffersGuardianNotification::class, 1);
});

test('nit 3: a therapy that already has a counsellor can\'t be opened to offers', function () {
    $client = User::factory()->adult()->create();
    $therapy = oto_therapy($client, ['open_to_offers' => false, 'counsellor_id' => oto_counsellor()->id, 'status' => TherapyStatusEnum::in_session->value]);

    oto_update($client, $therapy, ['openToOffers' => true])->assertStatus(422)->assertJsonPath('message', EnsureCanOpenTherapyToOffersAction::REFUSED);
});

test('nit 7: ending a therapy closes pending offers, and leaves invitations alone', function () {
    $client = User::factory()->adult()->create();
    $therapy = oto_therapy($client);
    $offer = oto_offer(oto_counsellor(), $therapy);
    $invitation = oto_invitation(oto_counsellor(), $therapy);

    EndTherapyAction::new()->execute(CreateTherapyDTO::new()->fromArray(['user' => $client, 'therapy' => $therapy]));

    expect($therapy->fresh()->status)->toBe(TherapyStatusEnum::ended->value)
        ->and($offer->fresh()->status)->toBe(RequestStatusEnum::inconsequencial->value)
        ->and($invitation->fresh()->status)->toBe(RequestStatusEnum::pending->value);
});

test('nit 1: primeGuardianCover primes every instance, the same person loaded twice included', function () {
    $minor = oto_minor();
    $first = User::query()->find($minor->id);
    $second = User::query()->find($minor->id);

    User::primeGuardianCover([$first, $second]);

    DB::flushQueryLog();
    DB::enableQueryLog();
    expect($first->lacksGuardianCover())->toBeFalse()->and($second->lacksGuardianCover())->toBeFalse();
    expect(DB::getQueryLog())->toBe([]);
    DB::disableQueryLog();
});

// --- D7 and the security re-check -------------------------------------------------------------------------------------

test('D7: the guardian blocks a public therapy -- offers refused, pending ones closed, card shows view', function () {
    $minor = oto_minor();
    $guardian = oto_guardian_of($minor);
    $therapy = oto_therapy($minor, ['public' => true, 'open_to_offers' => false, 'payment_type' => 'FREE', 'payment_data' => null]);
    $counsellor = oto_counsellor();
    $offer = oto_offer(oto_counsellor(), $therapy);
    $invitation = oto_invitation(oto_counsellor(), $therapy);

    [$before] = oto_cards($counsellor, [$therapy]);
    expect($before)->toBe(['offer']);

    test()->actingAs($guardian)->patchJson(route('therapies.open_to_offers.close', ['therapyId' => $therapy->id]), ['openToOffers' => false])->assertSuccessful();

    expect($offer->fresh()->status)->toBe(RequestStatusEnum::inconsequencial->value)
        ->and($invitation->fresh()->status)->toBe(RequestStatusEnum::pending->value)
        ->and((bool) $therapy->fresh()->public)->toBeTrue()
        ->and($therapy->fresh()->acceptsOffersFrom($counsellor))->toBeFalse();
    oto_offer_over_http($counsellor, $therapy)->assertStatus(422)->assertJsonPath('message', TherapyException::NOT_ALLOWED);
    [$blocked] = oto_cards($counsellor, [$therapy]);
    expect($blocked)->toBe(['view']);

    // Lifting the block restores offers on the public therapy; nothing else is turned on.
    test()->actingAs($guardian)->deleteJson(route('therapies.open_to_offers.allow', ['therapyId' => $therapy->id]))->assertSuccessful();
    expect($therapy->fresh()->open_to_offers)->toBeFalse();
    oto_offer_over_http($counsellor, $therapy)->assertSuccessful();
    [$after] = oto_cards(oto_counsellor(), [$therapy]);
    expect($after)->toBe(['offer']);
});

test('D7: the minor can\'t make a therapy public while the guardian\'s block stands', function () {
    $minor = oto_minor();
    $guardian = oto_guardian_of($minor);
    $therapy = oto_therapy($minor, ['open_to_offers' => false, 'payment_type' => 'FREE', 'payment_data' => null, 'offers_closed_by_guardian_at' => now()]);

    oto_update($minor, $therapy, ['public' => true])->assertStatus(422)->assertJsonPath('message', EnsureCanOpenTherapyToOffersAction::BLOCKED_BY_GUARDIAN);
    expect((bool) $therapy->fresh()->public)->toBeFalse();

    test()->actingAs($guardian)->deleteJson(route('therapies.open_to_offers.allow', ['therapyId' => $therapy->id]))->assertSuccessful();
    oto_update($minor, $therapy, ['public' => true])->assertSuccessful();
    expect((bool) $therapy->fresh()->public)->toBeTrue();
});

test('D7: a blocked private therapy left open (only the story switched off) is not listed', function () {
    $therapy = oto_therapy(oto_minor(), ['offers_closed_by_guardian_at' => now()]);
    $counsellor = oto_counsellor();

    expect($therapy->acceptsOffersFrom($counsellor))->toBeFalse()
        ->and(Therapy::query()->openToOffersFor($counsellor)->whereKey($therapy->id)->exists())->toBeFalse();
});

test('L-A: a minor under a safeguarding exception (no guardian) can\'t accept a counsellor\'s offer', function () {
    $minor = oto_minor(withGuardian: false);
    SafeguardingException::query()->create([
        'ward_id' => $minor->id, 'granted_by' => User::factory()->adult()->create()->id, 'reason' => 'oto reason',
        'starts_at' => now()->subDay(), 'ends_at' => now()->addDays(10),
    ]);
    $therapy = oto_therapy($minor);
    $offer = oto_offer(oto_counsellor(), $therapy);

    test()->actingAs($minor)->postJson(route('requests.respond', ['requestId' => $offer->id]), ['response' => 'accepted'])
        ->assertStatus(422)->assertJsonPath('error', TherapyException::NOT_ALLOWED);

    expect($offer->fresh()->status)->toBe(RequestStatusEnum::pending->value)
        ->and($therapy->fresh()->counsellor_id)->toBeNull();

    // With an active guardian the same acceptance goes through.
    Guardianship::query()->create(['guardian_id' => User::factory()->adult()->create()->id, 'ward_id' => $minor->id]);
    test()->actingAs(User::query()->find($minor->id))->postJson(route('requests.respond', ['requestId' => $offer->id]), ['response' => 'accepted'])->assertSuccessful();
    expect($therapy->fresh()->counsellor_id)->not->toBeNull();
});

// SCRUM-591: a price typed with a thousands comma is the same price.
test('a therapy price typed as "1,500.50" is saved as 1500.50', function () {
    $client = User::factory()->adult()->create();

    test()->actingAs($client)->postJson(route('api.therapies.create'), oto_create_body(['amount' => '1,500.50']))->assertSuccessful();

    $amount = Therapy::query()->where('name', 'oto therapy')->sole()->payment_data['amount'];
    // Review: stored as a number, as amounts always were -- never a JSON string.
    expect($amount)->not->toBeString()->and((float) $amount)->toBe(1500.5);
});
