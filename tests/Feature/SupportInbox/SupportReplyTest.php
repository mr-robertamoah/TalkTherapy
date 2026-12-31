<?php

use App\Actions\Contact\ReplyToContactAction;
use App\Enums\AdministratorTypeEnum;
use App\Enums\ContactStatusEnum;
use App\Http\Middleware\EnsureUserIsAdmin;
use App\Models\AdminContentAccess;
use App\Models\Administrator;
use App\Models\Contact;
use App\Models\ContactEvent;
use App\Models\User;
use App\Notifications\ContactReplyNotification;
use App\Support\NotificationCenter;
use Illuminate\Mail\Markdown;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;

// SCRUM-582 (SCRUM-560 M4): administrators reply to a support message, as often as needed. Each reply is kept in its
// history and emailed to the sender (Reply-To the support address, signed by the team, never the administrator's
// name); someone with an account gets an in-app notice too. An email that can't be sent marks its reply. Helpers are
// file-local and smr-prefixed (--parallel).

function smrAdmin(array $attributes = []): User
{
    return User::factory()->adult()->has(Administrator::factory()->state(['type' => AdministratorTypeEnum::normal->value]))->create($attributes);
}

function smrContact(array $attributes = [], ?User $sender = null): Contact
{
    $contact = Contact::factory()->make(array_intersect_key($attributes, array_flip(['type', 'name', 'email', 'organisation', 'content'])));
    if ($sender) {
        $contact->forceFill(['name' => null, 'email' => null]);
        $contact->addedby()->associate($sender);
    }
    $contact->forceFill(array_diff_key($attributes, array_flip(['type', 'name', 'email', 'organisation', 'content'])))->save();

    return $contact->refresh();
}

function smrReply($test, User $admin, Contact $contact, mixed $body)
{
    return $test->actingAs($admin)->post(route('administrator.support_messages.reply', ['contact' => $contact->id]), ['body' => $body]);
}

// The email the sender would get, as HTML and as plain text.
function smrRender(Contact $contact, object $notifiable): array
{
    $mail = (new ContactReplyNotification(ContactEvent::query()->where('contact_id', $contact->id)->latest('id')->firstOrFail()->setRelation('contact', $contact)))->toMail($notifiable);

    return [$mail, (string) $mail->render(), (string) app(Markdown::class)->renderText($mail->markdown, $mail->data())];
}

beforeEach(function () {
    config(['support.email' => 'help@talktherapy.test']);
});

test('a reply needs words, at most 5000 characters, and a refused one goes back to the message', function () {
    Notification::fake();
    $contact = smrContact();
    $admin = smrAdmin();
    $show = route('administrator.support_messages.show', ['contact' => $contact->id]);

    foreach (['', '   ', null, str_repeat('a', 5001), ['an array']] as $body) {
        smrReply($this, $admin, $contact, $body)->assertRedirect($show)->assertSessionHasErrors('body');
    }
    expect(ContactEvent::count())->toBe(0);
    Notification::assertNothingSent();

    smrReply($this, $admin, $contact, str_repeat('a', 5000))->assertRedirect($show)->assertSessionHasNoErrors();
    expect(ContactEvent::sole()->body)->toHaveLength(5000);
});

test('only an administrator can reply: anyone else is sent home, a guest to log in', function () {
    Notification::fake();
    $contact = smrContact();
    $url = route('administrator.support_messages.reply', ['contact' => $contact->id]);

    $this->actingAs(User::factory()->adult()->create())->post($url, ['body' => 'Hello'])
        ->assertRedirect(route('home'))->assertSessionHas('message', EnsureUserIsAdmin::MESSAGE);
    $this->actingAs(User::factory()->adult()->create())->postJson($url, ['body' => 'Hello'])->assertForbidden();
    auth()->logout();
    $this->post($url, ['body' => 'Hello'])->assertRedirect(route('login'));

    expect(ContactEvent::count())->toBe(0);
    Notification::assertNothingSent();
});

test('several replies, by different administrators, are each kept in the history; the status never changes', function () {
    Notification::fake();
    $contact = smrContact();
    $first = smrAdmin();
    $second = smrAdmin();

    smrReply($this, $first, $contact, "  Thanks for writing.\n\nWe are looking into it.  ")->assertSessionHasNoErrors();
    smrReply($this, $second, $contact, 'It is fixed now.')->assertSessionHasNoErrors();
    expect($contact->fresh()->status)->toBe(ContactStatusEnum::open);

    $contact->forceFill(['status' => ContactStatusEnum::handled, 'handled_at' => now(), 'handled_by' => $first->id])->save();
    smrReply($this, $first, $contact, 'One more thing.')->assertSessionHasNoErrors();
    expect($contact->fresh()->status)->toBe(ContactStatusEnum::handled);

    expect(ContactEvent::orderBy('id')->get(['user_id', 'event', 'body'])->toArray())->toBe([
        ['user_id' => $first->id, 'event' => 'replied', 'body' => "Thanks for writing.\n\nWe are looking into it."],
        ['user_id' => $second->id, 'event' => 'replied', 'body' => 'It is fixed now.'],
        ['user_id' => $first->id, 'event' => 'replied', 'body' => 'One more thing.'],
    ]);

    $this->actingAs($first)->get(route('administrator.support_messages.show', ['contact' => $contact->id]))->assertOk()
        ->assertInertia(fn ($page) => $page->has('message.events', 3)
            ->where('message.events.0.body', 'One more thing.')
            ->where('message.events.0.mailFailed', false)
            ->where('message.events.1.by', $second->name)
            ->where('message.canReply', true));
});

