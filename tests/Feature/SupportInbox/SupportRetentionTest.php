<?php

use App\Actions\Contact\PruneContactMessagesAction;
use App\Actions\Contact\ReplyToContactAction;
use App\Actions\User\AnonymiseClosedAccountAction;
use App\Enums\AdministratorTypeEnum;
use App\Enums\ContactStatusEnum;
use App\Enums\ContactTypeEnum;
use App\Exceptions\ContactException;
use App\Models\AdminContentAccess;
use App\Models\Administrator;
use App\Models\Contact;
use App\Models\ContactEvent;
use App\Models\Counsellor;
use App\Models\Therapy;
use App\Models\User;
use App\Notifications\ContactMessageReceivedAdminNotification;
use Database\Seeders\SupportInboxDemoSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

// SCRUM-584 (SCRUM-560 M6): handled support messages are deleted (with their history and replies) a year after they were
// handled, never an open one; failed queue jobs (which hold guests' addresses) are pruned; closing an account erases the
// person's support messages; the privacy policy says so; and the local demo seed. Helpers are file-local and
// smp-prefixed (--parallel).

function smpAdmin(array $attributes = []): User
{
    return User::factory()->adult()->has(Administrator::factory()->state(['type' => AdministratorTypeEnum::normal->value]))->create($attributes);
}

// A message (a guest's, or $sender's), with $events [event, user] in its history.
function smpContact(array $attributes = [], ?object $sender = null, array $events = []): Contact
{
    $contact = Contact::factory()->make();
    if ($sender) {
        $contact->forceFill(['name' => null, 'email' => null]);
        $contact->addedby()->associate($sender);
    }
    $contact->forceFill($attributes)->save();

    foreach ($events as [$event, $user]) {
        ContactEvent::query()->create(['contact_id' => $contact->id, 'user_id' => $user?->id, 'event' => $event,
            'body' => $event === ContactEvent::REPLIED ? 'Here is how to do that.' : null]);
    }

    return $contact->refresh();
}

function smpHandled(int $daysAgo, ?User $admin = null, ?object $sender = null): Contact
{
    $admin ??= smpAdmin();

    $contact = smpContact(['status' => ContactStatusEnum::handled, 'handled_at' => now()->subDays($daysAgo), 'handled_by' => $admin->id],
        $sender, [[ContactEvent::REPLIED, $admin], [ContactEvent::HANDLED, $admin]]);
    // Its history happened when it was handled (a later step restarts the clock).
    ContactEvent::query()->where('contact_id', $contact->id)->update(['created_at' => now()->subDays($daysAgo)]);

    return $contact;
}

function smpClosedAndErased(User $user): void
{
    $user->delete();
    $user->forceFill(['deleted_at' => now()->subDays(config('user.closed_account_retention_days') + 1)])->saveQuietly();
    expect(AnonymiseClosedAccountAction::new()->execute($user->fresh()))->toBeTrue();
}

function smpScheduled(string $name): ?object
{
    return collect(app(Schedule::class)->events())->first(fn ($event) => $event->description === $name);
}

beforeEach(function () {
    config(['support.message_retention_days' => 365]);
});

test('a message handled over a year ago is deleted with its history and replies; a recently handled one stays', function () {
    $old = smpHandled(366);
    $recent = smpHandled(300);
    $other = ContactEvent::query()->where('contact_id', $recent->id)->count();

    expect(PruneContactMessagesAction::new()->execute())->toBe(1)
        ->and(Contact::query()->find($old->id))->toBeNull()
        ->and(ContactEvent::query()->where('contact_id', $old->id)->count())->toBe(0)
        ->and(Contact::query()->find($recent->id))->not->toBeNull()
        ->and(ContactEvent::query()->where('contact_id', $recent->id)->count())->toBe($other);
});

test('an open message is never deleted, however old -- nor one reopened after being handled long ago', function () {
    $admin = smpAdmin();
    $open = smpContact(['created_at' => now()->subYears(3)]);
    $reopened = smpContact(['created_at' => now()->subYears(2), 'status' => ContactStatusEnum::open, 'handled_at' => null],
        events: [[ContactEvent::HANDLED, $admin], [ContactEvent::REOPENED, $admin]]);
    ContactEvent::query()->where('contact_id', $reopened->id)->update(['created_at' => now()->subYears(2)]);

    expect(PruneContactMessagesAction::new()->execute())->toBe(0)
        ->and(Contact::query()->whereKey([$open->id, $reopened->id])->count())->toBe(2)
        ->and(ContactEvent::query()->where('contact_id', $reopened->id)->count())->toBe(2);
});

