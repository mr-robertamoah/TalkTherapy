<?php

use App\Actions\Session\CreateSessionAction;
use App\Actions\Session\EnsureCanChangeSessionTopicAction;
use App\Actions\Session\EnsureCanCreateSessionAction;
use App\Actions\Session\EnsureCanDeleteSessionAction;
use App\Actions\Session\EnsureCanFailSessionAction;
use App\Actions\Session\EnsureCanUpdateSessionAction;
use App\Actions\Session\EnsureCanUpdateSessionStatusAction;
use App\Actions\Session\EnsureConfirmedByAnotherPersonAction;
use App\Actions\Session\EnsureSessionIsPastItsEndAction;
use App\DTOs\CreateSessionDTO;
use App\Enums\SessionStatusEnum;
use App\Exceptions\SessionException;
use App\Models\Administrator;
use App\Models\Counsellor;
use App\Models\Guardianship;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\User;
use App\Services\SessionService;
use Illuminate\Support\Facades\Notification;

// SCRUM-587 (M2): an administrator who is a session's client -- or a guardian of its client -- gets exactly what a
// client (or an outsider) gets from every session guard: the normal refusal. An administrator the therapy doesn't
// involve keeps the administrator's path.

beforeEach(fn () => Notification::fake());

function aasgAdmin(): User
{
    return User::factory()->adult()->has(Administrator::factory())->create();
}

// [the administrator, the therapy, its counsellor] -- $as: 'client' (the admin is it), 'guardian' (the admin is a
// guardian of the client) or 'uninvolved'.
function aasgTherapy(string $as): array
{
    $admin = aasgAdmin();
    $client = $as === 'client' ? $admin : User::factory()->adult()->create();
    if ($as === 'guardian') {
        Guardianship::query()->create(['guardian_id' => $admin->id, 'ward_id' => $client->id, 'ward_was_minor_at_creation' => false]);
    }
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
    $therapy = Therapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => $client->id, 'counsellor_id' => $counsellor->id, 'payment_type' => 'FREE', 'public' => false]);

    return [$admin, $therapy, $counsellor];
}

function aasgSession(Therapy $therapy, Counsellor $counsellor, string $status, bool $pastEnd, array $attributes = []): Session
{
    return Session::factory()->create([
        'for_type' => Therapy::class, 'for_id' => $therapy->id, 'addedby_type' => Counsellor::class, 'addedby_id' => $counsellor->id,
        'status' => $status, 'payment_type' => 'FREE', 'type' => 'ONLINE',
        'start_time' => $pastEnd ? now()->subHours(2) : now()->subMinutes(5),
        'end_time' => $pastEnd ? now()->subHour() : now()->addMinutes(55),
        ...$attributes,
    ]);
}

function aasgDto(User $user, Session $session): CreateSessionDTO
{
    return CreateSessionDTO::new()->fromArray(['user' => $user, 'session' => $session, 'for' => $session->for]);
}

function aasgPost($test, User $who, string $action, Session $session)
{
    return $test->actingAs($who)->postJson(route("api.sessions.{$action}", ['sessionId' => $session->id]));
}

const AASG_NOT_ALLOWED = 'You are not allowed to do that with this session.';

// --- SessionService's own guards (under the session lock) --------------------------------------------------------

test('an administrator who is the client can\'t abandon a session waiting for its end; one it doesn\'t involve can', function () {
    [$admin, $therapy, $counsellor] = aasgTherapy('client');
    $waiting = ['updatedby_type' => Counsellor::class, 'updatedby_id' => $counsellor->id];
    $session = aasgSession($therapy, $counsellor, SessionStatusEnum::held_confirmation->value, pastEnd: true, attributes: $waiting);

    aasgPost($this, $admin, 'abandon', $session)->assertStatus(422)->assertJsonPath('message', __('sessions.errors.abandon_waiting_to_end'));
    expect($session->fresh()->status)->toBe(SessionStatusEnum::held_confirmation->value);

    [$outsider, $other, $otherCounsellor] = aasgTherapy('uninvolved');
    $otherSession = aasgSession($other, $otherCounsellor, SessionStatusEnum::held_confirmation->value, pastEnd: true, attributes: ['updatedby_type' => Counsellor::class, 'updatedby_id' => $otherCounsellor->id]);

    aasgPost($this, $outsider, 'abandon', $otherSession)->assertSuccessful();
    expect($otherSession->fresh()->status)->toBe(SessionStatusEnum::abandoned->value);
});