test('a guest\'s reply is emailed to the address they gave, with no in-app notice', function () {
    Notification::fake();
    $contact = smrContact(['email' => 'ama@example.com', 'name' => 'Ama']);

    smrReply($this, smrAdmin(), $contact, 'Hello Ama.')->assertSessionHasNoErrors();

    Notification::assertSentOnDemand(ContactReplyNotification::class, fn ($notification, $channels, AnonymousNotifiable $notifiable) => $notifiable->routes['mail'] === 'ama@example.com' && $channels === ['mail']);
    Notification::assertSentOnDemandTimes(ContactReplyNotification::class, 1);
    expect(DB::table('notifications')->count())->toBe(0);
});

test('someone with an account gets the email at their account\'s address and an in-app notice', function () {
    Notification::fake();
    $sender = User::factory()->adult()->create();
    $contact = smrContact(['type' => 'HELP'], $sender);

    smrReply($this, smrAdmin(), $contact, 'Hello.')->assertSessionHasNoErrors();

    Notification::assertSentTo($sender, ContactReplyNotification::class, fn ($notification, $channels) => $channels === ['mail']);
    Notification::assertSentTo($sender, ContactReplyNotification::class, fn ($notification, $channels) => $channels === ['database']);
    Notification::assertSentToTimes($sender, ContactReplyNotification::class, 2);
    Notification::assertSentOnDemandTimes(ContactReplyNotification::class, 0);
});

test('without fakes: the email goes and the in-app notice is stored, showing the type and reference only', function () {
    $sender = User::factory()->adult()->create();
    $contact = smrContact(['type' => 'HELP', 'content' => 'My private words.'], $sender);

    smrReply($this, smrAdmin(), $contact, 'Our private reply.')->assertSessionHasNoErrors();

    $row = DB::table('notifications')->sole();
    expect($row->type)->toBe(ContactReplyNotification::class)
        ->and($row->notifiable_id)->toBe($sender->id)
        ->and($row->data)->not->toContain('private');

    $item = $this->actingAs($sender)->getJson(route('notifications.index'))->assertOk()->json('notifications.0');
    expect($item['title'])->toBe('TalkTherapy support replied')
        ->and($item['message'])->toContain($contact->reference)->toContain('Problem using TalkTherapy')->not->toContain('private')
        ->and($item['url'])->toBe(url('/support').'#contact');
    expect(NotificationCenter::ADMIN_ONLY)->not->toContain(ContactReplyNotification::class);
});

test('a closed account still gets the email but no in-app notice; an erased one can\'t be replied to', function () {
    Notification::fake();
    $sender = User::factory()->adult()->create();
    $contact = smrContact([], $sender);
    $sender->delete();

    smrReply($this, smrAdmin(), $contact, 'Hello.')->assertSessionHasNoErrors();
    Notification::assertSentToTimes($sender, ContactReplyNotification::class, 1);
    Notification::assertSentTo($sender, ContactReplyNotification::class, fn ($notification, $channels) => $channels === ['mail']);

    $sender->forceFill(['anonymised_at' => now()])->saveQuietly();
    $admin = smrAdmin();
    $this->actingAs($admin)->followingRedirects()->post(route('administrator.support_messages.reply', ['contact' => $contact->id]), ['body' => 'Again.'])
        ->assertOk()->assertInertia(fn ($page) => $page->where('errors.alert', ReplyToContactAction::NO_ADDRESS)->where('message.canReply', false)->where('message.cannotReplyReason', ReplyToContactAction::NO_ADDRESS));
    expect(ContactEvent::count())->toBe(1);
});

