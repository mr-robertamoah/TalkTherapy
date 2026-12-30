<?php

use App\Actions\AccountSetup\EnsureCanSetUpCounsellorAction;
use App\Actions\AccountSetup\VerifyCounsellorDirectlyAction;
use App\Actions\CounsellorVerification\EnsureCounsellorMayTakeOnClientsAction;
use App\Actions\CounsellorVerification\RecordCounsellorVerificationEventAction;
use App\Actions\Request\CreateRequestAction;
use App\Actions\Request\RespondToCounsellorVerificationRequestAction;
use App\Actions\Request\SupersedePendingCounsellorVerificationRequestsAction;
use App\DTOs\CreateRequestDTO;
use App\DTOs\RequestResponseDTO;
use App\Enums\AdminAccountSetupEventActionEnum as SetupEvent;
use App\Enums\AdministratorTypeEnum;
use App\Enums\CounsellorVerificationEventEnum;
use App\Enums\RequestStatusEnum;
use App\Enums\RequestTypeEnum;
use App\Exceptions\CounsellorException;
use App\Exceptions\UserException;
use App\Models\AdminAccountSetupEvent;
use App\Models\Administrator;
use App\Models\Counsellor;
use App\Models\CounsellorVerificationEvent;
use App\Models\Profession;
use App\Models\Report;
use App\Models\Request;
use App\Models\Suspension;
use App\Models\Therapy;
use App\Models\User;
use App\Notifications\AccountInviteNotification;
use App\Notifications\CounsellorRevocationLiftedAdminNotification;
use App\Notifications\CounsellorVerifiedByAdminNotification;
use App\Support\CounsellorVerification;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;

// SCRUM-576 (SCRUM-573 M3): a super administrator makes someone a verified counsellor ("Add counsellor": an existing
// person or a new account) or verifies an existing counsellor directly ("Verify now") -- with a reason only
// administrators see, the normal end date, a pending request closed as superseded, and every change logged.

const ACS3_REASON = 'Known to the team; vouched for in person.';

function acs3Admin(bool $super = true): User
{
    return User::factory()->adult()->has(Administrator::factory()->state(['type' => $super ? AdministratorTypeEnum::super->value : AdministratorTypeEnum::normal->value]))->create();
}

function acs3Profession(): Profession
{
    return Profession::query()->create(['name' => 'Clinical Psychologist '.uniqid()]);
}

function acs3Existing(User $person, Profession $profession, array $overrides = []): array
{
    return ['mode' => 'existing', 'userId' => $person->id, 'professionId' => $profession->id, 'phone' => '0241234567', 'reason' => ACS3_REASON, ...$overrides];
}

function acs3New(Profession $profession, array $overrides = []): array
{
    return [
        'mode' => 'new',
        'firstName' => 'Esi',
        'lastName' => 'Owusu',
        'email' => 'esi.owusu@example.test',
        'username' => null,
        'dob' => now()->subYears(35)->toDateString(),
        'country' => 'Ghana',
        'professionId' => $profession->id,
        'phone' => null,
        'reason' => ACS3_REASON,
        ...$overrides,
    ];
}

function acs3Suspend(User $user, string $scope): void
{
    $report = new Report(['description' => 'x', 'data' => []]);
    $report->addedby()->associate(User::factory()->create());
    $report->save();
    Suspension::create(['user_id' => $user->id, 'report_id' => $report->id, 'scope' => $scope, 'starts_at' => now(), 'public_reason' => 'For the test.']);
}

function acs3PendingRequest(Counsellor $counsellor, User $to): Request
{
    return CreateRequestAction::new()->execute(CreateRequestDTO::new()->fromArray([
        'from' => $counsellor,
        'to' => $to,
        'for' => $counsellor,
        'type' => RequestTypeEnum::counsellor->value,
        'data' => [],
    ]));
}

// Nothing was created, verified or logged, and nobody was told.
function acs3NothingChanged(int $counsellorsBefore): void
{
    expect(Counsellor::withTrashed()->count())->toBe($counsellorsBefore)
        ->and(CounsellorVerificationEvent::query()->count())->toBe(0)
        ->and(AdminAccountSetupEvent::query()->count())->toBe(0);
    Notification::assertNothingSent();
}

