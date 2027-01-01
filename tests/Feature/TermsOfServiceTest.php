<?php

use App\Actions\User\ExportYourDataAction;
use App\Actions\User\GetYourDataAction;
use App\Enums\AdministratorTypeEnum;
use App\Enums\SettingsEnum;
use App\Http\Middleware\RequireTermsAcceptance;
use App\Models\Counsellor;
use App\Models\PlatformSetting;
use App\Models\Report;
use App\Models\Suspension;
use App\Models\TermsAcceptance;
use App\Models\User;
use App\Support\ClientAddress;
use App\Support\RestrictedAccountRoutes;
use App\Support\TermsOfService;
use App\Support\TherapyPrice;
use Database\Seeders\TermsOfServiceDemoSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;

// SCRUM-586: the Terms of service page, agreeing to it at sign-up, and asking everyone else once (RequireTermsAcceptance).
// Helpers are file-local and tos-prefixed (--parallel).

beforeEach(function () {
    config(['legal.terms_version' => '1', 'legal.terms_effective' => '2027-01-01']);
    RateLimiter::clear('registrations:'.ClientAddress::key('127.0.0.1'));
});

function tosPending(): User
{
    return User::factory()->adult()->withoutAcceptedTerms()->create();
}

function tosSuspend(User $user): void
{
    $report = new Report(['description' => 'x', 'data' => []]);
    $report->addedby()->associate(User::factory()->create());
    $report->save();
    Suspension::query()->forceCreate(['user_id' => $user->id, 'report_id' => $report->id, 'scope' => 'account', 'starts_at' => now()->subMinute(), 'public_reason' => 'For the test.']);
}

function tosRegister($test, array $data = [])
{
    return $test->post('/register', [
        'username' => 'tos_new_person',
        'password' => 'quiet-harbour-2026',
        'password_confirmation' => 'quiet-harbour-2026',
        ...$data,
    ]);
}

// --- the page ---

test('the terms page renders signed out, with its version and the numbers the app uses', function () {
    config([
        'counsellor.verification_validity_months' => 9,
        'user.closed_account_retention_days' => 45,
        'limits.session_end_auto_confirm_hours' => 48,
        'settings.minimum_payout_amount' => ['GHS' => 5000, 'USD' => 1000],
        'currencies.supported' => ['GHS', 'USD'],
    ]);
    // A super administrator's setting wins over the config default, as it does for every payment.
    PlatformSetting::query()->create(['key' => SettingsEnum::platformFeePercentage->value, 'value' => '12.5']);

    $this->get('/terms')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Terms')
            ->where('version', '1')
            ->where('effectiveOn', '2027-01-01')
            ->where('numbers.verificationMonths', 9)
            ->where('numbers.platformFeePercent', 12.5)
            ->where('numbers.priceHoldMinutes', TherapyPrice::PENDING_LOCK_MINUTES)
            ->where('numbers.sessionEndConfirmHours', 48)
            ->where('numbers.closedAccountDays', 45)
            ->where('numbers.minimumPayouts', ['GHS 50.00', 'USD 10.00']));
});

test('the terms page is open to a signed-in person, a suspended account and one that has not agreed yet', function () {
    $this->actingAs(User::factory()->create())->get('/terms')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Terms'));

    $suspended = User::factory()->create();
    tosSuspend($suspended);
    $this->actingAs($suspended)->get('/terms')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Terms'));
    $this->actingAs($suspended)->get(route('home'))->assertRedirect(route('suspended.show'));

    $this->actingAs(tosPending())->get('/terms')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Terms'));
});

test('the terms wording exists in English, with no placeholder left unmarked', function () {
    expect(__('legal.terms.heading'))->toBe('Terms of service')
        ->and(__('legal.terms.draft_notice'))->toContain('not yet been reviewed by a lawyer');

    $placeholders = collect(trans('legal.terms'))->flatMap(fn ($section) => is_array($section) ? $section : [])
        ->filter(fn ($line, $key) => $key === 'placeholder');
    expect($placeholders)->not->toBeEmpty()
        ->and($placeholders->every(fn (string $line) => str_starts_with($line, '[To be completed after legal review:')))->toBeTrue();
});

