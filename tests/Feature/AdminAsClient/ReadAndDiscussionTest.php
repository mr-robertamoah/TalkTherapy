<?php

use App\Actions\Message\EnsureCanUpdateMessageAction;
use App\Actions\Therapy\EnsureUserHasAccessToTherapyAction;
use App\Actions\TherapyTopic\EnsureCanCreateTherapyTopicAction;
use App\Actions\TherapyTopic\EnsureCanUpdateTherapyTopicAction;
use App\DTOs\CreateMessageDTO;
use App\DTOs\CreateTherapyTopicDTO;
use App\DTOs\GetTherapyDTO;
use App\Enums\CounsellorGroupTherapyStateEnum;
use App\Enums\SessionStatusEnum;
use App\Exceptions\MessageException;
use App\Exceptions\TherapyAccessDeniedException;
use App\Exceptions\TherapyTopicException;
use App\Models\AdminContentAccess;
use App\Models\Administrator;
use App\Models\Counsellor;
use App\Models\Discussion;
use App\Models\GroupTherapy;
use App\Models\Guardianship;
use App\Models\Message;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\TherapyTopic;
use App\Models\User;
use App\Notifications\SessionStatusChangedNotification;
use App\Support\AdminAuthority;
use App\Support\InPerson;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

// SCRUM-587 (review): wards count -- an administrator who is a client, a guardian of the client, or a former member gets
// NO administrator power over that therapy or group, reading included: session, topic and reply messages, the session
// itself, discussions, topics, editing messages, the page, payment status and session location. An administrator it
// doesn't involve keeps them, and their reads are logged.

beforeEach(fn () => Notification::fake());

function aardAdmin(): User
{
    return User::factory()->adult()->has(Administrator::factory())->create();
}

function aardCounsellor(): Counsellor
{
    return Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
}