test('only a super administrator can add or verify a counsellor', function (?string $who) {
    Notification::fake();
    $person = User::factory()->adult()->create();
    $counsellor = Counsellor::factory()->unverified()->create(['user_id' => User::factory()->adult()->create()->id]);
    $profession = acs3Profession();
    $actor = match ($who) {
        'normal admin' => acs3Admin(super: false),
        'user' => User::factory()->adult()->create(),
        default => null,
    };

    $request = $actor ? $this->actingAs($actor) : $this;
    $request->postJson(route('admin.account_setup.counsellors.store'), acs3Existing($person, $profession))->assertStatus($actor ? 403 : 401);
    $request->postJson(route('admin.account_setup.counsellors.store'), acs3New($profession))->assertStatus($actor ? 403 : 401);
    $request->postJson(route('admin.account_setup.counsellors.verify', ['counsellorId' => $counsellor->id]), ['reason' => ACS3_REASON])->assertStatus($actor ? 403 : 401);

    expect($person->counsellor()->exists())->toBeFalse()
        ->and($counsellor->fresh()->verified_at)->toBeNull()
        ->and(User::query()->where('email', 'esi.owusu@example.test')->exists())->toBeFalse();
    acs3NothingChanged(1);
})->with(['normal admin', 'user', 'guest' => [null]]);

test('a normal administrator is refused before validation, so learns nothing from "already taken"', function () {
    $taken = User::factory()->create(['email' => 'taken@example.test']);

    $this->actingAs(acs3Admin(super: false))
        ->postJson(route('admin.account_setup.counsellors.store'), acs3New(acs3Profession(), ['email' => $taken->email]))
        ->assertForbidden()
        ->assertJsonMissingPath('errors');
});

test('an existing adult becomes a verified counsellor: normal end date, the reason with the administrator, no request, logged, told once', function () {
    Notification::fake();
    $this->freezeSecond();
    $admin = acs3Admin();
    $person = User::factory()->adult()->create();
    $profession = acs3Profession();

    $this->actingAs($admin)
        ->postJson(route('admin.account_setup.counsellors.store'), acs3Existing($person, $profession))
        ->assertOk()
        ->assertJsonPath('counsellor.username', $person->username)
        ->assertJsonPath('counsellor.verification.state', 'verified');

    $counsellor = $person->counsellor()->sole();
    expect($counsellor->isVerified())->toBeTrue()
        ->and($counsellor->profession_id)->toBe($profession->id)
        ->and($counsellor->phone)->toBe('0241234567')
        ->and($counsellor->verified_at->equalTo(now()))->toBeTrue()
        ->and($counsellor->verification_expires_at->equalTo(now()->addMonths(CounsellorVerification::periodMonths())))->toBeTrue();

    $event = CounsellorVerificationEvent::query()->sole();
    expect($event->event)->toBe(CounsellorVerificationEventEnum::verified)
        ->and($event->actor_user_id)->toBe($admin->id)
        ->and($event->reason)->toBe(ACS3_REASON)
        ->and($event->request_id)->toBeNull()
        ->and($event->license_ids)->toBeNull();

    $rows = AdminAccountSetupEvent::query()->orderBy('id')->get();
    expect($rows->pluck('action')->all())->toBe([SetupEvent::counsellorCreated, SetupEvent::counsellorVerified]);
    foreach ($rows as $row) {
        expect($row->admin_user_id)->toBe($admin->id)
            ->and($row->subject_user_id)->toBe($person->id)
            ->and($row->counsellor_id)->toBe($counsellor->id)
            ->and($row->reason)->toBe(ACS3_REASON);
    }

    Notification::assertSentToTimes($person, CounsellorVerifiedByAdminNotification::class, 1);
    Notification::assertCount(1);
    Notification::assertSentTo($person, CounsellorVerifiedByAdminNotification::class, function ($notification, $channels, $notifiable) {
        $text = json_encode($notification->toArray($notifiable)).implode(' ', $notification->toMail($notifiable)->introLines)
            .json_encode(CounsellorVerifiedByAdminNotification::present($notification->toArray($notifiable)));

        return $channels === ['database', 'mail'] && ! str_contains($text, 'vouched') && ($notification->toArray($notifiable)['newProfile'] ?? null) === true;
    });
});

