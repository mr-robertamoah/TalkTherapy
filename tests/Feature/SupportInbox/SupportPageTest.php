<?php

use App\Actions\Contact\ResolveContactAboutAction;
use App\Enums\ContactTypeEnum;
use App\Exceptions\AppException;
use App\Exceptions\GuardianRequiredException;
use App\Exceptions\SessionException;
use App\Http\Controllers\SupportController;
use App\Models\Contact;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\User;
use App\Notifications\DataCopyDownloadedNotification;
use App\Support\FailureResponse;
use App\Support\SupportPage;
use Illuminate\Support\Facades\Route;

// SCRUM-583 (SCRUM-560 M5): the help and support page (GET /support -- not /help, which is urgent help): for guests and
// signed-in people, its FAQ, the form's types from the server, a "Contact support" link's prefill (attached only for a
// participant who isn't anonymous in it, checked again on send), the footers, and "contact support" links in refusals
// and emails. Helpers are file-local and sps-prefixed (--parallel).

function spsTherapy(User $client, array $attributes = []): Therapy
{
    return Therapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $client->id, 'public' => false, 'anonymous' => false, ...$attributes]);
}

function spsSupport($test, array $query = [])
{
    return $test->get(route('support', $query));
}

test('the page shows to a guest, with the form\'s types from the server', function () {
    spsSupport($this)->assertOk()->assertInertia(fn ($page) => $page->component('Support')
        ->where('topic', null)
        ->where('about', null)
        ->where('aboutAnonymous', false)
        ->where('contactTypes', ContactTypeEnum::options())
        ->has('contactTypes', 4));

    expect(collect(ContactTypeEnum::options())->pluck('value')->all())->toBe(['GENERAL', 'HELP', 'SUGGESTION', 'SPONSORSHIP'])
        ->and(ContactTypeEnum::options()[1])->toBe([
            'value' => 'HELP',
            'label' => __('layout.contact.types.HELP'),
            'hint' => __('layout.contact.type_hints.HELP'),
        ]);
});

test('the page shows to a signed-in person, and every page shares the form\'s types', function () {
    $this->actingAs(User::factory()->adult()->create());

    spsSupport($this)->assertOk()->assertInertia(fn ($page) => $page->component('Support')->has('contactTypes', 4));
    $this->get(route('privacy'))->assertInertia(fn ($page) => $page->has('contactTypes', 4));
});

test('a link may choose the form\'s type; anything else is ignored', function () {
    spsSupport($this, ['topic' => 'HELP'])->assertInertia(fn ($page) => $page->where('topic', 'HELP'));
    spsSupport($this, ['topic' => 'help'])->assertInertia(fn ($page) => $page->where('topic', null));
    spsSupport($this, ['topic' => 'NOPE', 'therapy' => 'x'])->assertOk()->assertInertia(fn ($page) => $page->where('topic', null)->where('about', null));
});

test('every common question has a question and an answer, and the page lists exactly those', function () {
    $faq = __('support.faq');
    $source = file_get_contents(resource_path('js/Pages/Support.vue'));
    preg_match_all("/t\\('support\\.faq\\.(\\w+)\\.q'\\)/", $source, $matches);
    $listed = $matches[1];

    expect($faq)->toBeArray()->toHaveCount(10)
        ->and($listed)->toBe(array_keys($faq));

    foreach ($faq as $key => $entry) {
        expect($entry['q'] ?? '')->not->toBe('', "support.faq.{$key}.q")
            ->and($entry['a'] ?? '')->not->toBe('', "support.faq.{$key}.a");
    }
});

test('a link\'s therapy, group or session is shown to someone who takes part in it', function () {
    $client = User::factory()->adult()->create();
    $therapy = spsTherapy($client, ['name' => 'Sleep troubles']);
    $session = Session::factory()->create(['for_type' => Therapy::class, 'for_id' => $therapy->id, 'name' => 'First talk']);
    $group = GroupTherapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => User::factory()->adult()->create()->id, 'anonymous' => false, 'name' => 'Grief group']);
    $group->users()->attach($client->id, ['anonymous' => false]);

    $this->actingAs($client);
    spsSupport($this, ['topic' => 'HELP', 'therapy' => $therapy->id])
        ->assertInertia(fn ($page) => $page->where('about', ['kind' => 'therapy', 'id' => $therapy->id, 'name' => 'Sleep troubles'])->where('aboutAnonymous', false));
    spsSupport($this, ['therapy' => $therapy->id, 'session' => $session->id])
        ->assertInertia(fn ($page) => $page->where('about', ['kind' => 'session', 'id' => $session->id, 'name' => 'First talk']));
    spsSupport($this, ['group' => $group->id])
        ->assertInertia(fn ($page) => $page->where('about', ['kind' => 'group', 'id' => $group->id, 'name' => 'Grief group']));
});