test('an administrator who is the client can\'t abandon a running session past its end', function () {
    [$admin, $therapy, $counsellor] = aasgTherapy('client');
    $session = aasgSession($therapy, $counsellor, SessionStatusEnum::in_session->value, pastEnd: true);

    aasgPost($this, $admin, 'abandon', $session)->assertStatus(422)->assertJsonPath('message', __('sessions.errors.abandon_after_end'));
});

test('an administrator who is a guardian of the client can\'t abandon it: they aren\'t taking part', function () {
    [$admin, $therapy, $counsellor] = aasgTherapy('guardian');
    $session = aasgSession($therapy, $counsellor, SessionStatusEnum::in_session->value, pastEnd: true);

    aasgPost($this, $admin, 'abandon', $session)->assertStatus(422)->assertJsonPath('message', AASG_NOT_ALLOWED);
    expect($session->fresh()->status)->toBe(SessionStatusEnum::in_session->value);
});

test('an administrator who is the client can\'t move a session waiting for its end back to starting; one it doesn\'t involve can', function () {
    [$admin, $therapy, $counsellor] = aasgTherapy('client');
    $session = aasgSession($therapy, $counsellor, SessionStatusEnum::held_confirmation->value, pastEnd: false, attributes: ['updatedby_type' => Counsellor::class, 'updatedby_id' => $counsellor->id]);

    aasgPost($this, $admin, 'in_session', $session)->assertStatus(422)->assertJsonPath('message', __('sessions.errors.start_waiting_to_end'));

    [$outsider, $other, $otherCounsellor] = aasgTherapy('uninvolved');
    $otherSession = aasgSession($other, $otherCounsellor, SessionStatusEnum::held_confirmation->value, pastEnd: false, attributes: ['updatedby_type' => Counsellor::class, 'updatedby_id' => $otherCounsellor->id]);

    aasgPost($this, $outsider, 'in_session', $otherSession)->assertSuccessful();
});

test('an administrator who is the client can\'t reopen a held session', function () {
    [$admin, $therapy, $counsellor] = aasgTherapy('client');
    $session = aasgSession($therapy, $counsellor, SessionStatusEnum::held->value, pastEnd: true);

    aasgPost($this, $admin, 'in_session', $session)->assertStatus(422)->assertJsonPath('message', SessionService::HELD_IS_FINAL);
    aasgPost($this, $admin, 'abandon', $session)->assertStatus(422)->assertJsonPath('message', SessionService::HELD_IS_FINAL);
    expect($session->fresh()->status)->toBe(SessionStatusEnum::held->value);
});

// --- the Ensure* actions -------------------------------------------------------------------------------------------