test('a new person gets an account, one invite and a verified counsellor profile, all logged', function () {
    Notification::fake();
    $admin = acs3Admin();
    $profession = acs3Profession();

    $this->actingAs($admin)
        ->postJson(route('admin.account_setup.counsellors.store'), acs3New($profession))
        ->assertOk()
        ->assertJsonPath('counsellor.verification.state', 'verified');

    $user = User::query()->where('email', 'esi.owusu@example.test')->sole();
    expect($user->awaitingInvite())->toBeTrue()
        ->and($user->hasPassword())->toBeFalse()
        ->and($user->counsellor->isVerified())->toBeTrue()
        ->and($user->counsellor->profession_id)->toBe($profession->id)
        ->and($user->counsellor->phone)->toBeNull();

    expect(AdminAccountSetupEvent::query()->orderBy('id')->pluck('action')->all())
        ->toBe([SetupEvent::userCreated, SetupEvent::counsellorCreated, SetupEvent::counsellorVerified]);

    Notification::assertSentToTimes($user, AccountInviteNotification::class, 1);
    Notification::assertSentToTimes($user, CounsellorVerifiedByAdminNotification::class, 1);
    Notification::assertCount(2);
    // Not yet verified email: in-app only until they accept the invite.
    Notification::assertSentTo($user, CounsellorVerifiedByAdminNotification::class, fn ($n, $channels) => $channels === ['database']);
});

test('the new person\'s fields are checked as "Create user" checks them', function (array $overrides, string $field) {
    Notification::fake();
    User::factory()->create(['email' => 'taken@example.test']);

    $this->actingAs(acs3Admin())
        ->postJson(route('admin.account_setup.counsellors.store'), acs3New(acs3Profession(), $overrides))
        ->assertUnprocessable()->assertJsonValidationErrors([$field]);

    acs3NothingChanged(0);
})->with([
    'a taken email' => [['email' => 'taken@example.test'], 'email'],
    'under 18' => [['dob' => now()->subYears(17)->toDateString()], 'dob'],
    'no date of birth' => [['dob' => null], 'dob'],
]);

test('a profession and a reason of at least 10 characters are required', function (array $overrides, string $field) {
    Notification::fake();
    $person = User::factory()->adult()->create();

    $this->actingAs(acs3Admin())
        ->postJson(route('admin.account_setup.counsellors.store'), acs3Existing($person, acs3Profession(), $overrides))
        ->assertUnprocessable()->assertJsonValidationErrors([$field]);

    acs3NothingChanged(0);
})->with([
    'no reason' => [['reason' => ''], 'reason'],
    'a short reason' => [['reason' => 'ok'], 'reason'],
    'no profession' => [['professionId' => null], 'professionId'],
    'an unknown profession' => [['professionId' => 999999], 'professionId'],
    'a long phone' => [['phone' => '01234567890123'], 'phone'],
    'no person' => [['userId' => null], 'userId'],
    'an unknown mode' => [['mode' => 'other'], 'mode'],
]);

test('ineligible people are refused on the server whatever the picker showed', function (Closure $make, string $message, int $status = 422) {
    Notification::fake();
    $admin = acs3Admin();
    $person = $make($admin);
    $before = Counsellor::withTrashed()->count();
    $payload = acs3Existing($person instanceof User ? $person : $admin, acs3Profession(), is_int($person) ? ['userId' => $person] : []);

    $this->actingAs($admin)
        ->postJson(route('admin.account_setup.counsellors.store'), $payload)
        ->assertStatus($status)
        ->assertJsonPath('message', $message);

    acs3NothingChanged($before);
})->with([
    'a minor' => [fn () => User::factory()->create(['dob' => now()->subYears(16)->toDateString()]), EnsureCanSetUpCounsellorAction::MINOR],
    'no date of birth' => [fn () => User::factory()->create(['dob' => null]), EnsureCanSetUpCounsellorAction::NO_DOB],
    'account suspended' => [function () {
        $user = User::factory()->adult()->create();
        acs3Suspend($user, 'account');

        return $user;
    }, EnsureCanSetUpCounsellorAction::SUSPENDED],
    'suspended as a counsellor' => [function () {
        $user = User::factory()->adult()->create();
        acs3Suspend($user, 'counsellor');

        return $user;
    }, EnsureCanSetUpCounsellorAction::SUSPENDED],
    'a closed account' => [function () {
        $user = User::factory()->adult()->create();
        $user->delete();

        return $user;
    }, EnsureCanSetUpCounsellorAction::CLOSED],
    'an anonymised account' => [fn () => User::factory()->adult()->create(['anonymised_at' => now()]), EnsureCanSetUpCounsellorAction::CLOSED],
    'themself' => [fn (User $admin) => $admin, EnsureCanSetUpCounsellorAction::SELF],
    'an administrator' => [fn () => acs3Admin(super: false), EnsureCanSetUpCounsellorAction::ADMINISTRATOR],
    'already a counsellor' => [function () {
        $user = User::factory()->adult()->create();
        Counsellor::factory()->unverified()->create(['user_id' => $user->id]);

        return $user;
    }, EnsureCanSetUpCounsellorAction::ALREADY_COUNSELLOR],
    'a deleted counsellor profile' => [function () {
        $user = User::factory()->adult()->create();
        Counsellor::factory()->unverified()->create(['user_id' => $user->id])->delete();

        return $user;
    }, EnsureCanSetUpCounsellorAction::ALREADY_COUNSELLOR],
    // An id that belongs to nobody.
    'no such account' => [fn () => (User::query()->max('id') ?? 0) + 1000, EnsureCanSetUpCounsellorAction::NOT_FOUND, 404],
]);

