<?php

use App\Models\User;
use App\Support\Locales;
use Illuminate\Support\Facades\App;

// SCRUM-485 (TT-9.3g): the "Display language" setting on the profile, the guest footer switcher (both POST /locale),
// and the one-time offer to switch to the browser's language (the `localeOffer` prop, worded in that language).

function dltEnable(string ...$locales): void
{
    config()->set('locales.enabled', ['en', ...$locales]);
}

function dltUser(?string $locale = null): User
{
    $user = User::factory()->adult()->create();
    $user->forceFill(['locale' => $locale])->save();

    return $user->fresh();
}

// The shared props a page got.
function dltProps($test, string $uri = '/about', array $headers = []): array
{
    $props = [];
    $test->withHeaders($headers)->get($uri)->assertOk()->assertInertia(function ($page) use (&$props) {
        $props = $page->toArray()['props'];
    });

    return $props;
}

// A browser set to French first.
function dltFrenchBrowser(): array
{
    return ['Accept-Language' => 'fr-FR,fr;q=0.9,en;q=0.8'];
}

// --- the setting and the switcher ---

test('the profile page lists only English while it is the only language enabled -- the setting stays hidden', function () {
    $props = dltProps($this->actingAs(dltUser()), route('profile.show'));

    expect(array_column($props['supportedLocales'], 'code'))->toBe(['en']);
});

test('the profile page lists the enabled languages, each named in itself', function () {
    dltEnable('tw', 'fr');

    $props = dltProps($this->actingAs(dltUser()), route('profile.show'));

    expect(array_map(fn ($option) => [$option['code'], $option['label']], $props['supportedLocales']))
        ->toBe([['en', 'English'], ['tw', 'Twi'], ['fr', 'Français']]);
});

test('saving the display language keeps it on the account and in this browser, and the next page is in it -- no signing out', function () {
    dltEnable('fr');
    $user = dltUser();

    $this->actingAs($user)->postJson(route('locale.update'), ['locale' => 'fr'])
        ->assertOk()
        ->assertCookie(Locales::COOKIE, 'fr');

    expect($user->fresh()->locale)->toBe('fr');

    // The page reloads (switchLocale): same session, now French, <html lang> too.
    App::setLocale('en');
    $response = $this->actingAs($user->fresh())->get('/about')->assertOk();
    $response->assertSee('<html lang="fr">', false);
    expect(dltProps($this->actingAs($user->fresh()))['locale'])->toBe('fr');
});

test('switching back to English is saved too', function () {
    dltEnable('fr');
    $user = dltUser('fr');

    $this->actingAs($user)->postJson(route('locale.update'), ['locale' => 'en'])->assertOk()->assertCookie(Locales::COOKIE, 'en');

    expect($user->fresh()->locale)->toBe('en');
});

test("a guest's footer switcher saves the language in this browser's cookie only", function () {
    dltEnable('fr');
    $usersBefore = User::query()->whereNotNull('locale')->count();

    $this->postJson(route('locale.update'), ['locale' => 'fr'])->assertOk()->assertCookie(Locales::COOKIE, 'fr');

    expect(User::query()->whereNotNull('locale')->count())->toBe($usersBefore);
    expect(dltProps($this->withCookie(Locales::COOKIE, 'fr'))['locale'])->toBe('fr');
});

