<?php

use App\Actions\Admin\GetAdminToDoCountsAction;
use App\Actions\Contact\TransitionContactStatusAction;
use App\Enums\AdministratorTypeEnum;
use App\Enums\ContactStatusEnum;
use App\Exceptions\ContactException;
use App\Http\Middleware\EnsureUserIsAdmin;
use App\Models\AdminContentAccess;
use App\Models\Administrator;
use App\Models\Contact;
use App\Models\ContactEvent;
use App\Models\Counsellor;
use App\Models\Therapy;
use App\Models\User;
use App\Support\YourDataScope;

// SCRUM-580 (SCRUM-560 M2): the support inbox -- every administrator (not only super administrators) lists "Contact us"
// messages (20 a page, filtered, open HELP first, no message words in the list), opens one (recorded in the read log,
// owned by the sender, who sees it on "What we hold about you"), and marks it handled or reopens it (recorded in its
// history). Helpers are file-local and sm2-prefixed (--parallel).

function sm2Admin(bool $super = false): User
{
    return User::factory()->adult()->has(Administrator::factory()->state([
        'type' => $super ? AdministratorTypeEnum::super->value : AdministratorTypeEnum::normal->value,
    ]))->create();
}

function sm2Contact(array $attributes = [], ?User $sender = null): Contact
{
    $contact = Contact::factory()->make(array_intersect_key($attributes, array_flip(['type', 'name', 'email', 'organisation', 'content'])));
    if ($sender) {
        $contact->forceFill(['name' => null, 'email' => null]);
        $contact->addedby()->associate($sender);
    }
    $contact->forceFill(array_diff_key($attributes, array_flip(['type', 'name', 'email', 'organisation', 'content'])))->save();

    return $contact->refresh();
}

function sm2Rows($test, User $admin, array $query = []): array
{
    return json_decode(json_encode($test->actingAs($admin)->get(route('administrator.support_messages', $query))->assertOk()
        ->viewData('page')['props']['messages']), true);
}

function sm2Ids(array $list): array
{
    return collect($list['data'])->pluck('id')->all();
}

test('a signed-in non-admin is sent home and a guest to log in, on every inbox route', function () {
    $contact = sm2Contact();
    $user = User::factory()->adult()->create();

    $this->actingAs($user)->get(route('administrator.support_messages'))->assertRedirect(route('home'))->assertSessionHas('message', EnsureUserIsAdmin::MESSAGE);
    $this->actingAs($user)->get(route('administrator.support_messages.show', ['contact' => $contact->id]))->assertRedirect(route('home'));
    $this->actingAs($user)->post(route('administrator.support_messages.transition', ['contact' => $contact->id]), ['status' => 'handled'])->assertRedirect(route('home'));

    auth()->logout();
    $this->get(route('administrator.support_messages'))->assertRedirect(route('login'));
    $this->get(route('administrator.support_messages.show', ['contact' => $contact->id]))->assertRedirect(route('login'));
    $this->post(route('administrator.support_messages.transition', ['contact' => $contact->id]), ['status' => 'handled'])->assertRedirect(route('login'));

    expect($contact->fresh()->status)->toBe(ContactStatusEnum::open)
        ->and(AdminContentAccess::count())->toBe(0);
});

test('an ordinary administrator lists the messages, 20 a page, without their words', function () {
    foreach (range(1, 21) as $i) {
        sm2Contact(['content' => "Private words number {$i}."]);
    }

    $response = $this->actingAs(sm2Admin())->get(route('administrator.support_messages'))->assertOk()
        ->assertInertia(fn ($page) => $page->component('Admin/SupportMessages')->has('messages.data', 20)->where('messages.meta.total', 21));

    expect($response->getContent())->not->toContain('Private words');
    expect(array_keys(sm2Rows($this, sm2Admin())['data'][0]))->toBe(['id', 'reference', 'type', 'typeLabel', 'sender', 'status', 'createdAt']);
    expect(sm2Ids(sm2Rows($this, sm2Admin(), ['page' => 2])))->toHaveCount(1);
});