test('"Verify now" verifies an unverified or ended counsellor, closes their waiting request as superseded, and is logged', function (string $state, CounsellorVerificationEventEnum $expected) {
    Notification::fake();
    $this->freezeSecond();
    $admin = acs3Admin();
    $factory = Counsellor::factory();
    $factory = match ($state) {
        'unverified' => $factory->unverified(),
        'lapsed' => $factory->lapsed(),
    };
    $counsellor = $factory->create(['user_id' => User::factory()->adult()->create()->id]);
    $waiting = acs3PendingRequest($counsellor, acs3Admin(super: false));
    $firstVerified = $counsellor->verified_at;

    $this->actingAs($admin)
        ->postJson(route('admin.account_setup.counsellors.verify', ['counsellorId' => $counsellor->id]), ['reason' => ACS3_REASON])
        ->assertOk()
        ->assertJsonPath('counsellor.verification.state', 'verified');

    $counsellor->refresh();
    expect($counsellor->isVerified())->toBeTrue()
        ->and($counsellor->verification_revoked_at)->toBeNull()
        ->and($counsellor->verification_expires_at->equalTo(now()->addMonths(CounsellorVerification::periodMonths())))->toBeTrue()
        // The first verified date is kept.
        ->and($counsellor->verified_at->toDateTimeString())->toBe(($firstVerified ?? now())->toDateTimeString());

    $waiting->refresh();
    expect($waiting->status)->toBe(RequestStatusEnum::superseded->value)
        ->and($waiting->data['reason'])->toBe(SupersedePendingCounsellorVerificationRequestsAction::REASON)
        ->and($waiting->responded_by_id)->toBeNull();

    $event = CounsellorVerificationEvent::query()->sole();
    expect($event->event)->toBe($expected)
        ->and($event->actor_user_id)->toBe($admin->id)
        ->and($event->reason)->toBe(ACS3_REASON)
        ->and($event->request_id)->toBeNull();

    $row = AdminAccountSetupEvent::query()->sole();
    expect($row->action)->toBe(SetupEvent::counsellorVerified)
        ->and($row->subject_user_id)->toBe($counsellor->user_id)
        ->and($row->counsellor_id)->toBe($counsellor->id)
        ->and($row->reason)->toBe(ACS3_REASON);

    Notification::assertSentToTimes($counsellor->user, CounsellorVerifiedByAdminNotification::class, 1);
    Notification::assertCount(1);
    Notification::assertSentTo($counsellor->user, CounsellorVerifiedByAdminNotification::class, fn ($n, $c, $notifiable) => ($n->toArray($notifiable)['newProfile'] ?? null) === false
        && ! str_contains(json_encode($n->toArray($notifiable)).implode(' ', $n->toMail($notifiable)->introLines), 'vouched'));
})->with([
    'never verified' => ['unverified', CounsellorVerificationEventEnum::verified],
    'ended' => ['lapsed', CounsellorVerificationEventEnum::reverified],
]);

test('"Verify now" leaves other people\'s and other kinds of requests alone', function () {
    Notification::fake();
    $counsellor = Counsellor::factory()->unverified()->create(['user_id' => User::factory()->adult()->create()->id]);
    $other = Counsellor::factory()->unverified()->create(['user_id' => User::factory()->adult()->create()->id]);
    $othersRequest = acs3PendingRequest($other, acs3Admin(super: false));

    $this->actingAs(acs3Admin())
        ->postJson(route('admin.account_setup.counsellors.verify', ['counsellorId' => $counsellor->id]), ['reason' => ACS3_REASON])
        ->assertOk();

    expect($othersRequest->fresh()->status)->toBe(RequestStatusEnum::pending->value);
});