test('a session guard refuses an involved administrator as it refuses a client, and lets an uninvolved one through', function (string $as, Closure $run, ?string $message) {
    [$admin, $therapy, $counsellor] = aasgTherapy($as);

    $attempt = fn () => $run($admin, $therapy, $counsellor);

    if ($message === null) {
        $attempt();
        expect(true)->toBeTrue();

        return;
    }

    expect($attempt)->toThrow(SessionException::class, $message);
})->with([
    'before its end, the client' => ['client', fn (User $a, Therapy $t, Counsellor $c) => EnsureSessionIsPastItsEndAction::new()->execute(aasgDto($a, aasgSession($t, $c, 'IN_SESSION', false))), 'You can only end this session once its end time has passed.'],
    'before its end, uninvolved' => ['uninvolved', fn (User $a, Therapy $t, Counsellor $c) => EnsureSessionIsPastItsEndAction::new()->execute(aasgDto($a, aasgSession($t, $c, 'IN_SESSION', false))), null],
    'status, a guardian' => ['guardian', fn (User $a, Therapy $t, Counsellor $c) => EnsureCanUpdateSessionStatusAction::new()->execute(aasgDto($a, aasgSession($t, $c, 'PENDING', false))), AASG_NOT_ALLOWED],
    'status, uninvolved' => ['uninvolved', fn (User $a, Therapy $t, Counsellor $c) => EnsureCanUpdateSessionStatusAction::new()->execute(aasgDto($a, aasgSession($t, $c, 'PENDING', false))), null],
    'fail, the client before its end' => ['client', fn (User $a, Therapy $t, Counsellor $c) => EnsureCanFailSessionAction::new()->execute(aasgDto($a, aasgSession($t, $c, 'PENDING', false))), 'You can only end this session once its end time has passed.'],
    'fail, a guardian' => ['guardian', fn (User $a, Therapy $t, Counsellor $c) => EnsureCanFailSessionAction::new()->execute(aasgDto($a, aasgSession($t, $c, 'PENDING', true))), AASG_NOT_ALLOWED],
    'fail, uninvolved before its end' => ['uninvolved', fn (User $a, Therapy $t, Counsellor $c) => EnsureCanFailSessionAction::new()->execute(aasgDto($a, aasgSession($t, $c, 'PENDING', false))), null],
    'create, the client' => ['client', fn (User $a, Therapy $t) => EnsureCanCreateSessionAction::new()->execute(CreateSessionDTO::new()->fromArray(['user' => $a, 'for' => $t])), 'You are not allowed to create a session here.'],
    'create, a guardian' => ['guardian', fn (User $a, Therapy $t) => EnsureCanCreateSessionAction::new()->execute(CreateSessionDTO::new()->fromArray(['user' => $a, 'for' => $t])), 'You are not allowed to create a session here.'],
    'create, uninvolved' => ['uninvolved', fn (User $a, Therapy $t) => EnsureCanCreateSessionAction::new()->execute(CreateSessionDTO::new()->fromArray(['user' => $a, 'for' => $t])), null],
    'update, the client' => ['client', fn (User $a, Therapy $t, Counsellor $c) => EnsureCanUpdateSessionAction::new()->execute(aasgDto($a, aasgSession($t, $c, 'PENDING', false, ['start_time' => now()->addDay(), 'end_time' => now()->addDay()->addHour()]))), AASG_NOT_ALLOWED],
    'update, a guardian' => ['guardian', fn (User $a, Therapy $t, Counsellor $c) => EnsureCanUpdateSessionAction::new()->execute(aasgDto($a, aasgSession($t, $c, 'PENDING', false, ['start_time' => now()->addDay(), 'end_time' => now()->addDay()->addHour()]))), AASG_NOT_ALLOWED],
    'update, uninvolved' => ['uninvolved', fn (User $a, Therapy $t, Counsellor $c) => EnsureCanUpdateSessionAction::new()->execute(aasgDto($a, aasgSession($t, $c, 'PENDING', false, ['start_time' => now()->addDay(), 'end_time' => now()->addDay()->addHour()]))), null],
    'delete, the client' => ['client', fn (User $a, Therapy $t, Counsellor $c) => EnsureCanDeleteSessionAction::new()->execute(aasgDto($a, aasgSession($t, $c, 'PENDING', false, ['start_time' => now()->addDay(), 'end_time' => now()->addDay()->addHour()]))), AASG_NOT_ALLOWED],
    'delete, a guardian' => ['guardian', fn (User $a, Therapy $t, Counsellor $c) => EnsureCanDeleteSessionAction::new()->execute(aasgDto($a, aasgSession($t, $c, 'PENDING', false, ['start_time' => now()->addDay(), 'end_time' => now()->addDay()->addHour()]))), AASG_NOT_ALLOWED],
    'delete, uninvolved' => ['uninvolved', fn (User $a, Therapy $t, Counsellor $c) => EnsureCanDeleteSessionAction::new()->execute(aasgDto($a, aasgSession($t, $c, 'PENDING', false, ['start_time' => now()->addDay(), 'end_time' => now()->addDay()->addHour()]))), null],
    'topic, the client' => ['client', fn (User $a, Therapy $t, Counsellor $c) => EnsureCanChangeSessionTopicAction::new()->execute(aasgDto($a, aasgSession($t, $c, 'IN_SESSION', false))), AASG_NOT_ALLOWED],
    'topic, a guardian' => ['guardian', fn (User $a, Therapy $t, Counsellor $c) => EnsureCanChangeSessionTopicAction::new()->execute(aasgDto($a, aasgSession($t, $c, 'IN_SESSION', false))), AASG_NOT_ALLOWED],
    'topic, uninvolved' => ['uninvolved', fn (User $a, Therapy $t, Counsellor $c) => EnsureCanChangeSessionTopicAction::new()->execute(aasgDto($a, aasgSession($t, $c, 'IN_SESSION', false))), null],
]);