test('a link\'s therapy is shown to nobody who isn\'t in it, nor to a guest -- and says nothing about why', function () {
    $therapy = spsTherapy(User::factory()->adult()->create());
    $anonymousTherapy = spsTherapy(User::factory()->adult()->create(), ['anonymous' => true]);

    spsSupport($this, ['therapy' => $therapy->id])->assertInertia(fn ($page) => $page->where('about', null)->where('aboutAnonymous', false));

    $this->actingAs(User::factory()->adult()->create());
    foreach ([$therapy->id, $anonymousTherapy->id, 999999] as $id) {
        spsSupport($this, ['therapy' => $id])->assertInertia(fn ($page) => $page->where('about', null)->where('aboutAnonymous', false));
    }
});

test('an anonymous client or member is told their therapy or group isn\'t attached, and it isn\'t on send either', function () {
    $client = User::factory()->adult()->create();
    $therapy = spsTherapy($client, ['anonymous' => true]);
    $session = Session::factory()->create(['for_type' => Therapy::class, 'for_id' => $therapy->id]);
    $group = GroupTherapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => User::factory()->adult()->create()->id, 'anonymous' => false]);
    $group->users()->attach($client->id, ['anonymous' => true]);

    $this->actingAs($client);
    foreach ([['therapy' => $therapy->id], ['session' => $session->id], ['group' => $group->id]] as $query) {
        spsSupport($this, $query)->assertInertia(fn ($page) => $page->where('about', null)->where('aboutAnonymous', true));
        $this->postJson(route('support.messages.store'), ['type' => 'HELP', 'content' => 'Something went wrong here.', ...$query])->assertOk();
    }

    expect(Contact::query()->count())->toBe(3)
        ->and(Contact::query()->whereNotNull('about_type')->count())->toBe(0);
});

test('the counsellor of an anonymous therapy may still attach it -- only the hidden party is protected', function () {
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
    $therapy = spsTherapy(User::factory()->adult()->create(), ['anonymous' => true, 'counsellor_id' => $counsellor->id]);

    expect(ResolveContactAboutAction::new()->execute($counsellor->user, ['therapy' => $therapy->id]))
        ->toMatchArray(['anonymous' => false])
        ->and(ResolveContactAboutAction::new()->execute($counsellor->user, ['therapy' => $therapy->id])['about']?->is($therapy))->toBeTrue();
});

test('the support page is /support, apart from urgent help under /help', function () {
    expect(route('support', [], false))->toBe('/support')
        ->and(Route::getRoutes()->getByName('support')->getActionName())->toBe(SupportController::class)
        ->and(Route::getRoutes()->getByName('help.requests.store')->uri())->toStartWith('help/');

    $uris = collect(Route::getRoutes()->getRoutes())->filter(fn ($route) => in_array('GET', $route->methods()))->map->uri();
    expect($uris->filter(fn ($uri) => $uri === 'help' || $uri === 'support')->values()->all())->toBe(['support']);
});

test('no footer links to "#" any more, and both reach the support page', function () {
    foreach (['js/Components/Footer.vue', 'js/Layouts/GuestLayout.vue'] as $file) {
        $source = file_get_contents(resource_path($file));
        expect($source)->not->toContain('href="#"')->toContain("route('support')");
    }
});

test('the message field is called "message" in its errors', function () {
    $this->postJson(route('support.messages.store'), ['type' => 'GENERAL', 'content' => 'short', 'name' => 'Ama', 'email' => 'ama@example.com'])
        ->assertStatus(422)
        ->assertJsonPath('errors.content.0', fn ($message) => str_contains($message, 'message'));
});

test('a refusal that asks to contact support carries the contact_support code -- unless it has its own', function () {
    $refusal = (new SessionException('Please contact support.', 422))->withContactSupport();

    expect(FailureResponse::code($refusal))->toBe(AppException::CONTACT_SUPPORT_CODE)
        ->and(FailureResponse::body($refusal))->toBe(['message' => 'Please contact support.', 'code' => 'contact_support'])
        ->and(FailureResponse::code(new SessionException('Not this one.', 422)))->toBeNull()
        ->and(FailureResponse::code(GuardianRequiredException::forViewer()->withContactSupport()))->toBe(GuardianRequiredException::CODE)
        ->and(FailureResponse::code((new SessionException('Unexpected', 0))->withContactSupport()))->toBeNull();
});

test('emails that say "contact support" link to the support form', function () {
    $user = User::factory()->adult()->create();
    $html = (string) (new DataCopyDownloadedNotification('1 January 2027'))->toMail($user)->render();
    $url = route('support').'#contact';

    expect(SupportPage::url())->toBe($url)
        ->and($html)->toContain('href="'.$url.'"')
        ->and($html)->toContain(e(__('mail.support.line')));
});
