<?php

use App\Actions\Help\AcceptHelpRequestAction;
use App\Enums\AdministratorTypeEnum;
use App\Events\HelpMessageSentEvent;
use App\Events\HelpRequestRingingEvent;
use App\Events\HelpRequestUpdatedEvent;
use App\Models\Administrator;
use App\Models\Counsellor;
use App\Models\HelpRequest;
use App\Models\User;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

// SCRUM-618: an administrator who still has to set up two-factor sign-in can get urgent help -- asking, the chat, its
// channel -- for themselves only (RestrictedAccountRoutes::URGENT_HELP). Everything else stays refused, the counsellor's
// side of urgent help included (security review L1).
// Helpers are file-local and a2h-prefixed (--parallel).

beforeEach(function () {
    config(['help.new_account_requests_per_hour' => config('help.requests_per_hour')]);
    config(['auth.two_factor.admins_required_from' => now()->subDay()->toDateString()]);
    Event::fake([HelpRequestRingingEvent::class, HelpRequestUpdatedEvent::class, HelpMessageSentEvent::class]);
});

function a2hAdmin(): User
{
    return User::factory()->adult()->has(Administrator::factory()->state(['type' => AdministratorTypeEnum::normal->value]))->create();
}

function a2hOnCall(?User $user = null): Counsellor
{
    return Counsellor::factory()->create(['user_id' => ($user ?? User::factory()->adult()->create())->id, 'urgent_help_available_until' => now()->addHours(2)]);
}

function a2hAsk($test, User $person): array
{
    return $test->actingAs($person)->postJson(route('help.requests.store'), [])->assertOk()->json('helpRequest');
}

// The help chat's channel rule itself (routes/channels.php) -- the log broadcaster used in tests doesn't run it.
function a2hHelpChannelAllows(User $user, int $helpRequestId): bool
{
    return (bool) Broadcast::driver()->getChannels()['help-requests.{helpRequestId}']($user, $helpRequestId);
}

test('an administrator without two-factor sign-in can ask for urgent help, chat, and join the chat channel', function () {
    $admin = a2hAdmin();
    $counsellor = a2hOnCall();

    // The numbers to call, then asking, as the "I need help now" dialog does.
    $this->actingAs($admin)->getJson(route('help.emergency_numbers'))->assertOk();
    $help = $this->actingAs($admin)->postJson(route('help.requests.store'), ['note' => 'Please'])->assertOk()->json('helpRequest');
    expect($help['status'])->toBe('WAITING');
    $this->actingAs($admin)->getJson(route('help.requests.current'))->assertOk();
    $this->actingAs($admin)->getJson(route('help.requests.show', ['helpRequest' => $help['id']]))->assertOk();

    $this->actingAs($counsellor->user)->postJson(route('help.requests.accept', ['helpRequest' => $help['id']]))->assertOk();

    // The chat page, its messages and its channel.
    $this->actingAs($admin)->get(route('help.chat', ['helpRequest' => $help['id']]))->assertOk()
        ->assertInertia(fn ($page) => $page->component('Help/Chat')->where('helpRequest.id', $help['id']));
    $this->actingAs($admin)->getJson(route('help.requests.messages', ['helpRequest' => $help['id']]))->assertOk();
    $this->actingAs($admin)->postJson(route('help.requests.messages.store', ['helpRequest' => $help['id']]), ['content' => 'Hello'])->assertOk();
    $this->actingAs($admin)->post('/broadcasting/auth', ['socket_id' => '1.1', 'channel_name' => "private-help-requests.{$help['id']}"])->assertOk();

    $this->actingAs($admin)->postJson(route('help.requests.end', ['helpRequest' => $help['id']]))->assertOk()->assertJsonPath('helpRequest.status', 'ENDED');
});

test('an administrator without two-factor sign-in can stop a request still waiting', function () {
    $admin = a2hAdmin();

    $help = $this->actingAs($admin)->postJson(route('help.requests.store'), [])->assertOk()->json('helpRequest');

    $this->actingAs($admin)->postJson(route('help.requests.cancel', ['helpRequest' => $help['id']]))->assertOk();
});

test('everything else stays refused for them: admin pages, other channels, the counsellor side of urgent help', function () {
    $admin = a2hAdmin();
    $help = $this->actingAs($admin)->postJson(route('help.requests.store'), [])->assertOk()->json('helpRequest');

    $this->actingAs($admin)->get(route('administrator'))->assertRedirect(route('profile.show'));
    $this->actingAs($admin)->get(route('home'))->assertRedirect(route('profile.show'));
    $this->actingAs($admin)->getJson(route('admin.counsellors'))->assertForbidden();
    $this->actingAs($admin)->postJson('/broadcasting/auth', ['socket_id' => '1.1', 'channel_name' => 'private-admin.help-requests'])->assertForbidden();
    $this->actingAs($admin)->postJson('/broadcasting/auth', ['socket_id' => '1.1', 'channel_name' => "private-users.{$admin->id}"])->assertForbidden();
    $this->actingAs($admin)->postJson('/broadcasting/auth', ['socket_id' => '1.1', 'channel_name' => "private-help-requests.{$help['id']}x"])->assertForbidden();
    $this->actingAs($admin)->getJson(route('help.requests.ringing'))->assertForbidden();
    $this->actingAs($admin)->postJson(route('help.availability'), ['available' => true])->assertForbidden();
    // A channel name that isn't a string is refused, not a server error (security review I2).
    $this->actingAs($admin)->postJson('/broadcasting/auth', ['socket_id' => '1.1', 'channel_name' => ["private-help-requests.{$help['id']}"]])->assertForbidden();
});

