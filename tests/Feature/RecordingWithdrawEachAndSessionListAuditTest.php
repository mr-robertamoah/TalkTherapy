<?php

use App\Actions\Recording\WithdrawSessionRecordingConsentAction;
use App\Enums\AdministratorTypeEnum;
use App\Enums\CounsellorGroupTherapyStateEnum;
use App\Enums\PaginationEnum;
use App\Enums\SessionRecordingStatusEnum;
use App\Enums\SessionStatusEnum;
use App\Models\AdminContentAccess;
use App\Models\Administrator;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\Session;
use App\Models\SessionRecording;
use App\Models\Therapy;
use App\Models\TherapyTopic;
use App\Models\User;
use App\Models\VideoSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

// SCRUM-615: withdrawing recording consent reaches every active recording even when one's transition changes no row
// (each() used to stop at the first false), and an administrator listing a private therapy's or group's sessions only
// because they oversee it is recorded in the admin read log and on the client's "What we hold about you".

function rwesCounsellor(): Counsellor
{
    return Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
}

function rwesAdmin(): User
{
    return User::factory()->adult()->has(Administrator::factory())->create();
}

/** @return array{client: User, counsellor: Counsellor, therapy: Therapy, session: Session} */
function rwesTherapy(bool $public = false): array
{
    $client = User::factory()->adult()->create();
    $counsellor = rwesCounsellor();
    $therapy = Therapy::factory()->create([
        'addedby_type' => User::class, 'addedby_id' => $client->id, 'counsellor_id' => $counsellor->id,
        'public' => $public, 'anonymous' => false, 'payment_type' => 'FREE',
    ]);
    $session = Session::factory()->create([
        'for_id' => $therapy->id, 'for_type' => Therapy::class, 'addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id,
        'status' => SessionStatusEnum::in_session->value, 'payment_type' => 'FREE', 'type' => 'ONLINE',
        'start_time' => now()->subMinutes(5), 'end_time' => now()->addHour(),
    ]);

    return compact('client', 'counsellor', 'therapy', 'session');
}

function rwesRecording(Session $session, VideoSession $call, User $requestedBy): SessionRecording
{
    return SessionRecording::create([
        'video_session_id' => $call->id, 'session_id' => $session->id, 'requested_by_user_id' => $requestedBy->id,
        'status' => SessionRecordingStatusEnum::consenting, 'provider' => 'fake', 'consent_expires_at' => now()->addMinutes(2),
    ]);
}

test('withdrawing reaches the second active recording when the first one\'s transition changes no row', function () {
    Queue::fake();
    $t = rwesTherapy();
    // One active recording per call (a database rule), so one in each of two calls of the session.
    $calls = collect(['rwes-room-1', 'rwes-room-2'])->map(fn (string $room) => VideoSession::create(['session_id' => $t['session']->id, 'provider' => 'fake', 'provider_room_id' => $room, 'started_at' => now()]));
    $first = rwesRecording($t['session'], $calls[0], $t['counsellor']->user);
    $second = rwesRecording($t['session'], $calls[1], $t['counsellor']->user);

    // Once the withdrawal has read the first recording as consenting, something else moves it on, so its conditional
    // update (consenting -> not_recorded) changes no row and transition() returns false.
    $moved = false;
    SessionRecording::retrieved(function (SessionRecording $recording) use ($first, &$moved) {
        if ($moved || $recording->id !== $first->id || $recording->status !== SessionRecordingStatusEnum::consenting) {
            return;
        }

        $moved = true;
        DB::table('session_recordings')->where('id', $first->id)->update(['status' => SessionRecordingStatusEnum::failed->value]);
    });

    WithdrawSessionRecordingConsentAction::new()->execute($t['session'], $t['client']);

    expect($moved)->toBeTrue()
        ->and($first->fresh()->status)->toBe(SessionRecordingStatusEnum::failed)
        ->and($second->fresh()->status)->toBe(SessionRecordingStatusEnum::not_recorded)
        ->and($second->fresh()->stop_requested_at)->not->toBeNull();
});