test('"Verify now" is refused for a counsellor who is already verified, deleted, or not eligible', function (Closure $make, string $message, int $status = 422) {
    Notification::fake();
    $admin = acs3Admin();
    $counsellor = $make($admin);
    $waiting = $counsellor->exists && ! $counsellor->trashed() ? acs3PendingRequest($counsellor, acs3Admin(super: false)) : null;
    $before = $counsellor->exists ? $counsellor->fresh()?->only(['verified_at', 'verification_expires_at']) : null;

    $this->actingAs($admin)
        ->postJson(route('admin.account_setup.counsellors.verify', ['counsellorId' => $counsellor->id ?? 999999]), ['reason' => ACS3_REASON])
        ->assertStatus($status)
        ->assertJsonPath('message', $message);

    // Nothing changed -- the waiting request too (the transaction rolled back).
    expect(CounsellorVerificationEvent::query()->count())->toBe(0)
        ->and(AdminAccountSetupEvent::query()->count())->toBe(0);
    if ($waiting) {
        expect($waiting->fresh()->status)->toBe(RequestStatusEnum::pending->value)
            ->and($counsellor->fresh()->only(['verified_at', 'verification_expires_at']))->toEqual($before);
    }
    Notification::assertNothingSent();
})->with([
    'already verified' => [fn () => Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]), VerifyCounsellorDirectlyAction::ALREADY_VERIFIED],
    'a deleted profile' => [function () {
        $counsellor = Counsellor::factory()->unverified()->create(['user_id' => User::factory()->adult()->create()->id]);
        $counsellor->delete();

        return $counsellor;
    }, EnsureCanSetUpCounsellorAction::NOT_FOUND, 404],
    'no such counsellor' => [fn () => new Counsellor, EnsureCanSetUpCounsellorAction::NOT_FOUND, 404],
    'their own profile' => [fn (User $admin) => Counsellor::factory()->unverified()->create(['user_id' => $admin->id]), EnsureCanSetUpCounsellorAction::SELF],
    'an administrator\'s' => [fn () => Counsellor::factory()->unverified()->create(['user_id' => acs3Admin(super: false)->id]), EnsureCanSetUpCounsellorAction::ADMINISTRATOR],
    'now under 18' => [fn () => Counsellor::factory()->unverified()->create(['user_id' => User::factory()->create(['dob' => now()->subYears(17)->toDateString()])->id]), EnsureCanSetUpCounsellorAction::MINOR],
    'suspended' => [function () {
        $user = User::factory()->adult()->create();
        acs3Suspend($user, 'counsellor');

        return Counsellor::factory()->lapsed()->create(['user_id' => $user->id]);
    }, EnsureCanSetUpCounsellorAction::SUSPENDED],
    'a closed account' => [function () {
        $user = User::factory()->adult()->create();
        $counsellor = Counsellor::factory()->lapsed()->create(['user_id' => $user->id]);
        $user->delete();

        return $counsellor;
    }, EnsureCanSetUpCounsellorAction::CLOSED],
]);

test('"Verify now" needs a reason', function () {
    Notification::fake();
    $counsellor = Counsellor::factory()->unverified()->create(['user_id' => User::factory()->adult()->create()->id]);

    $this->actingAs(acs3Admin())
        ->postJson(route('admin.account_setup.counsellors.verify', ['counsellorId' => $counsellor->id]), ['reason' => 'short'])
        ->assertUnprocessable()->assertJsonValidationErrors(['reason']);

    expect($counsellor->fresh()->verified_at)->toBeNull();
    acs3NothingChanged(1);
});

test('if any step fails, nothing is left behind: no account, profile, invite, log row or notice', function () {
    $admin = acs3Admin();
    $profession = acs3Profession();
    $sent = 0;
    Event::listen(NotificationSent::class, function () use (&$sent) {
        $sent++;
    });
    // The verification history can't be written: the last step.
    Schema::drop('counsellor_verification_events');

    $this->actingAs($admin)->postJson(route('admin.account_setup.counsellors.store'), acs3New($profession))->assertServerError();

    expect(User::query()->where('email', 'esi.owusu@example.test')->exists())->toBeFalse()
        ->and(Counsellor::withTrashed()->count())->toBe(0)
        ->and(AdminAccountSetupEvent::query()->count())->toBe(0)
        ->and(DB::table('account_invite_tokens')->count())->toBe(0)
        ->and($sent)->toBe(0);
});

test('the counsellors page gives a super administrator the professions to choose from, and nobody else', function () {
    $profession = acs3Profession();

    $this->actingAs(acs3Admin())->get(route('administrator.counsellors'))
        ->assertInertia(fn ($page) => $page->component('Admin/People/Counsellors')
            ->where('professions', [['id' => $profession->id, 'name' => $profession->name]])
            ->has('inviteExpiryDays'));

    $this->actingAs(acs3Admin(super: false))->get(route('administrator.counsellors'))
        ->assertInertia(fn ($page) => $page->where('professions', []));
});