test('by default: open HELP first, then the other open ones oldest first, then handled ones newest first', function () {
    $handledOld = sm2Contact(['created_at' => now()->subDays(9), 'status' => 'handled']);
    $openOld = sm2Contact(['created_at' => now()->subDays(8)]);
    $helpNew = sm2Contact(['type' => 'HELP', 'created_at' => now()->subDays(1)]);
    $handledNew = sm2Contact(['type' => 'HELP', 'created_at' => now()->subDays(2), 'status' => 'handled']);
    $openNew = sm2Contact(['type' => 'SUGGESTION', 'created_at' => now()->subDays(3)]);
    $helpOld = sm2Contact(['type' => 'HELP', 'created_at' => now()->subDays(5)]);

    expect(sm2Ids(sm2Rows($this, sm2Admin())))->toBe([$helpOld->id, $helpNew->id, $openOld->id, $openNew->id, $handledNew->id, $handledOld->id])
        ->and(sm2Ids(sm2Rows($this, sm2Admin(), ['status' => 'open'])))->toBe([$helpOld->id, $helpNew->id, $openOld->id, $openNew->id])
        ->and(sm2Ids(sm2Rows($this, sm2Admin(), ['status' => 'handled'])))->toBe([$handledNew->id, $handledOld->id]);
});

test('the list filters by status, type, the day sent and the search', function () {
    $sender = User::factory()->adult()->create(['firstName' => 'Kwesi', 'lastName' => 'Boateng', 'username' => 'kwesi_b']);
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create(['firstName' => 'Efua', 'username' => 'efua_c'])->id]);
    $guest = sm2Contact(['name' => 'Ama Mensah', 'email' => 'ama@example.com', 'created_at' => now()->subDays(10)]);
    $account = sm2Contact(['type' => 'HELP'], $sender);
    $asCounsellor = sm2Contact(['type' => 'SUGGESTION'], $counsellor->user);
    $asCounsellor->forceFill(['addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id])->save();
    $handled = sm2Contact(['status' => 'handled', 'name' => 'Yaw']);
    $admin = sm2Admin();

    expect(sm2Ids(sm2Rows($this, $admin, ['type' => 'HELP'])))->toBe([$account->id])
        ->and(sm2Ids(sm2Rows($this, $admin, ['status' => 'handled'])))->toBe([$handled->id])
        ->and(sm2Ids(sm2Rows($this, $admin, ['search' => 'Mensah'])))->toBe([$guest->id])
        ->and(sm2Ids(sm2Rows($this, $admin, ['search' => 'ama@example'])))->toBe([$guest->id])
        ->and(sm2Ids(sm2Rows($this, $admin, ['search' => 'kwesi_b'])))->toBe([$account->id])
        ->and(sm2Ids(sm2Rows($this, $admin, ['search' => 'Efua'])))->toBe([$asCounsellor->id])
        ->and(sm2Ids(sm2Rows($this, $admin, ['search' => $account->reference])))->toBe([$account->id])
        ->and(sm2Ids(sm2Rows($this, $admin, ['search' => '#'.$account->id])))->toContain($account->id)
        ->and(sm2Ids(sm2Rows($this, $admin, ['from' => now()->subDays(11)->format('Y-m-d'), 'to' => now()->subDays(9)->format('Y-m-d')])))->toBe([$guest->id])
        ->and(sm2Ids(sm2Rows($this, $admin, ['type' => 'NOPE'])))->toHaveCount(4);

    $row = collect(sm2Rows($this, $admin)['data'])->firstWhere('id', $account->id);
    expect($row['sender'])->toBe(['kind' => 'account', 'name' => $sender->name, 'username' => 'kwesi_b', 'asCounsellor' => false])
        ->and($row['typeLabel'])->toBe('Problem using TalkTherapy');
    expect(collect(sm2Rows($this, $admin)['data'])->firstWhere('id', $guest->id)['sender'])->toBe(['kind' => 'guest', 'name' => 'Ama Mensah']);
});