// --- signing up ---

test('signing up is refused without agreeing to the terms, and nothing is made', function () {
    tosRegister($this)->assertSessionHasErrors(['terms' => __('auth_pages.terms_agreement.required')]);
    tosRegister($this, ['terms' => false])->assertSessionHasErrors('terms');

    $this->assertGuest();
    expect(User::query()->where('username', 'tos_new_person')->exists())->toBeFalse();
});

test('signing up with the box ticked records the agreement to the current version', function () {
    $this->travelTo(now()->startOfSecond());

    tosRegister($this, ['terms' => true])->assertRedirect('/preferences');

    $user = User::query()->where('username', 'tos_new_person')->sole();
    expect($user->termsAcceptances()->get(['version', 'accepted_at'])->map(fn ($a) => [$a->version, $a->accepted_at->toDateTimeString()])->all())
        ->toBe([['1', now()->toDateTimeString()]]);

    // Straight on into the app -- not asked again.
    $this->get('/preferences')->assertOk();
});

test('Google sign-up is refused without agreeing to the terms, and records it when ticked', function () {
    config(['auth.google.enabled' => true, 'services.google.client_id' => 'test-client-id', 'services.google.client_secret' => 'test-secret', 'services.google.redirect' => 'https://talktherapy.test/auth/google/callback']);
    // What PendingGoogleSignUp::begin() leaves in the session once Google has answered.
    $pending = ['google.sign_up' => ['sub' => 'tos-google-sub', 'email' => null, 'expires_at' => now()->addMinutes(5)->getTimestamp()]];

    $this->withSession($pending)
        ->post(route('auth.google.finish.store'), ['username' => 'tos_google_person'])
        ->assertSessionHasErrors(['terms' => __('auth_pages.terms_agreement.required')]);
    expect(User::query()->where('google_id', 'tos-google-sub')->exists())->toBeFalse();

    $this->withSession($pending)
        ->post(route('auth.google.finish.store'), ['username' => 'tos_google_person', 'terms' => '1'])
        ->assertRedirect('/preferences');

    $user = User::query()->where('google_id', 'tos-google-sub')->sole();
    expect($user->termsAcceptances()->pluck('version')->all())->toBe(['1']);
});

// --- asking everyone else once ---