test('the picker says whether someone is still waiting to use their invite, as User::awaitingInvite() does', function () {
    $invited = User::factory()->unverified()->adult()->create(['firstName' => 'Waitingperson', 'password' => null]);
    $active = User::factory()->adult()->create(['firstName' => 'Waitingperson']);
    $unverifiedWithPassword = User::factory()->unverified()->adult()->create(['firstName' => 'Waitingperson']);
    $google = User::factory()->unverified()->adult()->create(['firstName' => 'Waitingperson', 'password' => null, 'google_id' => 'g-123']);

    $rows = collect($this->actingAs(acs3Admin())->getJson(route('admin.account_setup.people', ['search' => 'Waitingperson']))->assertOk()->json('data'))->keyBy('id');

    foreach ([$invited, $active, $unverifiedWithPassword, $google] as $user) {
        expect($rows[$user->id]['invite_pending'])->toBe($user->fresh()->awaitingInvite());
    }
    expect($rows[$invited->id]['invite_pending'])->toBeTrue()
        ->and($rows->filter(fn ($row) => $row['invite_pending'])->keys()->all())->toBe([$invited->id]);
});

// ---- User decision A (2026-12-30): lifting a revocation ------------------------------------------------------------

// A counsellor whose verification $revoker revoked (the event their history shows), with a request still waiting.
function acs3Revoked(User $revoker): Counsellor
{
    $counsellor = Counsellor::factory()->state(['verification_revoked_at' => now()->subDay()])->create(['user_id' => User::factory()->adult()->create()->id]);
    RecordCounsellorVerificationEventAction::new()->execute($counsellor, CounsellorVerificationEventEnum::revoked, $revoker, reason: 'Licence number reported as not theirs.', expiresAt: $counsellor->verification_expires_at);

    return $counsellor;
}

test('a revoked counsellor is refused without the explicit "lift the revocation" tick, and nothing changes', function (array $extra) {
    $revoker = acs3Admin(super: false);
    $counsellor = acs3Revoked($revoker);
    $waiting = acs3PendingRequest($counsellor, $revoker);
    Notification::fake();

    $this->actingAs(acs3Admin())
        ->postJson(route('admin.account_setup.counsellors.verify', ['counsellorId' => $counsellor->id]), ['reason' => ACS3_REASON, ...$extra])
        ->assertUnprocessable()
        ->assertJsonPath('message', VerifyCounsellorDirectlyAction::REVOKED);

    expect($counsellor->fresh()->verification_revoked_at)->not->toBeNull()
        ->and($waiting->fresh()->status)->toBe(RequestStatusEnum::pending->value)
        ->and(CounsellorVerificationEvent::query()->where('event', '!=', CounsellorVerificationEventEnum::revoked->value)->count())->toBe(0)
        ->and(AdminAccountSetupEvent::query()->count())->toBe(0);
    Notification::assertNothingSent();
})->with(['no flag' => [[]], 'flag false' => [['liftRevocation' => false]]]);

test('with the tick, the revocation is lifted: verified, marked on the event and the log row, and whoever revoked it is told (without the reason)', function () {
    $this->freezeSecond();
    $revoker = acs3Admin(super: false);
    $counsellor = acs3Revoked($revoker);
    $waiting = acs3PendingRequest($counsellor, $revoker);
    $admin = acs3Admin();
    Notification::fake();

    $this->actingAs($admin)
        ->postJson(route('admin.account_setup.counsellors.verify', ['counsellorId' => $counsellor->id]), ['reason' => ACS3_REASON, 'liftRevocation' => true])
        ->assertOk()
        ->assertJsonPath('counsellor.verification.state', 'verified');

    $counsellor->refresh();
    expect($counsellor->isVerified())->toBeTrue()
        ->and($counsellor->verification_revoked_at)->toBeNull()
        ->and($counsellor->verification_expires_at->equalTo(now()->addMonths(CounsellorVerification::periodMonths())))->toBeTrue()
        ->and($waiting->fresh()->status)->toBe(RequestStatusEnum::superseded->value);

    $event = CounsellorVerificationEvent::query()->latest('id')->first();
    expect($event->event)->toBe(CounsellorVerificationEventEnum::revocationLifted)
        ->and($event->actor_user_id)->toBe($admin->id)
        ->and($event->reason)->toBe(ACS3_REASON);

    $row = AdminAccountSetupEvent::query()->sole();
    expect($row->action)->toBe(SetupEvent::revocationLifted)
        ->and($row->related_user_id)->toBe($revoker->id)
        ->and($row->counsellor_id)->toBe($counsellor->id)
        ->and($row->reason)->toBe(ACS3_REASON);

    Notification::assertSentToTimes($revoker, CounsellorRevocationLiftedAdminNotification::class, 1);
    Notification::assertSentToTimes($counsellor->user, CounsellorVerifiedByAdminNotification::class, 1);
    Notification::assertCount(2);
    Notification::assertSentTo($revoker, CounsellorRevocationLiftedAdminNotification::class, function ($n, $channels, $notifiable) use ($counsellor) {
        $mail = $n->toMail($notifiable);
        $text = json_encode($n->toArray($notifiable)).implode(' ', $mail->introLines).json_encode(CounsellorRevocationLiftedAdminNotification::present($n->toArray($notifiable)));

        return ! str_contains($text, 'vouched') && str_contains($mail->actionUrl, 'search='.$counsellor->user->username);
    });
});