test('a verified account\'s email has the reply, their message, the reference and the support link; Reply-To support; no admin name', function () {
    $admin = smrAdmin(['firstName' => 'Zebedee', 'lastName' => 'Quartermaine']);
    $sender = User::factory()->adult()->create(['firstName' => 'Ama', 'lastName' => 'Owusu']);
    $contact = smrContact(['content' => "My question\nsecond line"], $sender);

    Notification::fake();
    smrReply($this, $admin, $contact, "First line of our reply.\nSecond line.")->assertSessionHasNoErrors();

    [$mail, $html, $text] = smrRender($contact, $sender);

    expect($mail->replyTo)->toBe([['help@talktherapy.test', 'TalkTherapy support']])
        ->and($mail->subject)->toContain($contact->reference)
        ->and($mail->actionUrl)->toBe(url('/support').'#contact');
    foreach ([$html, $text] as $body) {
        expect($body)->toContain('First line of our reply.')->toContain('Second line.')
            ->toContain('You wrote to us:')->toContain('My question')->toContain('second line')
            ->toContain($contact->reference)->toContain('TalkTherapy support')->toContain('Hello Ama Owusu!')
            ->not->toContain('Zebedee')->not->toContain('Quartermaine');
    }
});

test('a guest\'s or an unverified account\'s email leaves out their message and typed name (an unverified address)', function () {
    Notification::fake();
    $admin = smrAdmin();
    $guest = smrContact(['name' => 'Click evil.test now', 'email' => 'victim@example.com', 'content' => 'Attacker written words for the victim']);
    $unverified = User::factory()->adult()->unverified()->create();
    $account = smrContact(['content' => 'Attacker written words for the victim'], $unverified);

    smrReply($this, $admin, $guest, 'Our reply.')->assertSessionHasNoErrors();
    smrReply($this, $admin, $account, 'Our reply.')->assertSessionHasNoErrors();

    foreach ([[$guest, (new AnonymousNotifiable)->route('mail', 'victim@example.com')], [$account, $unverified]] as [$contact, $notifiable]) {
        [, $html, $text] = smrRender($contact, $notifiable);
        foreach ([$html, $text] as $body) {
            expect($body)->toContain('Our reply.')->toContain($contact->reference)->toContain('General question')
                ->not->toContain('Attacker written')->not->toContain('You wrote to us')->not->toContain('evil.test')->toContain('Hello!');
        }
    }
});

test('the reply form says when the address has not been verified', function () {
    $admin = smrAdmin();
    $show = fn (Contact $contact) => $this->actingAs($admin)->get(route('administrator.support_messages.show', ['contact' => $contact->id]))->assertOk();

    $show(smrContact())->assertInertia(fn ($page) => $page->where('message.replyAddressNote', __('mail.support_reply.unverified_guest')));
    $show(smrContact([], User::factory()->adult()->unverified()->create()))->assertInertia(fn ($page) => $page->where('message.replyAddressNote', __('mail.support_reply.unverified_account')));
    $show(smrContact([], User::factory()->adult()->create()))->assertInertia(fn ($page) => $page->where('message.replyAddressNote', null));
    expect(__('mail.support_reply.unverified_guest'))->toStartWith('This address was typed by a guest and has not been verified.');
});

test('a reply\'s words are escaped in the email and passed as plain text to the page', function () {
    Notification::fake();
    $contact = smrContact();
    $admin = smrAdmin();
    $evil = "<script>alert(1)</script>\n# Heading [link](https://evil.test)";

    smrReply($this, $admin, $contact, $evil)->assertSessionHasNoErrors();

    [, $html] = smrRender($contact, (new AnonymousNotifiable)->route('mail', $contact->email));
    expect($html)->not->toContain('<script>alert(1)</script>')->toContain('&lt;script&gt;')
        ->not->toContain('href="https://evil.test"')->not->toContain('<h1>Heading');

    $response = $this->actingAs($admin)->get(route('administrator.support_messages.show', ['contact' => $contact->id]))->assertOk()
        ->assertInertia(fn ($page) => $page->where('message.events.0.body', $evil));
    expect($response->getContent())->not->toContain('<script>alert(1)</script>');
});

test('an email that could not be sent marks its reply, shown on the message page', function () {
    Notification::fake();
    $contact = smrContact();
    $admin = smrAdmin();

    smrReply($this, $admin, $contact, 'First.');
    smrReply($this, $admin, $contact, 'Second.');
    [$first, $second] = ContactEvent::orderBy('id')->get()->all();

    $notification = new ContactReplyNotification($second->setRelation('contact', $contact));
    (new SendQueuedNotifications((new AnonymousNotifiable)->route('mail', $contact->email), $notification, ['mail']))->failed(new RuntimeException('SMTP down'));

    expect($second->fresh()->mail_failed_at)->not->toBeNull()
        ->and($first->fresh()->mail_failed_at)->toBeNull();

    $this->actingAs($admin)->get(route('administrator.support_messages.show', ['contact' => $contact->id]))->assertOk()
        ->assertInertia(fn ($page) => $page->where('message.events.0.mailFailed', true)->where('message.events.1.mailFailed', false));
});

