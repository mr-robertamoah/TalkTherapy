<?php

use App\Actions\Session\BroadcastStartedSessionsAndDiscussionsAction;
use App\Enums\CounsellorGroupTherapyStateEnum;
use App\Enums\SessionStatusEnum;
use App\Enums\TherapyStatusEnum;
use App\Events\DiscussionStartedEvent;
use App\Events\SessionStartedEvent;
use App\Models\Counsellor;
use App\Models\Discussion;
use App\Models\GroupTherapy;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\User;
use App\Notifications\DiscussionDueNotification;
use App\Notifications\DiscussionStatusChangedNotification;
use App\Notifications\SessionDueNotification;
use App\Notifications\SessionStatusChangedNotification;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

// Session-join fixes: every session that becomes active is announced (no page has to have registered first), and the
// notices about getting into a session open its chat page -- where the call is -- when it is online.

/** @return array{client: User, counsellor: Counsellor, therapy: Therapy} */
function sjfTherapy(): array
{
    $client = User::factory()->adult()->create(['email_verified_at' => now()]);
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create(['email_verified_at' => now()])->id]);
    $therapy = Therapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $client->id, 'counsellor_id' => $counsellor->id]);

    return compact('client', 'counsellor', 'therapy');
}

function sjfSession(Therapy|GroupTherapy $for, array $attributes = []): Session
{
    return Session::factory()->create(array_merge([
        'for_type' => $for::class, 'for_id' => $for->id, 'status' => SessionStatusEnum::pending->value, 'type' => 'ONLINE',
        'start_time' => now()->addMinutes(3), 'end_time' => now()->addHour(),
    ], $attributes));
}

// --- the session.started announcement ---------------------------------------------------------------------------

test('a session that has just become active is announced once, with no page having registered for it', function () {
    Event::fake([SessionStartedEvent::class, DiscussionStartedEvent::class]);
    $session = sjfSession(sjfTherapy()['therapy']);

    BroadcastStartedSessionsAndDiscussionsAction::new()->execute();
    BroadcastStartedSessionsAndDiscussionsAction::new()->execute();

    Event::assertDispatchedTimes(SessionStartedEvent::class, 1);
    Event::assertDispatched(SessionStartedEvent::class, fn (SessionStartedEvent $event) => $event->broadcastWith() === ['sessionId' => $session->id]
        && $event->broadcastOn()[0]->name === "presence-therapies.{$session->for_id}");
});

test('a group\'s session is announced on the group\'s channel', function () {
    Event::fake([SessionStartedEvent::class]);
    $group = GroupTherapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => User::factory()->adult()->create()->id]);
    sjfSession($group, ['status' => SessionStatusEnum::in_session->value, 'start_time' => now()->subMinutes(10)]);

    BroadcastStartedSessionsAndDiscussionsAction::new()->execute();

    Event::assertDispatched(SessionStartedEvent::class, fn (SessionStartedEvent $event) => $event->broadcastOn()[0]->name === "presence-groupTherapies.{$group->id}");
});

test('sessions that are not active, are finished, are past their end or belong to a deleted therapy are not announced', function (array $attributes, bool $deleteTherapy) {
    Event::fake([SessionStartedEvent::class]);
    $therapy = sjfTherapy()['therapy'];
    sjfSession($therapy, $attributes);
    if ($deleteTherapy) {
        $therapy->delete();
    }

    BroadcastStartedSessionsAndDiscussionsAction::new()->execute();

    Event::assertNotDispatched(SessionStartedEvent::class);
})->with([
    'starting later' => [['start_time' => now()->addMinutes(20), 'end_time' => now()->addMinutes(80)], false],
    'abandoned in its window' => [['status' => SessionStatusEnum::abandoned->value, 'start_time' => now()->subMinutes(5)], false],
    'held' => [['status' => SessionStatusEnum::held->value, 'start_time' => now()->subMinutes(5)], false],
    'failed' => [['status' => SessionStatusEnum::failed->value, 'start_time' => now()->subMinutes(5)], false],
    'still in session after its end' => [['status' => SessionStatusEnum::in_session->value, 'start_time' => now()->subHours(2), 'end_time' => now()->subHour()], false],
    'its therapy deleted' => [[], true],
]);

test('a discussion that has become active is announced once; a finished one is not', function () {
    Event::fake([DiscussionStartedEvent::class]);
    $t = sjfTherapy();
    $discussion = fn (string $status) => Discussion::factory()->create([
        'for_id' => $t['therapy']->id, 'for_type' => Therapy::class, 'addedby_type' => Counsellor::class, 'addedby_id' => $t['counsellor']->id,
        'status' => $status, 'start_time' => now()->addMinutes(2), 'end_time' => now()->addHour(),
    ]);
    $started = $discussion('PENDING');
    $discussion('ABANDONED');

    BroadcastStartedSessionsAndDiscussionsAction::new()->execute();
    BroadcastStartedSessionsAndDiscussionsAction::new()->execute();

    Event::assertDispatchedTimes(DiscussionStartedEvent::class, 1);
    Event::assertDispatched(DiscussionStartedEvent::class, fn (DiscussionStartedEvent $event) => $event->broadcastWith()['discussion']->resource->is($started));
});