test('someone who has not agreed is sent to agree from any page, and back to it afterwards', function () {
    $user = tosPending();

    $this->actingAs($user)->get(route('home'))->assertRedirect(route('terms.accept.show'));
    $this->actingAs($user)->get(route('terms.accept.show'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('AcceptTerms')
            ->where('version', '1')
            ->where('updated', false)
            ->where('auth.termsPending', true));

    $this->actingAs($user)->post(route('terms.accept.store'), ['agree' => '1'])->assertRedirect(route('home'));

    expect($user->fresh()->termsAcceptances()->pluck('version')->all())->toBe(['1']);
    $this->actingAs($user->fresh())->get(route('home'))->assertOk();
});

test('agreeing needs the box ticked', function () {
    $user = tosPending();

    $this->actingAs($user)->post(route('terms.accept.store'), [])->assertSessionHasErrors(['agree' => __('auth_pages.accept_terms.required')]);

    expect(TermsAcceptance::query()->where('user_id', $user->id)->exists())->toBeFalse();
});

test('a JSON call is refused with a code the front end recognises', function () {
    $this->actingAs(tosPending())->getJson(route('api.testimonials'))
        ->assertForbidden()
        ->assertJson(['code' => RequireTermsAcceptance::CODE]);
});

test('before agreeing, the legal pages, help and support, signing out and the agreement page\'s language still work', function (string $method, string $route, array $data, int $status) {
    config(['safety.enabled' => true]);
    $user = tosPending();

    $this->actingAs($user)->{$method}(route($route, $route === 'session.check' ? ['user' => $user->id] : []), $data)->assertStatus($status);
})->with([
    'the terms' => ['get', 'terms', [], 200],
    'the privacy policy' => ['get', 'privacy', [], 200],
    'help and support' => ['get', 'support', [], 200],
    'a "Contact us" message' => ['postJson', 'support.messages.store', ['type' => 'HELP', 'content' => 'A question about the terms, please.'], 200],
    'urgent help: the current request' => ['getJson', 'help.requests.current', [], 200],
    'the safety notice' => ['getJson', 'safety_notice.current', [], 200],
    'whether the page is still signed in' => ['getJson', 'session.check', [], 204],
    'the language' => ['post', 'locale.update', ['locale' => 'en'], 302],
    'signing out' => ['post', 'logout', [], 302],
]);

test('before agreeing, someone can ask for urgent help, open its chat and join its channel -- and no other channel', function () {
    config(['help.new_account_requests_per_hour' => config('help.requests_per_hour')]);
    $person = tosPending();

    $help = $this->actingAs($person)->postJson(route('help.requests.store'), [])->assertOk()->json('helpRequest');

    $this->actingAs($person)->get(route('help.chat', ['helpRequest' => $help['id']]))->assertOk();
    $this->actingAs($person)->post('/broadcasting/auth', ['socket_id' => '1.1', 'channel_name' => "private-help-requests.{$help['id']}"])->assertOk();
    $this->actingAs($person)->postJson('/broadcasting/auth', ['socket_id' => '1.1', 'channel_name' => "private-users.{$person->id}"])
        ->assertForbidden()->assertJsonPath('code', RequireTermsAcceptance::CODE);
});

test('a counsellor on call who has not agreed is still rung, and can accept and answer', function () {
    config(['help.new_account_requests_per_hour' => config('help.requests_per_hour')]);
    $counsellor = Counsellor::factory()->create([
        'user_id' => User::factory()->adult()->withoutAcceptedTerms()->create()->id,
        'urgent_help_available_until' => now()->addHours(2),
    ]);
    $help = $this->actingAs(User::factory()->adult()->create())->postJson(route('help.requests.store'), [])->assertOk()->json('helpRequest');
    $responder = $counsellor->user->fresh();

    $this->actingAs($responder)->post('/broadcasting/auth', ['socket_id' => '1.1', 'channel_name' => "private-counsellors.{$counsellor->id}"])->assertOk();
    $this->actingAs($responder)->getJson(route('help.requests.ringing'))->assertOk()->assertJsonPath('helpRequests.0.id', $help['id']);
    $this->actingAs($responder)->postJson(route('help.requests.accept', ['helpRequest' => $help['id']]))->assertOk()->assertJsonPath('helpRequest.status', 'CONNECTED');
    $this->actingAs($responder)->get(route('help.chat', ['helpRequest' => $help['id']]))->assertOk();
    $this->actingAs($responder)->postJson(route('help.requests.messages.store', ['helpRequest' => $help['id']]), ['content' => 'I am here.'])->assertSuccessful();
    $this->actingAs($responder)->postJson(route('help.availability'), ['available' => false])->assertOk();

    // Still asked to agree everywhere else.
    $this->actingAs($responder)->get(route('home'))->assertRedirect(route('terms.accept.show'));
});

test('before agreeing, someone can see and download their data, and close their account -- with their password', function () {
    $user = tosPending();

    $this->actingAs($user)->get(route('profile.your-data'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Profile/YourData'));
    $this->actingAs($user)->post(route('profile.your-data.download'), ['current_password' => 'password'])->assertOk();
    $this->actingAs($user)->get(route('profile.show'))->assertRedirect(route('terms.accept.show'));

    $this->actingAs($user)->delete(route('profile.destroy'), ['password' => 'wrong'])->assertSessionHasErrors('password');
    expect($user->fresh()->trashed())->toBeFalse();

    $this->actingAs($user)->delete(route('profile.destroy'), ['password' => 'password'])->assertRedirect('/');
    expect(User::withTrashed()->find($user->id)->trashed())->toBeTrue();
});

test('a call made with an API token is held back too', function () {
    $user = tosPending();

    $this->withToken($user->createToken('tos')->plainTextToken)
        ->getJson(route('requests.pending_count'))
        ->assertForbidden()
        ->assertJsonPath('code', RequireTermsAcceptance::CODE);
});

// Security review L4: nothing is let through by accident. Every named web or api route is put to the middleware as
// someone who hasn't agreed: only the routes on the open lists pass, and every other one answers 403 terms_not_accepted.
test('every route not on the open lists is held back before agreeing', function () {
    $user = tosPending();
    $open = [...RestrictedAccountRoutes::SUSPENDED, ...RestrictedAccountRoutes::TERMS_PENDING];
    $wrong = [];

    foreach (Route::getRoutes()->getRoutes() as $route) {
        $middleware = $route->gatherMiddleware();
        if (! $route->getName() || (! in_array('web', $middleware, true) && ! in_array('api', $middleware, true))) {
            continue;
        }

        $request = Request::create('/'.ltrim($route->uri(), '/'), $route->methods()[0], server: ['HTTP_ACCEPT' => 'application/json']);
        $request->setRouteResolver(fn () => $route);
        $request->setUserResolver(fn () => $user);

        $response = (new RequireTermsAcceptance)->handle($request, fn () => response('through'));
        $passed = $response->getContent() === 'through';
        $heldBack = $response->getStatusCode() === 403 && json_decode($response->getContent(), true)['code'] === RequireTermsAcceptance::CODE;

        if (in_array($route->getName(), $open, true) ? ! $passed : ! $heldBack) {
            $wrong[] = $route->getName();
        }
    }

    expect($wrong)->toBe([])
        // Every route on the lists exists -- a renamed one would silently stop being open.
        ->and(array_values(array_filter($open, fn (string $name) => ! Route::has($name))))->toBe([]);
});

test('the check runs on every web and api request', function () {
    $router = app('router');

    expect($router->getMiddlewareGroups()['web'])->toContain(RequireTermsAcceptance::class)
        ->and($router->getMiddlewareGroups()['api'])->toContain(RequireTermsAcceptance::class);
});

test('a new version asks again, worded as an update, and both agreements are kept', function () {
    $user = User::factory()->create();
    $this->actingAs($user)->get(route('home'))->assertOk();

    config(['legal.terms_version' => '2']);

    $this->actingAs($user)->get(route('home'))->assertRedirect(route('terms.accept.show'));
    $this->actingAs($user)->get(route('terms.accept.show'))
        ->assertInertia(fn (Assert $page) => $page->where('version', '2')->where('updated', true));

    $this->actingAs($user)->post(route('terms.accept.store'), ['agree' => true])->assertRedirect();

    expect($user->termsAcceptances()->orderBy('version')->pluck('version')->all())->toBe(['1', '2']);
});

test('agreeing twice records it once, and the agreement page then goes on into the app', function () {
    $user = tosPending();
    $this->travelTo(now()->startOfSecond());

    $this->actingAs($user)->post(route('terms.accept.store'), ['agree' => true]);
    $first = $user->termsAcceptances()->sole()->accepted_at;

    $this->travel(5)->minutes();
    $this->actingAs($user)->post(route('terms.accept.store'), ['agree' => true]);

    expect($user->termsAcceptances()->sole()->accepted_at->equalTo($first))->toBeTrue();
    $this->actingAs($user)->get(route('terms.accept.show'))->assertRedirect(route('home'));
});

test('a form sent before agreeing is not carried out, and is not where agreeing leads back to', function () {
    $user = tosPending();

    $this->actingAs($user)->patch(route('profile.update'), ['firstName' => 'Changed'])->assertRedirect(route('terms.accept.show'));

    expect($user->fresh()->firstName)->not->toBe('Changed')
        ->and(session('url.intended'))->toBeNull();
});

test('an administrator who must set up two-factor sign-in and has not agreed is asked, without a loop', function () {
    config(['auth.two_factor.enabled' => true, 'auth.two_factor.admins_required_from' => now()->subDay()->toDateString()]);
    $admin = tosPending();
    $admin->administrator()->create(['verified_at' => now(), 'type' => AdministratorTypeEnum::super->value]);

    $this->actingAs($admin)->get(route('home'))->assertRedirect(route('profile.show'));
    $this->actingAs($admin)->get(route('profile.show'))->assertRedirect(route('terms.accept.show'));
    $this->actingAs($admin)->get(route('terms.accept.show'))->assertOk();
    $this->actingAs($admin)->post(route('terms.accept.store'), ['agree' => true])->assertRedirect(url(route('profile.show')));
    $this->actingAs($admin)->get(route('profile.show'))->assertOk();
});

test('an administrator who must set up two-factor sign-in can read the terms and the privacy policy first', function () {
    config(['auth.two_factor.enabled' => true, 'auth.two_factor.admins_required_from' => now()->subDay()->toDateString()]);
    $admin = tosPending();
    $admin->administrator()->create(['verified_at' => now(), 'type' => AdministratorTypeEnum::super->value]);

    $this->actingAs($admin)->get(route('terms'))->assertOk()->assertInertia(fn (Assert $page) => $page->component('Terms'));
    $this->actingAs($admin)->get(route('privacy'))->assertOk()->assertInertia(fn (Assert $page) => $page->component('Privacy'));
});

test('the shared prop says whether the signed-in person still has to agree', function () {
    $this->get('/terms')->assertInertia(fn (Assert $page) => $page->where('auth.termsPending', false));
    $this->actingAs(User::factory()->create())->get('/terms')->assertInertia(fn (Assert $page) => $page->where('auth.termsPending', false));
    $this->actingAs(tosPending())->get('/terms')->assertInertia(fn (Assert $page) => $page->where('auth.termsPending', true));
});

// --- the record ---

test('an agreement can not be changed or deleted', function () {
    $acceptance = User::factory()->create()->termsAcceptances()->sole();

    expect(fn () => $acceptance->update(['version' => '9']))->toThrow(LogicException::class)
        ->and(fn () => $acceptance->delete())->toThrow(LogicException::class)
        // Security review L3: the database refuses it too, past the model.
        ->and(fn () => TermsAcceptance::query()->whereKey($acceptance->id)->update(['version' => '9']))->toThrow(QueryException::class)
        ->and(fn () => TermsAcceptance::query()->whereKey($acceptance->id)->delete())->toThrow(QueryException::class);
});

test('"What we hold about you" and the copy of your data list each agreement, newest first', function () {
    $user = User::factory()->create();
    config(['legal.terms_version' => '2']);
    $this->travel(1)->days();
    TermsOfService::record($user);

    $data = GetYourDataAction::new()->execute($user->fresh());
    expect($data['terms']['currentVersion'])->toBe('2')
        ->and(array_column($data['terms']['acceptances'], 'version'))->toBe(['2', '1']);

    $export = json_decode(implode('', iterator_to_array(ExportYourDataAction::new()->execute($user->fresh()), false)), true);
    expect(array_column($export['summary']['terms']['acceptances'], 'version'))->toBe(['2', '1']);
});

test('the demo accounts seed once: one never agreed, one agreed to an earlier version', function () {
    $this->seed(TermsOfServiceDemoSeeder::class);
    $this->seed(TermsOfServiceDemoSeeder::class);

    $pending = User::query()->where('username', 'terms_pending_demo')->sole();
    $outdated = User::query()->where('username', 'terms_outdated_demo')->sole();

    expect($pending->termsAcceptances()->count())->toBe(0)
        ->and($outdated->termsAcceptances()->pluck('version')->all())->toBe([TermsOfServiceDemoSeeder::OUTDATED_VERSION])
        ->and(TermsOfService::pendingFor($pending))->toBeTrue()
        ->and(TermsOfService::pendingFor($outdated))->toBeTrue();
});