test('opening a message shows it and records the read, owned by the sender; the list records nothing', function () {
    $sender = User::factory()->adult()->create();
    $contact = sm2Contact(['content' => "Line one.\n<script>alert(1)</script>"], $sender);
    $admin = sm2Admin();

    sm2Rows($this, $admin);
    expect(AdminContentAccess::count())->toBe(0);

    $this->actingAs($admin)->get(route('administrator.support_messages.show', ['contact' => $contact->id]))->assertOk()
        ->assertInertia(fn ($page) => $page->component('Admin/SupportMessage')
            ->where('message.reference', $contact->reference)
            ->where('message.content', "Line one.\n<script>alert(1)</script>")
            ->where('message.sender.email', $sender->email)
            ->where('message.about', null));

    $access = AdminContentAccess::sole();
    expect($access->resource)->toBe(AdminContentAccess::CONTACT_MESSAGE)
        ->and($access->admin_user_id)->toBe($admin->id)
        ->and($access->subject_type)->toBe($contact->getMorphClass())
        ->and($access->subject_id)->toBe($contact->id);

    // Every opening.
    $this->actingAs($admin)->get(route('administrator.support_messages.show', ['contact' => $contact->id]))->assertOk();
    expect(AdminContentAccess::count())->toBe(2);
});

test('a guest\'s message is recorded when opened too, and an administrator opening their own is not', function () {
    $admin = sm2Admin();
    $guest = sm2Contact();
    $own = sm2Contact([], $admin);

    $this->actingAs($admin)->get(route('administrator.support_messages.show', ['contact' => $guest->id]))->assertOk();
    $this->actingAs($admin)->get(route('administrator.support_messages.show', ['contact' => $own->id]))->assertOk();

    expect(AdminContentAccess::pluck('subject_id')->all())->toBe([$guest->id]);
});

test('a missing message sends the administrator back to the inbox', function () {
    $this->actingAs(sm2Admin())->get(route('administrator.support_messages.show', ['contact' => 999999]))
        ->assertRedirect(route('administrator.support_messages'));
});

test('the message page names what it is about by kind and number only', function () {
    $sender = User::factory()->adult()->create();
    $therapy = Therapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $sender->id, 'public' => false, 'name' => 'My private therapy']);
    $contact = sm2Contact([], $sender);
    $contact->about()->associate($therapy)->save();

    $this->actingAs(sm2Admin())->get(route('administrator.support_messages.show', ['contact' => $contact->id]))
        ->assertInertia(fn ($page) => $page->where('message.about.label', "Therapy #{$therapy->id}"))
        ->assertDontSee('My private therapy');
});

test('an administrator marks a message handled and reopens it, each step recorded', function () {
    $contact = sm2Contact();
    $admin = sm2Admin();
    $other = sm2Admin();

    $this->actingAs($admin)->post(route('administrator.support_messages.transition', ['contact' => $contact->id]), ['status' => 'handled'])
        ->assertRedirect()->assertSessionHasNoErrors();

    $contact->refresh();
    expect($contact->status)->toBe(ContactStatusEnum::handled)
        ->and($contact->handled_by)->toBe($admin->id)
        ->and($contact->handled_at)->not->toBeNull();

    $this->actingAs($other)->post(route('administrator.support_messages.transition', ['contact' => $contact->id]), ['status' => 'open'])
        ->assertSessionHasNoErrors();

    $contact->refresh();
    expect($contact->status)->toBe(ContactStatusEnum::open)
        ->and($contact->handled_by)->toBeNull()
        ->and($contact->handled_at)->toBeNull()
        ->and(ContactEvent::query()->orderBy('id')->get(['event', 'user_id'])->toArray())->toBe([
            ['event' => 'handled', 'user_id' => $admin->id],
            ['event' => 'reopened', 'user_id' => $other->id],
        ]);

    $this->actingAs($admin)->get(route('administrator.support_messages.show', ['contact' => $contact->id]))
        ->assertInertia(fn ($page) => $page->has('message.events', 2)->where('message.events.0.event', 'reopened'));
});