test('a session moved to a new start inside the five minutes is announced again', function () {
    Event::fake([SessionStartedEvent::class]);
    $session = sjfSession(sjfTherapy()['therapy']);

    BroadcastStartedSessionsAndDiscussionsAction::new()->execute();
    $session->update(['start_time' => now()->addMinutes(4)]);
    BroadcastStartedSessionsAndDiscussionsAction::new()->execute();
    BroadcastStartedSessionsAndDiscussionsAction::new()->execute();

    Event::assertDispatchedTimes(SessionStartedEvent::class, 2);
});

test('a session started early (the server allows it) is announced, though its start is further off', function () {
    Event::fake([SessionStartedEvent::class]);
    sjfSession(sjfTherapy()['therapy'], ['status' => SessionStatusEnum::in_session->value, 'start_time' => now()->addMinutes(20), 'end_time' => now()->addMinutes(80)]);

    BroadcastStartedSessionsAndDiscussionsAction::new()->execute();

    Event::assertDispatchedTimes(SessionStartedEvent::class, 1);
});

test('a discussion whose therapy was deleted is not announced', function () {
    Event::fake([DiscussionStartedEvent::class]);
    $t = sjfTherapy();
    Discussion::factory()->create([
        'for_id' => $t['therapy']->id, 'for_type' => Therapy::class, 'addedby_type' => Counsellor::class, 'addedby_id' => $t['counsellor']->id,
        'status' => 'PENDING', 'start_time' => now()->addMinutes(2), 'end_time' => now()->addHour(),
    ]);
    $t['therapy']->delete();

    BroadcastStartedSessionsAndDiscussionsAction::new()->execute();

    Event::assertNotDispatched(DiscussionStartedEvent::class);
});

test('pages no longer register for alerts: the route and the table are gone', function () {
    expect(Route::has('alert.wait'))->toBeFalse()
        ->and(Schema::hasTable('alerts'))->toBeFalse();
});

// --- where the notices link -------------------------------------------------------------------------------------