// [the administrator, a private therapy or group, its counsellor]. $as: 'client' (of a strict, unpaid therapy -- so
// they read nothing as its client either), 'guardian' (of the client), 'former' (a member who left a private group), or
// 'uninvolved' (of a private therapy).
function aardCare(string $as): array
{
    $admin = aardAdmin();
    $counsellor = aardCounsellor();

    if ($as === 'former') {
        $group = GroupTherapy::factory()->create(['addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id, 'public' => false, 'payment_type' => 'FREE']);
        $group->counsellors()->attach($counsellor->id, ['state' => CounsellorGroupTherapyStateEnum::active->value, 'role' => 'NORMAL']);
        $group->users()->attach($admin->id, ['anonymous' => false, 'background_story' => 'x', 'left_at' => now()->subDay()]);

        return [$admin, $group, $counsellor];
    }

    // SCRUM-609: a guardian's access needs a ward who is still a minor.
    $client = match ($as) {
        'client' => $admin,
        'guardian' => User::factory()->create(['dob' => now()->subYears(15)->toDateString()]),
        default => User::factory()->adult()->create(),
    };
    if ($as === 'guardian') {
        Guardianship::query()->create(['guardian_id' => $admin->id, 'ward_id' => $client->id, 'ward_was_minor_at_creation' => true]);
    }
    $therapy = Therapy::factory()->create([
        'addedby_type' => User::class, 'addedby_id' => $client->id, 'counsellor_id' => $counsellor->id, 'public' => false,
        'payment_type' => 'PAID',
        'payment_data' => ['per' => 'PER_THERAPY', 'amount' => 100, 'currency' => 'GHS', 'inPersonAmount' => 120, 'strictPaymentGate' => true],
    ]);

    return [$admin, $therapy, $counsellor];
}

function aardSession(Therapy|GroupTherapy $for, Counsellor $counsellor, array $attributes = []): Session
{
    return Session::factory()->create([
        'for_type' => $for::class, 'for_id' => $for->id, 'addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id,
        'status' => SessionStatusEnum::in_session->value, 'payment_type' => 'FREE', 'type' => 'ONLINE',
        'start_time' => now()->subMinutes(5), 'end_time' => now()->addMinutes(55), ...$attributes,
    ]);
}

// A session with a message (and a reply to it) on a topic of the therapy.
function aardContent(Therapy|GroupTherapy $for, Counsellor $counsellor): array
{
    $session = aardSession($for, $counsellor, ['payment_type' => 'PAID']); // SCRUM-597: a FREE one is never payment-gated
    $topic = TherapyTopic::query()->forceCreate(['name' => 'aard topic', 'counsellor_id' => $counsellor->id, 'topicable_id' => $for->id, 'topicable_type' => $for::class]);
    $message = Message::factory()->create(['for_id' => $session->id, 'for_type' => Session::class, 'therapy_topic_id' => $topic->id, 'content' => 'aard message', 'from_type' => Counsellor::class, 'from_id' => $counsellor->id]);
    Message::factory()->create(['for_id' => $session->id, 'for_type' => Session::class, 'message_id' => $message->id, 'content' => 'aard reply']);

    return [$session, $topic, $message];
}

function aardLogged(User $admin): bool
{
    return AdminContentAccess::query()->where('admin_user_id', $admin->id)->exists();
}

test('an involved administrator reads none of the session, its messages, topic messages or replies', function (string $as) {
    [$admin, $for, $counsellor] = aardCare($as);
    [$session, $topic, $message] = aardContent($for, $counsellor);
    $this->actingAs($admin);

    $this->getJson(route('api.session.messages.get', ['sessionId' => $session->id]))->assertOk()->assertExactJson([]);
    $this->getJson(route('api.topic.messages.get', ['topicId' => $topic->id]))->assertOk()->assertExactJson([]);
    $this->getJson(route('api.message.replies.get', ['messageId' => $message->id]))->assertOk()->assertExactJson([]);
    $this->getJson(route('api.messages.show', ['messageId' => $message->id]))->assertNotFound();
    $this->getJson(route('api.sessions.show', ['sessionId' => $session->id]))->assertNotFound();
    if ($as !== 'client') { // the client lists their own sessions as the client (no content in that list)
        $this->getJson(route('api.sessions.get', ['therapyId' => $for->id]))->assertOk()->assertExactJson([]);
    }

    expect(aardLogged($admin))->toBeFalse();
})->with(['client', 'guardian', 'former']);

test('an administrator the therapy doesn\'t involve reads it all, and each read is logged', function () {
    [$admin, $therapy, $counsellor] = aardCare('uninvolved');
    [$session, $topic, $message] = aardContent($therapy, $counsellor);
    $this->actingAs($admin);

    expect($this->getJson(route('api.session.messages.get', ['sessionId' => $session->id]))->assertOk()->json('data'))->not->toBeEmpty()
        ->and($this->getJson(route('api.topic.messages.get', ['topicId' => $topic->id]))->assertOk()->json('data'))->not->toBeEmpty()
        ->and($this->getJson(route('api.message.replies.get', ['messageId' => $message->id]))->assertOk()->json('data.0.content'))->toBe('aard reply');
    $this->getJson(route('api.sessions.show', ['sessionId' => $session->id]))->assertOk();

    expect(AdminContentAccess::query()->where('admin_user_id', $admin->id)->pluck('resource')->unique()->sort()->values()->all())
        ->toContain(AdminContentAccess::SESSION_MESSAGES, AdminContentAccess::TOPIC_MESSAGES, AdminContentAccess::MESSAGE_REPLIES, AdminContentAccess::SESSION);
});

test('the therapy page: an involved administrator who isn\'t its guardian is refused; a guardian keeps the guardian\'s view', function () {
    [$former, $group] = aardCare('former');
    [$outsider, $other] = aardCare('uninvolved');
    [$guardian, $wardTherapy] = aardCare('guardian');
    $access = fn (User $user, Therapy|GroupTherapy $for) => EnsureUserHasAccessToTherapyAction::new()->execute(
        GetTherapyDTO::new()->fromArray(['user' => $user, $for instanceof GroupTherapy ? 'groupTherapy' : 'therapy' => $for]),
        $for instanceof GroupTherapy ? 'groupTherapy' : 'therapy',
    );

    expect(fn () => $access($former, $group))->toThrow(TherapyAccessDeniedException::class);
    $access($outsider, $other);
    $access($guardian, $wardTherapy);
});

test('discussions: managed, listed and read by an administrator only where they oversee its therapy', function (string $as, bool $oversees) {
    [$admin, $for, $counsellor] = aardCare($as);
    $discussion = Discussion::factory()->create(['for_id' => $for->id, 'for_type' => $for::class, 'addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id]);
    Message::factory()->create(['for_id' => $discussion->id, 'for_type' => Discussion::class, 'content' => 'aard discussion message']);

    expect($discussion->isManageableBy($admin))->toBe($oversees);

    $messages = $this->actingAs($admin)->getJson(route('api.discussion.messages.get', ['discussionId' => $discussion->id]))->assertOk();
    $counsellors = $this->getJson(route('api.discussions.counsellors', ['discussionId' => $discussion->id]))->assertOk();

    if ($oversees) {
        expect($messages->json('data.0.content'))->toBe('aard discussion message')
            ->and($counsellors->json())->not->toBe([]);
    } else {
        expect($messages->json())->toBe([])->and($counsellors->json())->toBe([]);
    }
})->with([
    'the client' => ['client', false],
    'a guardian of the client' => ['guardian', false],
    'a former member' => ['former', false],
    'uninvolved' => ['uninvolved', true],
]);

test('editing someone else\'s message, and creating or editing a topic: an administrator only where they oversee it', function (string $as, bool $oversees) {
    [$admin, $for, $counsellor] = aardCare($as);
    [, $topic, $message] = aardContent($for, $counsellor);
    $runs = [
        fn () => EnsureCanUpdateMessageAction::new()->execute(CreateMessageDTO::new()->fromArray(['user' => $admin, 'message' => $message])),
        fn () => EnsureCanUpdateTherapyTopicAction::new()->execute(CreateTherapyTopicDTO::new()->fromArray(['user' => $admin, 'therapyTopic' => $topic])),
    ];
    if ($for instanceof Therapy) {
        $runs[] = fn () => EnsureCanCreateTherapyTopicAction::new()->execute(CreateTherapyTopicDTO::new()->fromArray(['user' => $admin, 'therapy' => $for]));
    }

    foreach ($runs as $run) {
        if ($oversees) {
            $run();

            continue;
        }

        try {
            $run();
            $this->fail('An involved administrator was let through.');
        } catch (MessageException|TherapyTopicException) {
            // refused, as anyone else would be
        }
    }
    expect(true)->toBeTrue();
})->with([
    'the client' => ['client', false],
    'a guardian of the client' => ['guardian', false],
    'a former member' => ['former', false],
    'uninvolved' => ['uninvolved', true],
]);

test('payment status, session location and the in-person refusal treat an involved administrator as who they are there', function () {
    [$guardian, $wardTherapy] = aardCare('guardian');
    [$former, $group] = aardCare('former');
    $outsider = aardAdmin();

    expect($wardTherapy->showsPaymentStatusTo($guardian))->toBeFalse()
        ->and($wardTherapy->showsSessionLocationTo($guardian))->toBeFalse()
        ->and($wardTherapy->showsPaymentStatusTo($outsider))->toBeTrue()
        ->and($wardTherapy->showsSessionLocationTo($outsider))->toBeTrue()
        ->and($group->showsPaymentStatusTo($former))->toBeFalse()
        ->and($group->showsSessionLocationTo($former))->toBeFalse()
        ->and($group->showsPaymentStatusTo($outsider))->toBeTrue()
        ->and(InPerson::refusalFor($former, $group))->toBe(InPerson::NOT_AVAILABLE)
        ->and(InPerson::refusalFor($outsider, $group))->toBe(InPerson::ADULTS_ONLY);
});

test('a counsellor-administrator who abandons their session early is named as its counsellor, not "an administrator"', function () {
    $admin = aardAdmin();
    $counsellor = Counsellor::factory()->create(['user_id' => $admin->id]);
    $client = User::factory()->adult()->create();
    $therapy = Therapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $client->id, 'counsellor_id' => $counsellor->id, 'payment_type' => 'FREE']);
    $session = aardSession($therapy, $counsellor);

    $this->actingAs($admin)->postJson(route('api.sessions.abandon', ['sessionId' => $session->id]))->assertSuccessful();

    Notification::assertSentTo($client, SessionStatusChangedNotification::class, fn ($notification, $channels, $notifiable) => ! str_contains(implode(' ', $notification->toMail($notifiable)->introLines), 'closed by an administrator')
        && str_contains(implode(' ', $notification->toMail($notifiable)->introLines), 'ended the session before its end time'));
});

test('a guardian-administrator can\'t close their ward\'s session at all', function () {
    [$admin, $therapy, $counsellor] = aardCare('guardian');
    $session = aardSession($therapy, $counsellor, ['start_time' => now()->subHours(2), 'end_time' => now()->subHour()]);

    $this->actingAs($admin)->postJson(route('api.sessions.abandon', ['sessionId' => $session->id]))->assertStatus(422);

    expect($session->fresh()->status)->toBe(SessionStatusEnum::in_session->value);
    Notification::assertNothingSent();
});

test('an administrator with no date of birth still starts a group as its counsellor over HTTP; not as a client', function () {
    $admin = User::factory()->has(Administrator::factory())->create(['dob' => null]);
    $counsellor = Counsellor::factory()->create(['user_id' => $admin->id]);
    $payload = ['name' => 'aard group', 'about' => 'aard about', 'anonymous' => false, 'allowInPerson' => false, 'allowAnyone' => false, 'public' => true, 'sessionType' => 'ONCE', 'paymentType' => 'FREE'];

    $this->actingAs($admin)->postJson(route('group.therapies.create'), $payload)->assertStatus(422);
    expect(GroupTherapy::query()->where('name', 'aard group')->exists())->toBeFalse();

    $this->actingAs($admin)->postJson(route('group.therapies.create'), [...$payload, 'counsellorId' => $counsellor->id])->assertSuccessful();
    expect(GroupTherapy::query()->where('name', 'aard group')->first())->addedby_type->toBe(Counsellor::class);
});

test('a guardianship made in the same request is seen at once; forgetAll() covers a raw write that bypasses the app', function () {
    [$admin, $therapy] = aardCare('uninvolved');
    expect(AdminAuthority::over($admin, $therapy))->toBeTrue();

    // Through the model: its saved event forgets the memo (AppServiceProvider).
    Guardianship::query()->create(['guardian_id' => $admin->id, 'ward_id' => $therapy->addedby_id, 'ward_was_minor_at_creation' => false]);
    expect(AdminAuthority::over($admin, $therapy))->toBeFalse(); // the same instance: nothing cached on it counts

    // A raw write tells nobody: the memo stands until forgotten.
    [$other, $otherTherapy] = aardCare('uninvolved');
    expect(AdminAuthority::over($other, $otherTherapy))->toBeTrue();
    DB::table('guardianship')->insert(['guardian_id' => $other->id, 'ward_id' => $otherTherapy->addedby_id, 'ward_was_minor_at_creation' => false, 'created_at' => now(), 'updated_at' => now()]);
    expect(AdminAuthority::over($other, $otherTherapy))->toBeTrue();

    AdminAuthority::forgetAll();
    expect(AdminAuthority::over($other, $otherTherapy))->toBeFalse();
});

test('a discussion message: refused to an involved administrator, read (and logged) by one it doesn\'t involve', function (string $as) {
    [$admin, $for, $counsellor] = aardCare($as);
    $discussion = Discussion::factory()->create(['for_id' => $for->id, 'for_type' => $for::class, 'addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id]);
    $message = Message::factory()->create(['for_id' => $discussion->id, 'for_type' => Discussion::class, 'content' => 'aard discussion message']);

    $this->actingAs($admin)->getJson(route('api.messages.show', ['messageId' => $message->id]))->assertNotFound();
    expect(aardLogged($admin))->toBeFalse();

    $outsider = aardAdmin();
    $this->actingAs($outsider)->getJson(route('api.messages.show', ['messageId' => $message->id]))->assertOk();
    expect(aardLogged($outsider))->toBeTrue();
})->with(['guardian', 'former']);

test('the topics list of a private therapy: nothing for a guardian-administrator, the list for an uninvolved one', function () {
    [$admin, $therapy, $counsellor] = aardCare('guardian');
    aardContent($therapy, $counsellor);

    $this->actingAs($admin)->getJson(route('api.topics.get', ['therapyId' => $therapy->id]))->assertOk()->assertExactJson([]);
    expect($this->actingAs(aardAdmin())->getJson(route('api.topics.get', ['therapyId' => $therapy->id]))->assertOk()->json('data.0.name'))->toBe('aard topic');
});

test('an administrator a private group doesn\'t involve reads its session messages, logged', function () {
    $admin = aardAdmin();
    $counsellor = aardCounsellor();
    $group = GroupTherapy::factory()->create(['addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id, 'public' => false, 'payment_type' => 'FREE']);
    $group->counsellors()->attach($counsellor->id, ['state' => CounsellorGroupTherapyStateEnum::active->value, 'role' => 'NORMAL']);
    [$session] = aardContent($group, $counsellor);

    expect($this->actingAs($admin)->getJson(route('api.session.messages.get', ['sessionId' => $session->id]))->assertOk()->json('data'))->not->toBeEmpty()
        ->and(AdminContentAccess::query()->where('admin_user_id', $admin->id)->where('resource', AdminContentAccess::SESSION_MESSAGES)->exists())->toBeTrue();
});