test('the revoking administrator isn\'t told when they lifted it themselves, or are no longer an administrator', function (bool $self) {
    $revoker = $self ? acs3Admin() : acs3Admin(super: false);
    $counsellor = acs3Revoked($revoker);
    if (! $self) {
        $revoker->administrator()->delete();
    }
    Notification::fake();

    $this->actingAs($self ? $revoker : acs3Admin())
        ->postJson(route('admin.account_setup.counsellors.verify', ['counsellorId' => $counsellor->id]), ['reason' => ACS3_REASON, 'liftRevocation' => true])
        ->assertOk();

    Notification::assertNotSentTo($revoker, CounsellorRevocationLiftedAdminNotification::class);
})->with(['themself' => [true], 'no longer an administrator' => [false]]);

test('the tick changes nothing for a counsellor who isn\'t revoked', function () {
    $counsellor = Counsellor::factory()->lapsed()->create(['user_id' => User::factory()->adult()->create()->id]);
    Notification::fake();

    $this->actingAs(acs3Admin())
        ->postJson(route('admin.account_setup.counsellors.verify', ['counsellorId' => $counsellor->id]), ['reason' => ACS3_REASON, 'liftRevocation' => true])
        ->assertOk();

    expect(CounsellorVerificationEvent::query()->sole()->event)->toBe(CounsellorVerificationEventEnum::reverified)
        ->and(AdminAccountSetupEvent::query()->sole()->action)->toBe(SetupEvent::counsellorVerified)
        ->and(AdminAccountSetupEvent::query()->sole()->related_user_id)->toBeNull();
    Notification::assertNotSentTo(User::query()->whereKeyNot($counsellor->user_id)->get(), CounsellorRevocationLiftedAdminNotification::class);
});

test('the counsellors list shows a super administrator the latest revocation, and nobody else', function () {
    $revoker = acs3Admin(super: false);
    $counsellor = acs3Revoked($revoker);

    $this->actingAs(acs3Admin())->get(route('administrator.counsellors'))
        ->assertInertia(fn ($page) => $page
            ->where('counsellors.data.0.id', $counsellor->id)
            ->where('counsellors.data.0.revocation.reason', 'Licence number reported as not theirs.')
            ->where('counsellors.data.0.revocation.by.username', $revoker->username)
            ->has('counsellors.data.0.revocation.at'));

    $this->actingAs(acs3Admin(super: false))->get(route('administrator.counsellors'))
        ->assertInertia(fn ($page) => $page->missing('counsellors.data.0.revocation'));
});

// ---- other review follow-ups ---------------------------------------------------------------------------------------

test('the action checks the reason again (trimmed): too short is refused before anything changes', function () {
    $counsellor = Counsellor::factory()->unverified()->create(['user_id' => User::factory()->adult()->create()->id]);
    $waiting = acs3PendingRequest($counsellor, acs3Admin(super: false));

    expect(fn () => DB::transaction(fn () => VerifyCounsellorDirectlyAction::new()->execute(acs3Admin(), $counsellor, '   short    ')))
        ->toThrow(UserException::class, VerifyCounsellorDirectlyAction::REASON);

    expect($counsellor->fresh()->verified_at)->toBeNull()
        ->and($waiting->fresh()->status)->toBe(RequestStatusEnum::pending->value);
});