test('their notices still work: the safety notice can be dismissed', function () {
    config(['safety.enabled' => true]);
    $admin = a2hAdmin();

    $this->actingAs($admin)->getJson(route('safety_notice.current'))->assertOk();
    $this->actingAs($admin)->postJson(route('safety_notice.dismiss', ['notice' => (string) Str::uuid()]))->assertOk();
});

// Security review L1: an administrator who is also a counsellor on call gets only the asker's side.
test('an administrator-counsellor without two-factor sign-in can\'t see a request they are rung for', function () {
    $admin = a2hAdmin();
    a2hOnCall($admin);
    $waiting = a2hAsk($this, User::factory()->adult()->create());

    $this->actingAs($admin)->getJson(route('help.requests.show', ['helpRequest' => $waiting['id']]))->assertForbidden();
    $this->actingAs($admin)->postJson(route('help.requests.accept', ['helpRequest' => $waiting['id']]))->assertForbidden();
    $this->actingAs($admin)->postJson('/broadcasting/auth', ['socket_id' => '1.1', 'channel_name' => "private-help-requests.{$waiting['id']}"])->assertForbidden();
});

test('an administrator-counsellor without two-factor sign-in can\'t read, post in or end a chat they answered', function () {
    $admin = a2hAdmin();
    a2hOnCall($admin);
    $person = User::factory()->adult()->create();
    $help = a2hAsk($this, $person);
    AcceptHelpRequestAction::new()->execute($admin->fresh(), HelpRequest::query()->find($help['id']));
    expect(a2hHelpChannelAllows($admin, $help['id']))->toBeTrue();

    $this->actingAs($admin)->get(route('help.chat', ['helpRequest' => $help['id']]))->assertRedirect(route('profile.show'));
    $this->actingAs($admin)->getJson(route('help.requests.show', ['helpRequest' => $help['id']]))->assertForbidden();
    $this->actingAs($admin)->getJson(route('help.requests.messages', ['helpRequest' => $help['id']]))->assertForbidden();
    $this->actingAs($admin)->postJson(route('help.requests.messages.store', ['helpRequest' => $help['id']]), ['content' => 'Hi'])->assertForbidden();
    $this->actingAs($admin)->postJson(route('help.requests.end', ['helpRequest' => $help['id']]))->assertForbidden();
    $this->actingAs($admin)->postJson('/broadcasting/auth', ['socket_id' => '1.1', 'channel_name' => "private-help-requests.{$help['id']}"])->assertForbidden();

    // Their own request still works.
    $own = a2hAsk($this, $admin);
    $this->actingAs($admin)->getJson(route('help.requests.show', ['helpRequest' => $own['id']]))->assertOk();
    $this->actingAs($admin)->post('/broadcasting/auth', ['socket_id' => '1.1', 'channel_name' => "private-help-requests.{$own['id']}"])->assertOk();
});

test('someone else\'s help chat is still theirs alone', function () {
    $admin = a2hAdmin();
    $other = $this->actingAs(User::factory()->adult()->create())->postJson(route('help.requests.store'), [])->assertOk()->json('helpRequest');

    $this->actingAs($admin)->get(route('help.chat', ['helpRequest' => $other['id']]))->assertRedirect(route('profile.show'));
    $this->actingAs($admin)->getJson(route('help.requests.messages', ['helpRequest' => $other['id']]))->assertForbidden();
    $this->actingAs($admin)->postJson('/broadcasting/auth', ['socket_id' => '1.1', 'channel_name' => "private-help-requests.{$other['id']}"])->assertForbidden();
    $this->actingAs($admin)->getJson(route('help.requests.show', ['helpRequest' => 999999]))->assertForbidden();
});

test('the help chat channel rule: the asker and the counsellor who answered, nobody else', function () {
    $person = User::factory()->adult()->create();
    $counsellor = a2hOnCall();
    $stranger = User::factory()->adult()->create();
    $help = a2hAsk($this, $person);

    expect(a2hHelpChannelAllows($person, $help['id']))->toBeTrue()
        ->and(a2hHelpChannelAllows($counsellor->user, $help['id']))->toBeFalse()
        ->and(a2hHelpChannelAllows($stranger, $help['id']))->toBeFalse()
        ->and(a2hHelpChannelAllows($person, 999999))->toBeFalse();

    AcceptHelpRequestAction::new()->execute($counsellor->user->fresh(), HelpRequest::query()->find($help['id']));

    expect(a2hHelpChannelAllows($counsellor->user, $help['id']))->toBeTrue()
        ->and(a2hHelpChannelAllows($stranger, $help['id']))->toBeFalse();
});
