<?php

use App\Actions\Admin\GetHowTosForAdminAction;
use App\Enums\AdministratorTypeEnum;
use App\Exceptions\HowToException;
use App\Http\Middleware\EnsureUserIsAdmin;
use App\Models\Administrator;
use App\Models\HowTo;
use App\Models\User;
use App\Support\AdminListFilters;
use App\Support\AdminNavigation;
use Illuminate\Http\Request;

// SCRUM-527: admin consistency -- one <h1> on every admin page, the platform settings page (fee and minimum payouts,
// moved off Payouts), and the How-tos list server-paged and searched like the others.
// Helpers are file-local and acs-prefixed (--parallel).

function acsAdmin(string $type = 'NORMAL'): User
{
    return User::factory()->adult()->has(Administrator::factory()->state(['type' => $type]))->create();
}

test('every admin page has exactly one <h1>', function () {
    $pages = collect(new RecursiveIteratorIterator(new RecursiveDirectoryIterator(resource_path('js/Pages/Admin'))))
        ->filter(fn (SplFileInfo $file) => $file->getExtension() === 'vue')
        ->map(fn (SplFileInfo $file) => $file->getPathname());

    expect($pages)->not->toBeEmpty();

    foreach ($pages as $page) {
        expect(substr_count(file_get_contents($page), '<h1'))->toBe(1, $page);
    }
});

test('a guest is sent to sign in and a non-admin home from the platform settings page', function () {
    $this->get(route('administrator.platform_settings'))->assertRedirect(route('login'));

    $this->actingAs(User::factory()->adult()->create())->get(route('administrator.platform_settings'))
        ->assertRedirect(route('home'))->assertSessionHas('message', EnsureUserIsAdmin::MESSAGE);
});

test('every administrator sees the platform fee and minimum payouts; only a super administrator may change them', function () {
    config(['currencies.supported' => ['GHS', 'USD']]);

    $this->actingAs(acsAdmin())->get(route('administrator.platform_settings'))->assertOk()->assertInertia(fn ($page) => $page
        ->component('Admin/PlatformSettings')
        ->has('settings.platformFeePercentage')
        ->has('settings.minimumPayoutAmounts', 2)
        ->missing('settings.recognitionCaps')
        ->where('canEdit', false));

    // The existing route still refuses a normal administrator.
    $this->post(route('admin.settings.platform-fee.update'), ['percentage' => 12])->assertSessionHasErrors('alert');
    $this->assertDatabaseMissing('platform_settings', ['key' => 'PLATFORM_FEE_PERCENTAGE']);

    $super = acsAdmin(AdministratorTypeEnum::super->value);
    $this->actingAs($super)->get(route('administrator.platform_settings'))->assertInertia(fn ($page) => $page->where('canEdit', true));

    $this->from(route('administrator.platform_settings'))->post(route('admin.settings.platform-fee.update'), ['percentage' => 12])
        ->assertRedirect(route('administrator.platform_settings'))->assertSessionHasNoErrors();
    $this->assertDatabaseHas('platform_settings', ['key' => 'PLATFORM_FEE_PERCENTAGE', 'value' => '12']);
});

test('the settings are no longer on the Payouts page, and the sidebar has Platform settings under Money', function () {
    $admin = acsAdmin();

    $this->actingAs($admin)->get(route('administrator.payouts'))->assertOk()->assertInertia(fn ($page) => $page
        ->component('Admin/Payouts')
        ->missing('settings'));

    $money = collect(AdminNavigation::for($admin))->firstWhere('key', 'money')['items'];

    expect(collect($money)->firstWhere('key', 'platform-settings')['route'])->toBe('administrator.platform_settings');
});

test('the How-tos page lists how-tos a page at a time, searched by name or page', function () {
    $admin = acsAdmin();
    HowTo::factory()->count(AdminListFilters::PER_PAGE + 1)->create(['page' => 'Home', 'user_id' => $admin->id]);
    HowTo::factory()->create(['name' => 'Booking a session', 'page' => 'Therapy', 'user_id' => $admin->id]);

    $this->actingAs($admin)->get(route('administrator.how_tos'))->assertOk()->assertInertia(fn ($page) => $page
        ->component('Admin/Content/HowTos')
        ->has('howTos.data', AdminListFilters::PER_PAGE)
        ->where('howTos.meta.last_page', 2)
        ->where('howTos.data.0.name', 'Booking a session')
        ->where('howTos.filters', []));

    $this->get(route('administrator.how_tos', ['page' => 2]))->assertInertia(fn ($page) => $page->has('howTos.data', 2));

    foreach (['Booking', 'Therapy'] as $term) {
        $this->get(route('administrator.how_tos', ['search' => $term]))->assertInertia(fn ($page) => $page
            ->has('howTos.data', 1)
            ->where('howTos.data.0.name', 'Booking a session')
            ->where('howTos.filters.search', $term));
    }
});

test('the How-tos page and its list refuse anyone who isn\'t an administrator', function () {
    $this->get(route('administrator.how_tos'))->assertRedirect(route('login'));

    $this->actingAs(User::factory()->adult()->create())->get(route('administrator.how_tos'))
        ->assertRedirect(route('home'))->assertSessionHas('message', EnsureUserIsAdmin::MESSAGE);

    foreach ([null, User::factory()->adult()->create()] as $viewer) {
        expect(fn () => GetHowTosForAdminAction::new()->execute($viewer, AdminListFilters::fromRequest(Request::create('/'))))->toThrow(HowToException::class);
    }
});