test('the due notice opens an online session\'s chat page, and an in-person session\'s therapy page', function (string $type, bool $group) {
    if ($group) {
        $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
        $for = GroupTherapy::factory()->create(['addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id]);
        $recipient = User::factory()->adult()->create(['email_verified_at' => now()]);
        $expected = $type === 'ONLINE' ? route('group.therapies.chat', ['groupTherapyId' => $for->id]) : url("group-therapies/{$for->id}");
    } else {
        $t = sjfTherapy();
        [$for, $recipient] = [$t['therapy'], $t['client']];
        $expected = $type === 'ONLINE' ? route('therapies.chat', ['therapyId' => $for->id]) : url("therapies/{$for->id}");
    }
    $notification = new SessionDueNotification(sjfSession($for, ['type' => $type]));

    $mail = $notification->toMail($recipient);

    expect($mail->actionUrl)->toBe($expected)
        ->and($mail->actionText)->toBe($type === 'ONLINE' ? __('sessions.notice.open_session') : __($group ? 'sessions.notice.open_group_therapy' : 'sessions.notice.open_therapy'))
        ->and(implode("\n", $mail->introLines))->toContain(__('sessions.notice.starts_soon'))->not->toContain('disappoint')
        ->and($notification->toBroadcast($recipient)->data['url'])->toBe($expected);
})->with([
    'online 1:1' => ['ONLINE', false],
    'in-person 1:1' => ['IN_PERSON', false],
    'online group' => ['ONLINE', true],
    'in-person group' => ['IN_PERSON', true],
]);

test('the status notice opens the chat page only for an online session someone is getting into', function (string $status, string $type, bool $toChat) {
    $t = sjfTherapy();
    $session = sjfSession($t['therapy'], ['status' => $status, 'type' => $type]);
    $notification = new SessionStatusChangedNotification($session);
    $expected = $toChat ? route('therapies.chat', ['therapyId' => $t['therapy']->id]) : url("therapies/{$t['therapy']->id}");

    $mail = $notification->toMail($t['client']);

    expect($mail->actionUrl)->toBe($expected)
        ->and($mail->actionText)->toBe(__($toChat ? 'sessions.notice.open_session' : 'sessions.notice.open_therapy'))
        ->and($notification->toBroadcast($t['client'])->data['url'])->toBe($expected);
})->with([
    'started, online' => [SessionStatusEnum::in_session->value, 'ONLINE', true],
    'start to confirm, online' => [SessionStatusEnum::in_session_confirmation->value, 'ONLINE', true],
    'end to confirm, online' => [SessionStatusEnum::held_confirmation->value, 'ONLINE', true],
    'start to confirm, in person' => [SessionStatusEnum::in_session_confirmation->value, 'IN_PERSON', false],
    'abandoned, online' => [SessionStatusEnum::abandoned->value, 'ONLINE', false],
    'failed, online' => [SessionStatusEnum::failed->value, 'ONLINE', false],
]);

test('a member who has not paid for a gated session is sent to the therapy page (mail and pop-up), where paying is done, and never told the session name', function () {
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
    $group = GroupTherapy::factory()->create([
        'addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id, 'status' => TherapyStatusEnum::in_session->value,
        'public' => false, 'payment_type' => 'PAID', 'session_type' => 'PERIODIC', 'max_sessions' => 5,
        'payment_data' => ['per' => 'PER_SESSION', 'amount' => 50, 'currency' => 'GHS', 'strictPaymentGate' => true, 'allowFreeHistoricalAccess' => false],
    ]);
    $group->counsellors()->attach($counsellor->id, ['state' => CounsellorGroupTherapyStateEnum::active->value, 'role' => 'NORMAL']);
    $unpaid = User::factory()->adult()->create(['email_verified_at' => now()]);
    $group->users()->attach($unpaid->id, ['anonymous' => false, 'was_minor_at_join' => false, 'created_at' => now()->subMonth()]);
    $session = sjfSession($group, ['status' => SessionStatusEnum::in_session->value, 'payment_type' => 'PAID', 'name' => 'sjf private name']);
    $therapyPage = url("group-therapies/{$group->id}");

    $due = new SessionDueNotification($session);
    $status = new SessionStatusChangedNotification($session);

    expect($due->toMail($unpaid)->actionUrl)->toBe($therapyPage)
        ->and($due->toBroadcast($unpaid)->data['url'])->toBe($therapyPage)
        ->and($due->toBroadcast($unpaid)->data['session']['name'])->toBeNull()
        ->and($status->toMail($unpaid)->actionUrl)->toBe($therapyPage)
        ->and($status->toBroadcast($unpaid)->data['url'])->toBe($therapyPage)
        ->and($status->toBroadcast($unpaid)->data['message'])->not->toContain('sjf private name')
        ->and(json_encode($status->toBroadcast($unpaid)->data))->not->toContain('sjf private name')
        ->and(json_encode($due->toBroadcast($unpaid)->data))->not->toContain('sjf private name')
        // The counsellor is never gated: straight into the call.
        ->and($status->toMail($counsellor->user)->actionUrl)->toBe(route('group.therapies.chat', ['groupTherapyId' => $group->id]));
});

// --- wording ----------------------------------------------------------------------------------------------------

test('the status notice asks plainly for a confirmation, in the mail and the pop-up', function () {
    $t = sjfTherapy();
    $session = sjfSession($t['therapy'], ['status' => SessionStatusEnum::in_session_confirmation->value]);
    $notification = new SessionStatusChangedNotification($session);

    $mail = implode("\n", $notification->toMail($t['client'])->introLines);
    $popup = $notification->toBroadcast($t['client'])->data['message'];

    expect($mail)->toContain(__('sessions.notice.confirm_start'))
        ->and($mail)->not->toContain('Please visit page')
        ->and($popup)->toBe("A session in {$t['therapy']->name} ".__('sessions.notice.confirm_start'))
        ->and(strtolower($popup))->not->toContain('are you sure');
});

test('the layout\'s "starts soon" pop-ups say it plainly', function (string $key) {
    $text = __("layout.alerts.{$key}", ['name' => 'A', 'for_name' => 'B', 'for_type' => 'Therapy']);

    expect($text)->toContain('starts in less than 30 minutes')
        ->and($text)->not->toContain('click this alert')
        ->and($text)->not->toContain('null');
})->with(['session_soon', 'paid_session_soon', 'discussion_soon']);

test('the discussion notices say it plainly and open the therapy', function (string $class, bool $group) {
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create(['email_verified_at' => now()])->id]);
    $for = $group
        ? GroupTherapy::factory()->create(['addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id])
        : Therapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => User::factory()->adult()->create()->id, 'counsellor_id' => $counsellor->id]);
    $discussion = Discussion::factory()->create([
        'for_id' => $for->id, 'for_type' => $for::class, 'addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id,
        'status' => 'PENDING', 'start_time' => now()->addMinutes(20), 'end_time' => now()->addHour(),
    ]);

    $mail = (new $class($discussion))->toMail($counsellor);

    expect($mail->actionText)->toBe(__($group ? 'sessions.notice.open_group_therapy' : 'sessions.notice.open_therapy'))
        ->and($mail->actionUrl)->toBe(url(($group ? 'group-therapies/' : 'therapies/').$for->id))
        ->and(implode("\n", $mail->introLines))->not->toContain('disappoint');
})->with([
    'due, 1:1' => [DiscussionDueNotification::class, false],
    'due, group' => [DiscussionDueNotification::class, true],
    'status changed, 1:1' => [DiscussionStatusChangedNotification::class, false],
    'status changed, group' => [DiscussionStatusChangedNotification::class, true],
]);