// --- confirming the other side's start or end ---------------------------------------------------------------------

test('an administrator who is a guardian of the client can\'t confirm the counsellor\'s end; the client-admin confirms as the client', function () {
    [$guardian, $therapy, $counsellor] = aasgTherapy('guardian');
    $askedByCounsellor = ['updatedby_type' => Counsellor::class, 'updatedby_id' => $counsellor->id];
    $session = aasgSession($therapy, $counsellor, SessionStatusEnum::held_confirmation->value, pastEnd: true, attributes: $askedByCounsellor);

    expect(EnsureConfirmedByAnotherPersonAction::mayConfirm($session, $guardian))->toBeFalse();

    [$clientAdmin, $own, $ownCounsellor] = aasgTherapy('client');
    $ownSession = aasgSession($own, $ownCounsellor, SessionStatusEnum::held_confirmation->value, pastEnd: true, attributes: ['updatedby_type' => Counsellor::class, 'updatedby_id' => $ownCounsellor->id]);

    expect(EnsureConfirmedByAnotherPersonAction::mayConfirm($ownSession, $clientAdmin))->toBeTrue();
});

test('an administrator who is the client can\'t confirm their own end request; one the therapy doesn\'t involve can', function () {
    [$admin, $therapy, $counsellor] = aasgTherapy('client');
    $session = aasgSession($therapy, $counsellor, SessionStatusEnum::held_confirmation->value, pastEnd: true, attributes: ['updatedby_type' => User::class, 'updatedby_id' => $admin->id]);

    expect(EnsureConfirmedByAnotherPersonAction::mayConfirm($session, $admin))->toBeFalse()
        ->and(EnsureConfirmedByAnotherPersonAction::mayConfirm($session, aasgAdmin()))->toBeTrue();
});

test('when whoever asked is gone, only an administrator the therapy doesn\'t involve confirms', function () {
    [$admin, $therapy, $counsellor] = aasgTherapy('client');
    $session = aasgSession($therapy, $counsellor, SessionStatusEnum::held_confirmation->value, pastEnd: true, attributes: ['updatedby_type' => User::class, 'updatedby_id' => 999999]);
    $confirm = fn (User $who) => EnsureConfirmedByAnotherPersonAction::new()->execute(aasgDto($who, $session), SessionStatusEnum::held->value);

    expect(fn () => $confirm($admin))->toThrow(SessionException::class, __('sessions.errors.asker_gone'))
        ->and(EnsureConfirmedByAnotherPersonAction::mayConfirm($session, $admin))->toBeFalse();

    $outsider = aasgAdmin();
    $confirm($outsider);
    expect(EnsureConfirmedByAnotherPersonAction::mayConfirm($session, $outsider))->toBeTrue();
});

// --- creating a session -------------------------------------------------------------------------------------------

test('an administrator who counsels the therapy adds a session as its counsellor, not as an administrator', function () {
    $admin = aasgAdmin();
    $counsellor = Counsellor::factory()->create(['user_id' => $admin->id]);
    $therapy = Therapy::factory()->create(['addedby_type' => User::class, 'addedby_id' => User::factory()->adult()->create()->id, 'counsellor_id' => $counsellor->id, 'payment_type' => 'FREE']);
    $dto = CreateSessionDTO::new()->fromArray([
        'user' => $admin, 'for' => $therapy, 'name' => 'aasg session', 'about' => 'aasg about', 'type' => 'ONLINE', 'paymentType' => 'FREE',
        'startTime' => now()->addDay(), 'endTime' => now()->addDay()->addHour(),
    ]);

    EnsureCanCreateSessionAction::new()->execute($dto);
    $session = CreateSessionAction::new()->execute($dto);

    expect($session->addedby_type)->toBe(Counsellor::class)->and((int) $session->addedby_id)->toBe($counsellor->id);
});