test('an overseeing administrator listing a private therapy\'s sessions is recorded once, and the client sees it', function () {
    $t = rwesTherapy();
    Session::factory()->count(2)->create(['for_id' => $t['therapy']->id, 'for_type' => Therapy::class]);
    $admin = rwesAdmin();

    $listed = $this->actingAs($admin)->getJson(route('api.sessions.get', ['therapyId' => $t['therapy']->id]))->assertOk();
    expect($listed->json('data'))->toHaveCount(3);

    $row = AdminContentAccess::query()->where('admin_user_id', $admin->id)->sole();
    expect($row->resource)->toBe(AdminContentAccess::SESSION_LIST)
        ->and($row->subject_type)->toBe(Therapy::class)
        ->and($row->subject_id)->toBe($t['therapy']->id)
        ->and($row->page)->toBe(1);

    $this->actingAs($t['client'])->get(route('profile.your-data'))->assertInertia(fn ($page) => $page
        ->where('data.teamAccess.total', 1)
        ->where('data.teamAccess.latest.0.resource', AdminContentAccess::SESSION_LIST));

    $super = User::factory()->adult()->has(Administrator::factory()->state(['type' => AdministratorTypeEnum::super->value]))->create();
    $this->actingAs($super)->get(route('administrator.content-accesses', ['resource' => AdminContentAccess::SESSION_LIST]))->assertOk()
        ->assertInertia(fn ($page) => $page->has('accesses.data', 1)->where('accesses.data.0.resourceLabel', 'list of sessions'));
});