test('a superseded request can\'t be accepted afterwards: answering it does nothing', function () {
    $admin = acs3Admin();
    $counsellor = Counsellor::factory()->unverified()->create(['user_id' => User::factory()->adult()->create()->id]);
    $waiting = acs3PendingRequest($counsellor, acs3Admin(super: false));
    Notification::fake();

    $this->actingAs($admin)
        ->postJson(route('admin.account_setup.counsellors.verify', ['counsellorId' => $counsellor->id]), ['reason' => ACS3_REASON])
        ->assertOk();
    $expiresAt = $counsellor->fresh()->verification_expires_at;
    $events = CounsellorVerificationEvent::query()->count();

    $result = RespondToCounsellorVerificationRequestAction::new()->execute(RequestResponseDTO::new()->fromArray([
        'response' => 'accepted',
        'request' => $waiting->fresh(),
        'user' => acs3Admin(),
    ]));

    expect($result->status)->toBe(RequestStatusEnum::superseded->value)
        ->and($waiting->fresh()->status)->toBe(RequestStatusEnum::superseded->value)
        ->and($counsellor->fresh()->verification_expires_at->equalTo($expiresAt))->toBeTrue()
        ->and(CounsellorVerificationEvent::query()->count())->toBe($events);
});

// ---- User decision B (2026-12-30): no new clients until the invite is used -----------------------------------------

test('a counsellor added as a new person stays verified but takes on no new clients until they set up their account', function () {
    Notification::fake();
    $this->actingAs(acs3Admin())
        ->postJson(route('admin.account_setup.counsellors.store'), acs3New(acs3Profession()))
        ->assertOk();
    $counsellor = User::query()->where('email', 'esi.owusu@example.test')->sole()->counsellor;

    expect($counsellor->isVerified())->toBeTrue()
        ->and($counsellor->isAwaitingInvite())->toBeTrue()
        ->and($counsellor->mayTakeOnClients())->toBeFalse()
        ->and(fn () => EnsureCounsellorMayTakeOnClientsAction::new()->execute($counsellor))
        ->toThrow(CounsellorException::class, EnsureCounsellorMayTakeOnClientsAction::AWAITING_INVITE)
        ->and(fn () => EnsureCounsellorMayTakeOnClientsAction::new()->execute($counsellor, asTarget: true))
        ->toThrow(CounsellorException::class, EnsureCounsellorMayTakeOnClientsAction::TARGET_AWAITING_INVITE)
        ->and(fn () => EnsureCounsellorMayTakeOnClientsAction::new()->execute($counsellor, asTarget: true, forDiscussion: true))
        ->toThrow(CounsellorException::class, EnsureCounsellorMayTakeOnClientsAction::TARGET_AWAITING_INVITE);

    // Once they set their password from the invite (which verifies the email), they may.
    $counsellor->user->forceFill(['password' => Hash::make('quiet-harbour-2026'), 'email_verified_at' => now()])->save();
    $counsellor = $counsellor->fresh();

    expect($counsellor->isAwaitingInvite())->toBeFalse()
        ->and($counsellor->mayTakeOnClients())->toBeTrue();
    EnsureCounsellorMayTakeOnClientsAction::new()->execute($counsellor);
});

test('a client can\'t start a therapy with a counsellor still waiting to use their invite', function () {
    Notification::fake();
    $this->actingAs(acs3Admin())
        ->postJson(route('admin.account_setup.counsellors.store'), acs3New(acs3Profession()))
        ->assertOk();
    $counsellor = User::query()->where('email', 'esi.owusu@example.test')->sole()->counsellor;
    $client = User::factory()->adult()->create();

    $before = Therapy::query()->count();
    $this->actingAs($client)->postJson('api/therapies', [
        'name' => 'New therapy', 'backgroundStory' => 'A story.', 'anonymous' => false, 'allowInPerson' => false, 'public' => true,
        'sessionType' => 'ONCE', 'paymentType' => 'FREE', 'maxSessions' => 1, 'counsellorId' => $counsellor->id,
    ])->assertStatus(422)->assertJsonPath('message', EnsureCounsellorMayTakeOnClientsAction::TARGET_AWAITING_INVITE);

    expect(Therapy::query()->count())->toBe($before);
});

test('counsellors with an account set up the usual way are not affected', function () {
    $counsellor = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create()->id]);
    $googleOnly = Counsellor::factory()->create(['user_id' => User::factory()->adult()->create(['password' => null, 'google_id' => 'g-1'])->id]);

    expect($counsellor->isAwaitingInvite())->toBeFalse()
        ->and($counsellor->mayTakeOnClients())->toBeTrue()
        ->and($googleOnly->mayTakeOnClients())->toBeTrue();
});