test('a reply erased before its email went sends nothing', function () {
    $contact = smrContact();
    $reply = ContactEvent::create(['contact_id' => $contact->id, 'user_id' => smrAdmin()->id, 'event' => ContactEvent::REPLIED, 'body' => 'Hi']);
    $notification = new ContactReplyNotification($reply->setRelation('contact', $contact));
    $reply->delete();

    expect($notification->shouldSend((new AnonymousNotifiable)->route('mail', $contact->email), 'mail'))->toBeFalse();
});

test('replying, and a refused reply, show the message again without recording another read', function () {
    Notification::fake();
    $contact = smrContact();
    $admin = smrAdmin();

    $this->actingAs($admin)->get(route('administrator.support_messages.show', ['contact' => $contact->id]))->assertOk();
    expect(AdminContentAccess::count())->toBe(1);

    $this->actingAs($admin)->followingRedirects()->post(route('administrator.support_messages.reply', ['contact' => $contact->id]), ['body' => 'Hello.'])
        ->assertOk()->assertInertia(fn ($page) => $page->component('Admin/SupportMessage')->has('message.events', 1));
    $this->actingAs($admin)->followingRedirects()->post(route('administrator.support_messages.reply', ['contact' => $contact->id]), ['body' => ''])
        ->assertOk()->assertInertia(fn ($page) => $page->component('Admin/SupportMessage')->has('errors.body'));

    expect(AdminContentAccess::count())->toBe(1);
});

test('a reply posted without opening the message first still records the look', function () {
    Notification::fake();
    $contact = smrContact();

    $this->actingAs(smrAdmin())->followingRedirects()->post(route('administrator.support_messages.reply', ['contact' => $contact->id]), ['body' => 'Hello.'])
        ->assertOk();

    expect(AdminContentAccess::count())->toBe(1);
});

test('a reply to a missing message goes back to the inbox', function () {
    Notification::fake();

    $this->actingAs(smrAdmin())->followingRedirects()->post(route('administrator.support_messages.reply', ['contact' => 999999]), ['body' => 'Hello.'])
        ->assertOk()->assertInertia(fn ($page) => $page->component('Admin/SupportMessages')->where('failureAlert', 'That support message no longer exists.'));
    Notification::assertNothingSent();
});

test('the page gets the reply limit from the server', function () {
    $this->actingAs(smrAdmin())->get(route('administrator.support_messages.show', ['contact' => smrContact()->id]))->assertOk()
        ->assertInertia(fn ($page) => $page->where('message.replyMax', 5000)->where('message.cannotReplyReason', null));
});

test('without fakes: a closed (not yet anonymised) account still gets the email, and no in-app notice', function () {
    $sender = User::factory()->adult()->create();
    $contact = smrContact([], $sender);
    $sender->delete();
    $sent = [];
    Event::listen(NotificationSent::class, function (NotificationSent $event) use (&$sent) {
        $sent[] = [$event->channel, $event->notifiable->id ?? null];
    });

    smrReply($this, smrAdmin(), $contact, 'Hello.')->assertSessionHasNoErrors();

    expect($sent)->toBe([['mail', $sender->id]])
        ->and(DB::table('notifications')->count())->toBe(0)
        ->and(ContactEvent::sole()->mail_failed_at)->toBeNull();
});

test('an account anonymised before the email went: nothing is sent and the reply is marked not delivered', function () {
    $sender = User::factory()->adult()->create();
    $contact = smrContact([], $sender);
    $reply = ContactEvent::create(['contact_id' => $contact->id, 'user_id' => smrAdmin()->id, 'event' => ContactEvent::REPLIED, 'body' => 'Hi']);
    $notification = new ContactReplyNotification($reply->setRelation('contact', $contact));
    $sender->forceFill(['anonymised_at' => now(), 'email' => null])->saveQuietly();

    expect($notification->shouldSend($sender->fresh(), 'mail'))->toBeFalse()
        ->and($reply->fresh()->mail_failed_at)->not->toBeNull()
        ->and($notification->shouldSend($sender->fresh(), ContactReplyNotification::IN_APP))->toBeTrue();
});

test('a failure after the reply is saved is reported, not shown as an error; a failed email marks the reply', function () {
    Exceptions::fake();
    $sender = User::factory()->adult()->create();
    $contact = smrContact([], $sender);
    Event::listen(NotificationSending::class, fn () => throw new RuntimeException('transport down'));

    $this->actingAs(smrAdmin())->followingRedirects()->post(route('administrator.support_messages.reply', ['contact' => $contact->id]), ['body' => 'Hello.'])
        ->assertOk()->assertInertia(fn ($page) => $page->component('Admin/SupportMessage')->missing('errors.alert')
        ->where('message.events.0.mailFailed', true));

    expect(ContactEvent::sole()->body)->toBe('Hello.');
    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'transport down');
});