test('an overseeing administrator listing a private group\'s sessions is recorded, about the group', function () {
    $counsellor = rwesCounsellor();
    $group = GroupTherapy::factory()->create(['addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id, 'public' => false, 'payment_type' => 'FREE']);
    $group->counsellors()->attach($counsellor->id, ['state' => CounsellorGroupTherapyStateEnum::active->value, 'role' => 'NORMAL']);
    Session::factory()->create(['for_id' => $group->id, 'for_type' => GroupTherapy::class]);
    $admin = rwesAdmin();

    $this->actingAs($admin)->getJson(route('api.sessions.get', ['therapyId' => 0, 'groupTherapyId' => $group->id]))->assertOk();

    $row = AdminContentAccess::query()->where('admin_user_id', $admin->id)->sole();
    expect($row->resource)->toBe(AdminContentAccess::SESSION_LIST)
        ->and($row->subject_type)->toBe(GroupTherapy::class)
        ->and($row->subject_id)->toBe($group->id);
});

test('no session-list read is recorded for a participant, a public therapy or a guest', function (string $who) {
    $t = rwesTherapy(public: in_array($who, ['admin of a public therapy', 'guest of a public therapy'], true));
    $viewer = match ($who) {
        'admin counsellor' => tap(rwesAdmin(), fn (User $admin) => $t['therapy']->update(['counsellor_id' => Counsellor::factory()->create(['user_id' => $admin->id])->id])),
        'admin of a public therapy' => rwesAdmin(),
        'client' => $t['client'],
        'guest of a public therapy' => null,
    };

    ($viewer ? $this->actingAs($viewer) : $this)->getJson(route('api.sessions.get', ['therapyId' => $t['therapy']->id]))->assertOk();

    expect(AdminContentAccess::query()->count())->toBe(0);
})->with(['admin counsellor', 'admin of a public therapy', 'client', 'guest of a public therapy']);

test('a guest listing a private therapy\'s sessions gets nothing and writes nothing', function () {
    $t = rwesTherapy();

    $this->getJson(route('api.sessions.get', ['therapyId' => $t['therapy']->id]))->assertOk()->assertExactJson([]);

    expect(AdminContentAccess::query()->count())->toBe(0);
});

test('a non-admin outsider listing a private therapy\'s sessions writes nothing', function () {
    $t = rwesTherapy();
    $outsider = User::factory()->adult()->create();

    $this->actingAs($outsider)->getJson(route('api.sessions.get', ['therapyId' => $t['therapy']->id]))->assertOk()->assertExactJson([]);

    expect(AdminContentAccess::query()->count())->toBe(0);
});

test('the page fetched is stored: a second page of sessions is recorded as page 2', function () {
    $t = rwesTherapy();
    Session::factory()->count(PaginationEnum::preferencesPagination->value)->create(['for_id' => $t['therapy']->id, 'for_type' => Therapy::class]);
    $admin = rwesAdmin();

    $listed = $this->actingAs($admin)->getJson(route('api.sessions.get', ['therapyId' => $t['therapy']->id, 'page' => 2]))->assertOk();
    expect($listed->json('data'))->not->toBeEmpty();

    expect(AdminContentAccess::query()->where('admin_user_id', $admin->id)->sole()->page)->toBe(2);
});

// --- The topic list (security review: the same gap) ------------------------------------------------------------------

function rwesTopic(Therapy $therapy, Counsellor $counsellor, string $name = 'rwes topic'): TherapyTopic
{
    return TherapyTopic::query()->forceCreate(['name' => $name, 'counsellor_id' => $counsellor->id, 'topicable_id' => $therapy->id, 'topicable_type' => Therapy::class]);
}

test('an overseeing administrator listing a private therapy\'s topics is recorded once, and the client sees it', function () {
    $t = rwesTherapy();
    rwesTopic($t['therapy'], $t['counsellor'], 'rwes first');
    rwesTopic($t['therapy'], $t['counsellor'], 'rwes second');
    $admin = rwesAdmin();

    $listed = $this->actingAs($admin)->getJson(route('api.topics.get', ['therapyId' => $t['therapy']->id]))->assertOk();
    expect($listed->json('data'))->toHaveCount(2);

    $row = AdminContentAccess::query()->where('admin_user_id', $admin->id)->sole();
    expect($row->resource)->toBe(AdminContentAccess::TOPIC_LIST)
        ->and($row->subject_type)->toBe(Therapy::class)
        ->and($row->subject_id)->toBe($t['therapy']->id)
        ->and($row->page)->toBe(1);

    $this->actingAs($t['client'])->get(route('profile.your-data'))->assertInertia(fn ($page) => $page
        ->where('data.teamAccess.total', 1)
        ->where('data.teamAccess.latest.0.resource', AdminContentAccess::TOPIC_LIST));

    $super = User::factory()->adult()->has(Administrator::factory()->state(['type' => AdministratorTypeEnum::super->value]))->create();
    $this->actingAs($super)->get(route('administrator.content-accesses', ['resource' => AdminContentAccess::TOPIC_LIST]))->assertOk()
        ->assertInertia(fn ($page) => $page->has('accesses.data', 1)->where('accesses.data.0.resourceLabel', 'list of topics'));
});

test('no topic-list read is recorded for a participant, a public therapy, a guest or an outsider', function (string $who) {
    $t = rwesTherapy(public: in_array($who, ['admin of a public therapy', 'guest of a public therapy'], true));
    rwesTopic($t['therapy'], $t['counsellor']);
    $viewer = match ($who) {
        'admin counsellor' => tap(rwesAdmin(), fn (User $admin) => $t['therapy']->update(['counsellor_id' => Counsellor::factory()->create(['user_id' => $admin->id])->id])),
        'admin of a public therapy' => rwesAdmin(),
        'client' => $t['client'],
        'non-admin outsider' => User::factory()->adult()->create(),
        'guest of a public therapy' => null,
    };

    ($viewer ? $this->actingAs($viewer) : $this)->getJson(route('api.topics.get', ['therapyId' => $t['therapy']->id]))->assertOk();

    expect(AdminContentAccess::query()->count())->toBe(0);
})->with(['admin counsellor', 'admin of a public therapy', 'client', 'non-admin outsider', 'guest of a public therapy']);
