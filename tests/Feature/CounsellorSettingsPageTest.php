<?php

use App\Models\Administrator;
use App\Models\Counsellor;
use App\Models\CounsellorPayoutAccount;
use App\Models\User;
use App\Notifications\CounsellorVerificationEndedNotification;
use App\Notifications\CounsellorVerificationEndingNotification;
use App\Notifications\CounsellorVerificationRequestRejectedNotification;
use App\Notifications\CounsellorVerificationRevokedNotification;
use Inertia\Testing\AssertableInertia;

// SCRUM-522 (UI-13): the counsellor settings page -- its counsellor's alone; payouts moved there from the public
// profile, and a reminder email's ?verify=1 lands on its verification section. Helpers are file-local, cspt-prefixed.

function csptCounsellor(): Counsellor
{
    return Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
}

function csptSettingsUrl(Counsellor $counsellor): string
{
    return route('counsellor.settings', ['counsellorId' => $counsellor->id]);
}

test('the counsellor sees their own settings page, with their payouts', function () {
    $counsellor = csptCounsellor();
    CounsellorPayoutAccount::factory()->create(['counsellor_id' => $counsellor->id]);

    $this->actingAs($counsellor->user)->get(csptSettingsUrl($counsellor))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Profile/Counsellor/Settings')
            ->where('counsellor.id', $counsellor->id)
            ->where('counsellor.email', $counsellor->email)
            ->has('counsellorCreationStep')
            ->where('payoutOverview.payoutAccount.currency', 'GHS')
            ->has('payoutOverview.availableAmount'));
});

test('a guest is sent to sign in', function () {
    $this->get(csptSettingsUrl(csptCounsellor()))->assertRedirect(route('login'));
});

test('nobody else reaches a counsellor\'s settings page: another user, another counsellor, an administrator', function (User $viewer) {
    $counsellor = csptCounsellor();

    $this->actingAs($viewer)->get(csptSettingsUrl($counsellor))->assertForbidden();
})->with([
    'another user' => fn () => User::factory()->adult()->create(),
    'another counsellor' => fn () => csptCounsellor()->user,
    'an administrator' => fn () => User::factory()->adult()->has(Administrator::factory())->create(),
]);

test('a counsellor that does not exist is not found, and the address takes only a number', function () {
    $this->actingAs(User::factory()->adult()->create())
        ->get(route('counsellor.settings', ['counsellorId' => 999999]))
        ->assertNotFound();

    $this->actingAs(User::factory()->adult()->create())->get('/counsellor/abc/settings')->assertNotFound();
});

test('the public profile no longer carries the private payout data, for its counsellor or anyone else', function () {
    $counsellor = csptCounsellor();

    foreach ([$counsellor->user, User::factory()->adult()->create()] as $viewer) {
        $this->actingAs($viewer)->get(route('counsellor.show', ['counsellorId' => $counsellor->id]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Profile/Counsellor/Show')
                ->missing('payoutOverview'));
    }
});

test('an old reminder link (?verify=1 on the profile) still opens the verify form, now on the settings page', function () {
    $counsellor = csptCounsellor();
    $settings = route('counsellor.settings', ['counsellorId' => $counsellor->id, 'verify' => 1]).'#verification';
    $old = route('counsellor.show', ['counsellorId' => $counsellor->id]).'?verify=1';

    // Its counsellor, signed in -- and signed out (the sign-in then comes back to the settings page).
    $this->actingAs($counsellor->user)->get($old)->assertRedirect($settings);
    auth()->logout();
    $this->get($old)->assertRedirect($settings);

    // Someone else just sees the profile.
    $this->actingAs(User::factory()->adult()->create())->get($old)
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('Profile/Counsellor/Show'));
});

test('the verification emails link to the settings page\'s verify form', function (object $notification) {
    $counsellor = csptCounsellor();

    expect($notification->toMail($counsellor)->actionUrl)
        ->toBe(route('counsellor.settings', ['counsellorId' => $counsellor->id, 'verify' => 1]).'#verification');
})->with([
    'ending' => fn () => new CounsellorVerificationEndingNotification(now()->addDays(7), 7),
    'ended' => fn () => new CounsellorVerificationEndedNotification(now()->subDay()),
    'revoked' => fn () => new CounsellorVerificationRevokedNotification('Licence expired.'),
    'rejected' => fn () => new CounsellorVerificationRequestRejectedNotification('Licence number missing.'),
]);