test('a message already handled can\'t be marked handled again, nor an open one reopened', function () {
    $contact = sm2Contact();
    $admin = sm2Admin();

    $this->actingAs($admin)->post(route('administrator.support_messages.transition', ['contact' => $contact->id]), ['status' => 'open'])
        ->assertSessionHasErrors(['alert' => 'This message is already open.']);
    $this->actingAs($admin)->post(route('administrator.support_messages.transition', ['contact' => $contact->id]), ['status' => 'handled'])->assertSessionHasNoErrors();
    $this->actingAs($admin)->post(route('administrator.support_messages.transition', ['contact' => $contact->id]), ['status' => 'handled'])
        ->assertSessionHasErrors(['alert' => 'This message has already been marked handled.']);
    $this->actingAs($admin)->post(route('administrator.support_messages.transition', ['contact' => $contact->id]), ['status' => 'closed'])
        ->assertSessionHasErrors('status');

    expect(ContactEvent::count())->toBe(1);

    expect(fn () => TransitionContactStatusAction::new()->execute(User::factory()->adult()->create(), $contact, ContactStatusEnum::open))
        ->toThrow(ContactException::class);
});

test('the sidebar badge and the overview count the open messages, and change straight away', function () {
    $admin = sm2Admin();
    sm2Contact(['status' => 'handled']);
    $open = sm2Contact();

    expect(GetAdminToDoCountsAction::new()->badges($admin)['supportMessages'])->toBe(1);

    $this->actingAs($admin)->post(route('administrator.support_messages.transition', ['contact' => $open->id]), ['status' => 'handled']);
    expect(GetAdminToDoCountsAction::new()->badges($admin)['supportMessages'])->toBe(0);

    auth()->logout();
    $this->postJson(route('support.messages.store'), ['type' => 'HELP', 'content' => 'I cannot open my session.', 'name' => 'Ama', 'email' => 'ama@example.com'])->assertOk();
    expect(GetAdminToDoCountsAction::new()->badges($admin)['supportMessages'])->toBe(1);

    $this->actingAs($admin)->get(route('administrator'))->assertInertia(fn ($page) => $page->where('toDo', function ($items) {
        $item = collect($items)->firstWhere('key', 'supportMessages');

        return $item['count'] === 1 && $item['route'] === 'administrator.support_messages' && $item['params'] === ['status' => 'open'];
    }));
});

test('the sender sees an administrator opening their message on "What we hold about you"; others don\'t', function () {
    $sender = User::factory()->adult()->create();
    $someone = User::factory()->adult()->create();
    $contact = sm2Contact([], $sender);

    $this->actingAs(sm2Admin())->get(route('administrator.support_messages.show', ['contact' => $contact->id]))->assertOk();

    expect(YourDataScope::teamAccess($sender, null)->pluck('resource')->all())->toBe([AdminContentAccess::CONTACT_MESSAGE])
        ->and(YourDataScope::teamAccess($someone, null)->count())->toBe(0);
});

test('an older message sent as a counsellor profile counts as the counsellor\'s', function () {
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
    $contact = sm2Contact([], $counsellor->user);
    $contact->forceFill(['addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id])->save();

    $this->actingAs(sm2Admin())->get(route('administrator.support_messages.show', ['contact' => $contact->id]))->assertOk();

    expect(YourDataScope::teamAccess($counsellor->user, $counsellor)->count())->toBe(1);
});

test('the read log names a support message, and a deleted one', function () {
    $super = sm2Admin(super: true);
    $contact = sm2Contact();
    $gone = sm2Contact();

    $this->actingAs(sm2Admin())->get(route('administrator.support_messages.show', ['contact' => $contact->id]));
    $this->actingAs(sm2Admin())->get(route('administrator.support_messages.show', ['contact' => $gone->id]));
    $gone->delete();

    $rows = collect($this->actingAs($super)->get(route('administrator.content-accesses'))->assertOk()->viewData('page')['props']['accesses']['data']);

    expect($rows->pluck('subject')->sort()->values()->all())->toBe(['Support message '.$contact->reference, 'a deleted support message'])
        ->and($rows->pluck('resourceLabel')->unique()->values()->all())->toBe(['a support message']);
});