test('the period follows the setting, and a missing or too short one deletes nothing and logs an error', function () {
    $handled = smpHandled(100);

    $refused = [null, '', 'abc', 0, 7, PruneContactMessagesAction::MINIMUM_DAYS - 1];
    Log::spy();
    foreach ($refused as $configured) {
        config(['support.message_retention_days' => $configured]);

        expect(PruneContactMessagesAction::new()->execute())->toBe(0)
            ->and(Contact::query()->find($handled->id))->not->toBeNull();
    }
    Log::shouldHaveReceived('error')->times(count($refused))->withArgs(fn ($message) => str_contains($message, 'CONTACT_MESSAGE_RETENTION_DAYS'));

    config(['support.message_retention_days' => 90]);
    expect(PruneContactMessagesAction::new()->execute())->toBe(1)
        ->and(Contact::query()->find($handled->id))->toBeNull();
});

test('the prune never logs what a message said or who sent it', function () {
    smpHandled(400);
    $guest = smpContact(['status' => ContactStatusEnum::handled, 'handled_at' => now()->subDays(400), 'content' => 'SMP-SECRET words here', 'email' => 'smp.guest@example.com']);
    Log::spy();

    expect(PruneContactMessagesAction::new()->execute())->toBe(2);
    Log::shouldHaveReceived('info')->once()->withArgs(fn ($message, $context) => $message === 'Support messages pruned.'
        && ! str_contains(json_encode($context), 'SMP-SECRET') && ! str_contains(json_encode($context), $guest->email));
});

test('the prune and the failed-jobs prune are scheduled daily on one server without overlapping', function () {
    $prune = smpScheduled('prune-contact-messages');
    $failed = smpScheduled('prune-failed-jobs');

    expect($prune)->not->toBeNull()
        ->and($prune->expression)->toBe('15 3 * * *')
        ->and($prune->onOneServer)->toBeTrue()
        ->and($prune->withoutOverlapping)->toBeTrue()
        ->and($failed)->not->toBeNull()
        ->and($failed->command)->toContain('queue:prune-failed --hours=720')
        ->and($failed->expression)->toBe('45 3 * * *')
        ->and($failed->onOneServer)->toBeTrue();
});

test('the prune-failed command removes failed jobs older than 30 days only', function () {
    $row = fn (int $hoursAgo) => DB::table('failed_jobs')->insertGetId(['uuid' => (string) str()->uuid(), 'connection' => 'database', 'queue' => 'default',
        'payload' => '{"to":"smp.guest@example.com"}', 'exception' => 'boom', 'failed_at' => now()->subHours($hoursAgo)]);
    $old = $row(721);
    $recent = $row(700);

    $this->artisan('queue:prune-failed --hours=720')->assertSuccessful();

    expect(DB::table('failed_jobs')->where('id', $old)->exists())->toBeFalse()
        ->and(DB::table('failed_jobs')->where('id', $recent)->exists())->toBeTrue();
});

test('erasing a closed account deletes its support messages and their replies -- as itself and as its counsellor profile -- and nobody else\'s', function () {
    $admin = smpAdmin();
    $user = User::factory()->adult()->create();
    $counsellor = Counsellor::factory()->create(['user_id' => $user->id]);
    $own = smpContact(sender: $user, events: [[ContactEvent::REPLIED, $admin]]);
    $handled = smpHandled(10, $admin, $user);
    $asCounsellor = smpContact(sender: $counsellor, events: [[ContactEvent::REPLIED, $admin]]);
    $someoneElse = smpContact(sender: User::factory()->adult()->create(), events: [[ContactEvent::REPLIED, $admin]]);
    $guest = smpContact(['email' => 'smp.other.guest@example.com']);

    smpClosedAndErased($user);

    expect(Contact::query()->whereKey([$own->id, $handled->id, $asCounsellor->id])->count())->toBe(0)
        ->and(ContactEvent::query()->whereIn('contact_id', [$own->id, $handled->id, $asCounsellor->id])->count())->toBe(0)
        ->and(Contact::query()->whereKey([$someoneElse->id, $guest->id])->count())->toBe(2)
        ->and(ContactEvent::query()->where('contact_id', $someoneElse->id)->count())->toBe(1)
        ->and(Contact::query()->find($guest->id)->email)->toBe('smp.other.guest@example.com');
});