test('a language that is not enabled is refused -- nothing saved, no cookie', function () {
    dltEnable('tw');
    $user = dltUser();

    $this->actingAs($user)->postJson(route('locale.update'), ['locale' => 'fr'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('locale')
        ->assertCookieMissing(Locales::COOKIE);

    expect($user->fresh()->locale)->toBeNull();
});

// --- the one-time offer ---

test('a guest whose browser asks for an enabled language gets the offer, named in itself', function () {
    dltEnable('fr');

    $props = dltProps($this, '/about', dltFrenchBrowser());

    expect($props['suggestedLocale'])->toBe('fr')
        ->and($props['locale'])->toBe('en')
        // No French lines exist yet (TT-9.3h): the wording falls back to English (so the bar is tagged English), the
        // language's name is its own.
        ->and($props['localeOffer'])->toBe([
            'locale' => 'fr',
            'lang' => 'en',
            'label' => 'Language suggestion',
            'question' => 'Would you like to use TalkTherapy in Français?',
            'switch' => 'Switch',
            'keep' => 'Keep English',
            'failed' => "We couldn't change the language. Please try again.",
        ]);
});

test("the offer is worded in the browser's language, while the page stays English", function () {
    dltEnable('fr');
    app('translator')->addLines([
        'common.locale.offer.question' => 'Voulez-vous utiliser TalkTherapy en :language ?',
        'common.locale.offer.switch' => 'Changer',
        'common.locale.offer.keep' => "Garder l'anglais",
    ], 'fr');

    $props = dltProps($this, '/about', dltFrenchBrowser());

    expect($props['locale'])->toBe('en')
        ->and($props['localeOffer']['question'])->toBe('Voulez-vous utiliser TalkTherapy en Français ?')
        ->and($props['localeOffer']['switch'])->toBe('Changer')
        ->and($props['localeOffer']['keep'])->toBe("Garder l'anglais")
        ->and($props['localeOffer']['label'])->toBe('Language suggestion')
        // Its text is French now, so the bar is tagged French.
        ->and($props['localeOffer']['lang'])->toBe('fr');
});

test('a Twi browser is offered Twi, tagged for the browser as `ak` once the Twi lines exist', function () {
    dltEnable('tw');

    $offer = dltProps($this, '/about', ['Accept-Language' => 'ak'])['localeOffer'];
    expect($offer['locale'])->toBe('tw')->and($offer['lang'])->toBe('en')->and($offer['question'])->toContain('Twi');

    app('translator')->addLines(['common.locale.offer.question' => 'Wopɛ sɛ wode TalkTherapy di dwuma wɔ :language mu?'], 'tw');

    $offer = dltProps($this, '/about', ['Accept-Language' => 'ak'])['localeOffer'];
    expect($offer['lang'])->toBe('ak')->and($offer['question'])->toContain('Twi');
});

test('a signed-in account with no saved language gets the offer too', function () {
    dltEnable('fr');

    expect(dltProps($this->actingAs(dltUser()), '/about', dltFrenchBrowser())['localeOffer']['locale'])->toBe('fr');
});

test('no offer: English only enabled, an English browser, a language not on offer, or one already chosen', function () {
    // While English is the only language enabled (today's default).
    expect(dltProps($this, '/about', dltFrenchBrowser())['localeOffer'])->toBeNull();

    dltEnable('fr');

    // An English browser, or one asking for a language that isn't enabled.
    expect(dltProps($this, '/about', ['Accept-Language' => 'en-GB,fr;q=0.9'])['localeOffer'])->toBeNull()
        ->and(dltProps($this, '/about', ['Accept-Language' => 'tw'])['localeOffer'])->toBeNull();

    // This browser chose (English included).
    expect(dltProps($this->withCookie(Locales::COOKIE, 'en'), '/about', dltFrenchBrowser())['localeOffer'])->toBeNull();
});

test('no offer for an account with a saved language, English included', function (string $saved) {
    dltEnable('fr');

    $props = dltProps($this->actingAs(dltUser($saved)), '/about', dltFrenchBrowser());

    expect($props['suggestedLocale'])->toBeNull()->and($props['localeOffer'])->toBeNull();
})->with(['en', 'fr']);

test('Locales::offer() never offers English or a language that is not enabled', function () {
    dltEnable('fr');

    expect(Locales::offer(null))->toBeNull()
        ->and(Locales::offer('en'))->toBeNull()
        ->and(Locales::offer('tw'))->toBeNull()
        ->and(Locales::offer('de'))->toBeNull()
        ->and(Locales::offer('fr')['locale'])->toBe('fr');
});

test("signing out forgets the chosen language but leaves the offer's answer alone, so this device is never asked again", function () {
    dltEnable('fr');
    $user = dltUser('fr');

    $response = $this->actingAs($user)
        ->withCookie(Locales::COOKIE, 'fr')
        ->withUnencryptedCookie('tt_locale_offer', '1')
        ->post('/logout');

    $queued = collect($response->headers->getCookies())->keyBy(fn ($cookie) => $cookie->getName());

    // tt_locale is expired...
    $response->assertCookieExpired(Locales::COOKIE);
    // ...and tt_locale_offer isn't touched at all: neither expired nor rewritten.
    expect($queued->has(Locales::COOKIE))->toBeTrue()
        ->and($queued->has('tt_locale_offer'))->toBeFalse();
});