test('erasing an administrator\'s closed account keeps what they did on other people\'s messages, shown as a deleted user', function () {
    $admin = smpAdmin();
    $contact = smpHandled(10, $admin, User::factory()->adult()->create());
    $viewer = smpAdmin();

    smpClosedAndErased($admin);

    $events = ContactEvent::query()->where('contact_id', $contact->id)->get();
    expect(Contact::query()->find($contact->id)->handled_by)->toBe($admin->id)
        ->and($events)->toHaveCount(2)
        ->and($events->pluck('user_id')->unique()->all())->toBe([$admin->id])
        ->and($events->firstWhere('event', ContactEvent::REPLIED)->body)->toBe('Here is how to do that.');

    $this->actingAs($viewer)->get(route('administrator.support_messages.show', ['contact' => $contact->id]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('message.handledBy', 'Deleted user')->etc());
});

test('the privacy policy and "What we hold about you" give the support message period', function () {
    config(['support.message_retention_days' => 200]);

    $this->get(route('privacy'))->assertOk()->assertInertia(fn ($page) => $page->where('retentionDays.contactMessage', 200));
    $this->actingAs(User::factory()->adult()->create())->get(route('profile.your-data'))
        ->assertOk()->assertInertia(fn ($page) => $page->where('retentionDays.contactMessage', 200));
    expect(__('legal.privacy.retention.support_messages_period', ['days' => 200]))->toContain('200 days after it was marked handled and last answered')
        ->and(__('legal.privacy.retention.support_messages'))->toContain('Closing your account deletes your support messages')
        ->and(__('legal.privacy.retention.closed_account'))->toContain('your messages to TalkTherapy support');

    config(['support.message_retention_days' => 3]);
    $this->get(route('privacy'))->assertInertia(fn ($page) => $page->where('retentionDays.contactMessage', null));
});

test('a reply after the cutoff restarts the clock: handled 400 days ago and answered 10 days ago is kept', function () {
    $admin = smpAdmin();
    $contact = smpHandled(400, $admin);
    $reply = ContactEvent::query()->create(['contact_id' => $contact->id, 'user_id' => $admin->id, 'event' => ContactEvent::REPLIED, 'body' => 'One more thing.']);
    $reply->forceFill(['created_at' => now()->subDays(10)])->save();

    expect(PruneContactMessagesAction::new()->execute())->toBe(0)
        ->and(Contact::query()->find($contact->id))->not->toBeNull();

    $reply->forceFill(['created_at' => now()->subDays(366)])->save();
    expect(PruneContactMessagesAction::new()->execute())->toBe(1);
});

test('a message reopened while the run is under way is kept (the locked re-check)', function () {
    $contact = smpHandled(400);
    $reopened = false;
    Contact::retrieved(function (Contact $retrieved) use ($contact, &$reopened) {
        if (! $reopened && $retrieved->id === $contact->id) {
            $reopened = true;
            DB::table('contacts')->where('id', $contact->id)->update(['status' => ContactStatusEnum::open->value, 'handled_at' => null]);
        }
    });

    expect(PruneContactMessagesAction::new()->execute())->toBe(0)
        ->and($reopened)->toBeTrue()
        ->and(Contact::query()->find($contact->id)?->status)->toBe(ContactStatusEnum::open);
});

test('administrators\' read records of a pruned message stay', function () {
    $admin = smpAdmin();
    $contact = smpHandled(400, smpAdmin());
    $this->actingAs($admin)->get(route('administrator.support_messages.show', ['contact' => $contact->id]))->assertOk();
    $reads = fn () => AdminContentAccess::query()->where('resource', AdminContentAccess::CONTACT_MESSAGE)->where('subject_id', $contact->id)->count();
    expect($reads())->toBe(1);

    expect(PruneContactMessagesAction::new()->execute())->toBe(1)
        ->and($reads())->toBe(1);
});

test('a reply to a message deleted meanwhile is refused as gone, not a database error', function () {
    $admin = smpAdmin();
    $contact = smpContact();
    Contact::query()->whereKey($contact->id)->delete();

    expect(fn () => ReplyToContactAction::new()->execute($admin, $contact, 'Hello'))
        ->toThrow(ContactException::class, 'This support message no longer exists.');
    expect(ContactEvent::query()->where('contact_id', $contact->id)->count())->toBe(0);
});

test('erasing an account also deletes guest messages from its address -- only when that address is verified', function () {
    $verified = User::factory()->adult()->create(['email' => 'smp.verified@example.com', 'email_verified_at' => now()]);
    $mine = smpContact(['email' => '  SMP.Verified@Example.com '], events: [[ContactEvent::REPLIED, smpAdmin()]]);
    $otherGuest = smpContact(['email' => 'smp.someone.else@example.com']);

    $unverified = User::factory()->adult()->create(['email' => 'smp.victim@example.com', 'email_verified_at' => null]);
    $victims = smpContact(['email' => 'smp.victim@example.com']);

    smpClosedAndErased($verified);
    smpClosedAndErased($unverified);

    expect(Contact::query()->find($mine->id))->toBeNull()
        ->and(ContactEvent::query()->where('contact_id', $mine->id)->count())->toBe(0)
        ->and(Contact::query()->find($otherGuest->id))->not->toBeNull()
        ->and(Contact::query()->find($victims->id))->not->toBeNull();
});

test('one type label for the inbox, notices and emails', function () {
    $admin = smpAdmin();
    $contact = smpContact(['type' => ContactTypeEnum::help->value]);
    $subject = fn (string $type) => (new ContactMessageReceivedAdminNotification($contact->id, $type))->toMail($admin)->subject;

    expect(ContactTypeEnum::labelFor('HELP'))->toBe(ContactTypeEnum::help->label())
        ->and(ContactTypeEnum::labelFor('OLD_TYPE'))->toBe('OLD_TYPE')
        ->and(ContactTypeEnum::labelFor('OLD_TYPE', 'other'))->toBe('other')
        ->and(ContactTypeEnum::labelFor(null, 'other'))->toBe('other')
        ->and($contact->typeLabel())->toBe(ContactTypeEnum::help->label())
        ->and($subject('HELP'))->toContain(ContactTypeEnum::help->label())
        ->and($subject('OLD_TYPE'))->toContain('New support message: other');
});

test('the demo seeder makes open, handled and expired messages once, and running it again changes nothing', function () {
    $admin = smpAdmin();
    $client = User::factory()->adult()->create(['username' => SupportInboxDemoSeeder::ACCOUNT_SENDER]);
    $therapy = Therapy::factory()->create(['name' => SupportInboxDemoSeeder::THERAPY, 'addedby_type' => $client->getMorphClass(), 'addedby_id' => $client->id]);
    User::factory()->adult()->create(['username' => SupportInboxDemoSeeder::HANDLED_SENDER]);

    $this->seed(SupportInboxDemoSeeder::class);
    $snapshot = fn () => [Contact::query()->orderBy('id')->get(['id', 'status', 'handled_at', 'about_id'])->toArray(), ContactEvent::query()->count()];
    $first = $snapshot();

    expect(Contact::query()->count())->toBe(4)
        ->and(Contact::query()->where('status', ContactStatusEnum::open->value)->count())->toBe(2)
        ->and(Contact::query()->whereNull('addedby_type')->where('type', ContactTypeEnum::help->value)->where('status', 'open')->exists())->toBeTrue()
        ->and(Contact::query()->where('addedby_id', $client->id)->first()->about->is($therapy))->toBeTrue()
        ->and(ContactEvent::query()->where('event', ContactEvent::REPLIED)->count())->toBe(2)
        ->and(Contact::query()->where('handled_by', $admin->id)->count())->toBe(2);

    $this->seed(SupportInboxDemoSeeder::class);
    expect($snapshot())->toBe($first);

    // The old handled one is past the year: the daily job deletes it, the rest stay.
    expect(PruneContactMessagesAction::new()->execute())->toBe(1)
        ->and(Contact::query()->where('email', SupportInboxDemoSeeder::OLD_GUEST_EMAIL)->exists())->toBeFalse()
        ->and(Contact::query()->count())->toBe(3);
});
