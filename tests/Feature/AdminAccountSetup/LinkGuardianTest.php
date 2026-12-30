<?php

use App\Actions\AccountSetup\LinkGuardianDirectlyAction;
use App\Enums\AdminAccountSetupEventActionEnum;
use App\Enums\AdministratorTypeEnum;
use App\Enums\RequestStatusEnum;
use App\Enums\RequestTypeEnum;
use App\Enums\TherapyStatusEnum;
use App\Events\GuardianAccessChangedEvent;
use App\Events\TherapyAccessChangedEvent;
use App\Http\Requests\AdminLinkGuardianRequest;
use App\Models\AdminAccountSetupEvent;
use App\Models\Administrator;
use App\Models\Counsellor;
use App\Models\Guardianship;
use App\Models\Report;
use App\Models\Request;
use App\Models\Suspension;
use App\Models\Therapy;
use App\Models\User;
use App\Notifications\AccountInviteNotification;
use App\Notifications\DobChangeRequestSupersededNotification;
use App\Notifications\GuardianAccessPausedNotification;
use App\Notifications\GuardianAccessResumedNotification;
use App\Notifications\GuardianLinkedByAdminNotification;
use App\Notifications\GuardianshipEstablishedNotification;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

// SCRUM-577 (SCRUM-573 M4): Admin > People > Guardianships, and a super administrator linking a guardian to a child
// directly -- existing or new accounts, the child's date of birth saved as verified, audited, everyone told once.

function acs4Admin(bool $super = true, array $attributes = []): User
{
    return User::factory()->adult()->has(Administrator::factory()->state(['type' => $super ? AdministratorTypeEnum::super->value : AdministratorTypeEnum::normal->value]))->create($attributes);
}

function acs4Minor(array $attributes = []): User
{
    return User::factory()->create(['dob' => now()->subYears(12)->toDateString(), ...$attributes]);
}

function acs4Adult(array $attributes = []): User
{
    return User::factory()->adult()->create($attributes);
}

function acs4Suspend(User $user): Suspension
{
    $report = new Report(['description' => 'x', 'data' => []]);
    $report->addedby()->associate(User::factory()->adult()->create());
    $report->save();

    return Suspension::query()->forceCreate(['user_id' => $user->id, 'report_id' => $report->id, 'scope' => 'account',
        'public_reason' => 'Conduct', 'starts_at' => now()->subMinute(), 'ends_at' => now()->addDay()]);
}

function acs4Dob(): string
{
    return now()->subYears(13)->subDays(40)->toDateString();
}

function acs4Payload(array|User $minor, array|User $guardian, array $overrides = []): array
{
    $party = fn (array|User $party) => $party instanceof User ? ['mode' => 'existing', 'id' => $party->id] : ['mode' => 'new', ...$party];

    return [
        'minor' => $party($minor),
        'guardian' => $party($guardian),
        'minorDob' => acs4Dob(),
        'reason' => 'Mother asked at the clinic; birth certificate seen.',
        ...$overrides,
    ];
}

function acs4NewMinor(array $overrides = []): array
{
    return ['firstName' => 'Kojo', 'lastName' => 'Asante', 'email' => 'kojo.asante@example.test', 'username' => null, ...$overrides];
}

function acs4NewGuardian(array $overrides = []): array
{
    return ['firstName' => 'Efua', 'lastName' => 'Asante', 'email' => 'efua.asante@example.test', 'username' => null,
        'dob' => now()->subYears(40)->toDateString(), 'country' => 'Ghana', ...$overrides];
}

function acs4Link($test, User $admin, array $payload)
{
    return $test->actingAs($admin)->postJson(route('admin.account_setup.guardianships.store'), $payload);
}

function acs4NothingChanged(int $guardianships = 0): void
{
    expect(Guardianship::query()->count())->toBe($guardianships)
        ->and(AdminAccountSetupEvent::query()->count())->toBe(0);
    Notification::assertNotSentTo(User::all(), GuardianshipEstablishedNotification::class);
    Notification::assertNotSentTo(User::all(), GuardianLinkedByAdminNotification::class);
    Notification::assertNotSentTo(User::all(), AccountInviteNotification::class);
}

beforeEach(function () {
    Notification::fake();
    Event::fake([GuardianAccessChangedEvent::class, TherapyAccessChangedEvent::class]);
});

// ---- who may ---------------------------------------------------------------------------------------------------------

test('only a super administrator can link a guardian; anyone else is refused before validation', function (?string $who) {
    $minor = acs4Minor();
    $guardian = acs4Adult();
    $actor = match ($who) {
        'normal admin' => acs4Admin(super: false),
        'user' => acs4Adult(),
        default => null,
    };

    $request = $actor ? $this->actingAs($actor) : $this;
    $request->postJson(route('admin.account_setup.guardianships.store'), acs4Payload($minor, $guardian))->assertStatus($actor ? 403 : 401);
    $request->postJson(route('admin.account_setup.guardianships.store'), [])->assertStatus($actor ? 403 : 401)->assertJsonMissingPath('errors');

    acs4NothingChanged();
})->with(['normal admin', 'user', 'guest' => [null]]);

test('the link route is throttled to 10 a minute', function () {
    $middleware = app('router')->getRoutes()->getByName('admin.account_setup.guardianships.store')->gatherMiddleware();

    expect($middleware)->toContain('throttle:10,1,admin.account_setup.guardianships.store');
});

// ---- the list --------------------------------------------------------------------------------------------------------

test('every administrator sees the guardianships list, 20 a page, newest first, with the child\'s age band and never a date of birth', function () {
    $guardian = acs4Adult(['firstName' => 'Listed']);
    $wards = collect(range(1, 21))->map(function (int $i) use ($guardian) {
        $ward = acs4Minor(['dob' => '2015-03-0'.(($i % 9) + 1)]);
        $this->travel(1)->minutes();

        return Guardianship::query()->create(['guardian_id' => $guardian->id, 'ward_id' => $ward->id, 'ward_was_minor_at_creation' => true]);
    });

    $page = fn (array $query = []) => $this->actingAs(acs4Admin(super: false))->get(route('administrator.guardianships', $query))->assertOk();

    $page()->assertInertia(fn ($page) => $page->component('Admin/People/Guardianships')
        ->has('guardianships.data', 20)
        ->where('guardianships.data.0.id', $wards->last()->id)
        ->where('guardianships.data.0.ward.age_band', 'minor')
        ->where('guardianships.data.0.source', 'request_or_link')
        ->missing('guardianships.data.0.ward.dob')
        ->where('guardianships.meta.last_page', 2));
    $page(['page' => 2])->assertInertia(fn ($page) => $page->has('guardianships.data', 1)->where('guardianships.data.0.id', $wards->first()->id));

    expect($page()->getContent())->not->toContain('2015-03-0');
});

test('the list is searched by the guardian or the child, filtered by the day it was made, and leaves out closed accounts', function () {
    $admin = acs4Admin(super: false);
    $byGuardian = Guardianship::query()->create(['guardian_id' => acs4Adult(['firstName' => 'Zebedee'])->id, 'ward_id' => acs4Minor()->id]);
    $byWard = Guardianship::query()->create(['guardian_id' => acs4Adult()->id, 'ward_id' => acs4Minor(['username' => 'zebedee_kid'])->id]);
    $closedWard = acs4Minor(['firstName' => 'Zebedee']);
    Guardianship::query()->create(['guardian_id' => acs4Adult()->id, 'ward_id' => $closedWard->id]);
    $closedWard->delete();
    $old = Guardianship::query()->create(['guardian_id' => acs4Adult()->id, 'ward_id' => acs4Minor()->id]);
    $old->forceFill(['created_at' => '2025-01-10 12:00:00'])->save();

    $ids = fn (array $query) => collect($this->actingAs($admin)->get(route('administrator.guardianships', $query))->viewData('page')['props']['guardianships']['data'])->pluck('id')->sort()->values()->all();

    expect($ids(['search' => 'zebedee']))->toBe(collect([$byGuardian->id, $byWard->id])->sort()->values()->all())
        ->and($ids(['from' => '2025-01-01', 'to' => '2025-01-31']))->toBe([$old->id])
        ->and($ids(['from' => now()->toDateString()]))->toBe(collect([$byGuardian->id, $byWard->id])->sort()->values()->all());
});

test('a non-admin is sent home from the list', function () {
    $this->actingAs(acs4Adult())->get(route('administrator.guardianships'))->assertRedirect(route('home'));
});

// ---- linking ---------------------------------------------------------------------------------------------------------

test('existing child and guardian: linked, the date of birth saved as verified, logged with the old and new date, both told', function () {
    $admin = acs4Admin();
    $minor = acs4Minor(['dob' => now()->subYears(10)->toDateString()]);
    $oldDob = $minor->dob->toDateString();
    $guardian = acs4Adult();

    $response = acs4Link($this, $admin, acs4Payload($minor, $guardian))->assertOk();

    $guardianship = Guardianship::query()->sole();
    expect($guardianship->only(['guardian_id', 'ward_id', 'ward_was_minor_at_creation']))->toBe(['guardian_id' => $guardian->id, 'ward_id' => $minor->id, 'ward_was_minor_at_creation' => true])
        ->and($response->json('guardianship.id'))->toBe($guardianship->id)
        ->and($response->json('guardianship.source'))->toBe('administration')
        ->and($response->getContent())->not->toContain(acs4Dob());

    $minor->refresh();
    expect($minor->dob->toDateString())->toBe(acs4Dob())->and($minor->dob_verified_at)->not->toBeNull();

    $event = AdminAccountSetupEvent::query()->sole();
    expect($event->action)->toBe(AdminAccountSetupEventActionEnum::guardianLinked)
        ->and($event->admin_user_id)->toBe($admin->id)
        ->and($event->subject_user_id)->toBe($minor->id)
        ->and($event->related_user_id)->toBe($guardian->id)
        ->and($event->guardianship_id)->toBe($guardianship->id)
        ->and($event->reason)->toBe('Mother asked at the clinic; birth certificate seen.')
        ->and($event->old_dob->toDateString())->toBe($oldDob)
        ->and($event->new_dob->toDateString())->toBe(acs4Dob());

    Notification::assertSentToTimes($minor, GuardianshipEstablishedNotification::class, 1);
    Notification::assertSentTo($minor, GuardianshipEstablishedNotification::class, fn ($n) => ($n->toArray($minor)['byAdministration'] ?? false) === true);
    Notification::assertSentToTimes($guardian, GuardianLinkedByAdminNotification::class, 1);
    Notification::assertSentTo($guardian, GuardianLinkedByAdminNotification::class, fn ($n) => $n->toArray($guardian)['kind'] === GuardianLinkedByAdminNotification::YOU);
    Notification::assertNotSentTo([$minor, $guardian], AccountInviteNotification::class);
});

test('a child with no date of birth on their account needs the administrator\'s confirmation that they are under 18', function () {
    $admin = acs4Admin();
    $minor = acs4Minor(['dob' => null]);

    acs4Link($this, $admin, acs4Payload($minor, acs4Adult()))->assertUnprocessable()->assertJsonValidationErrors(['confirmNoDobIsMinor' => LinkGuardianDirectlyAction::CONFIRM_NO_DOB]);
    acs4Link($this, $admin, acs4Payload($minor, acs4Adult(), ['confirmNoDobIsMinor' => false]))->assertUnprocessable();
    acs4NothingChanged();
    expect($minor->fresh()->dob)->toBeNull();

    acs4Link($this, $admin, acs4Payload($minor, acs4Adult(), ['confirmNoDobIsMinor' => true]))->assertOk();

    $event = AdminAccountSetupEvent::query()->sole();
    expect($minor->fresh()->dob->toDateString())->toBe(acs4Dob())
        ->and($event->old_dob)->toBeNull()
        ->and($event->reason)->toBe(LinkGuardianDirectlyAction::NOTE_NO_DOB.'Mother asked at the clinic; birth certificate seen.');
});

test('replacing a date of birth that was already verified needs the administrator\'s confirmation; the same date does not', function () {
    $admin = acs4Admin();
    $verified = now()->subYears(11)->toDateString();
    $minor = acs4Minor(['dob' => $verified, 'dob_verified_at' => now()->subMonth()]);

    acs4Link($this, $admin, acs4Payload($minor, acs4Adult()))->assertUnprocessable()->assertJsonValidationErrors(['replaceVerifiedDob' => LinkGuardianDirectlyAction::CONFIRM_REPLACE_VERIFIED]);
    acs4NothingChanged();
    expect($minor->fresh()->dob->toDateString())->toBe($verified);

    acs4Link($this, $admin, acs4Payload($minor, acs4Adult(), ['replaceVerifiedDob' => true]))->assertOk();
    $event = AdminAccountSetupEvent::query()->sole();
    expect($event->reason)->toStartWith(LinkGuardianDirectlyAction::NOTE_REPLACED_VERIFIED)
        ->and($event->old_dob->toDateString())->toBe($verified)
        ->and($minor->fresh()->dob->toDateString())->toBe(acs4Dob());

    // Now verified at acs4Dob(): the same date again needs no confirmation.
    acs4Link($this, $admin, acs4Payload($minor, acs4Adult()))->assertOk();
    expect(AdminAccountSetupEvent::query()->latest('id')->first()->reason)->toBe('Mother asked at the clinic; birth certificate seen.');
});

test('a new child: created with no password and an unconfirmed email, the date of birth verified, one invite to them only', function () {
    $guardian = acs4Adult();

    acs4Link($this, acs4Admin(), acs4Payload(acs4NewMinor(), $guardian))->assertOk();

    $minor = User::query()->where('email', 'kojo.asante@example.test')->sole();
    expect($minor->password)->toBeNull()
        ->and($minor->email_verified_at)->toBeNull()
        ->and($minor->dob->toDateString())->toBe(acs4Dob())
        ->and($minor->dob_verified_at)->not->toBeNull()
        ->and($minor->username)->toStartWith('kojo_asante_')
        ->and($minor->isGuardianOf($guardian))->toBeFalse()
        ->and($guardian->isGuardianOf($minor))->toBeTrue()
        ->and(AdminAccountSetupEvent::query()->sole()->old_dob)->toBeNull();

    Notification::assertSentToTimes($minor, AccountInviteNotification::class, 1);
    Notification::assertNotSentTo($guardian, AccountInviteNotification::class);
});

test('a new guardian, still waiting for their invite, can be linked: one invite to them only', function () {
    $minor = acs4Minor();

    acs4Link($this, acs4Admin(), acs4Payload($minor, acs4NewGuardian()))->assertOk();

    $guardian = User::query()->where('email', 'efua.asante@example.test')->sole();
    expect($guardian->awaitingInvite())->toBeTrue()
        ->and($guardian->dob_verified_at)->toBeNull()
        ->and($guardian->country)->toBe('Ghana')
        ->and($guardian->isGuardianOf($minor))->toBeTrue();

    Notification::assertSentToTimes($guardian, AccountInviteNotification::class, 1);
    Notification::assertNotSentTo($minor, AccountInviteNotification::class);
    Notification::assertSentToTimes($guardian, GuardianLinkedByAdminNotification::class, 1);
});

test('an existing guardian whose email is unconfirmed can be linked (the admin path only)', function () {
    $guardian = acs4Adult(['email_verified_at' => null]);

    acs4Link($this, acs4Admin(), acs4Payload(acs4Minor(), $guardian))->assertOk();

    expect(Guardianship::query()->where('guardian_id', $guardian->id)->exists())->toBeTrue();
});

test('both new: two accounts, one invite each', function () {
    acs4Link($this, acs4Admin(), acs4Payload(acs4NewMinor(), acs4NewGuardian()))->assertOk();

    $minor = User::query()->where('email', 'kojo.asante@example.test')->sole();
    $guardian = User::query()->where('email', 'efua.asante@example.test')->sole();

    expect($guardian->isGuardianOf($minor))->toBeTrue();
    Notification::assertSentToTimes($minor, AccountInviteNotification::class, 1);
    Notification::assertSentToTimes($guardian, AccountInviteNotification::class, 1);
});

test('the form\'s own checks', function (Closure $payload, string $field, ?string $message = null) {
    $response = acs4Link($this, acs4Admin(), $payload())->assertUnprocessable()->assertJsonValidationErrors($field);

    if ($message) {
        expect($response->json('errors')[$field][0])->toBe($message);
    }

    expect(User::query()->whereIn('email', ['kojo.asante@example.test', 'efua.asante@example.test'])->exists())->toBeFalse();
    acs4NothingChanged();
})->with([
    'an adult date of birth for the child' => [fn () => acs4Payload(acs4Minor(), acs4Adult(), ['minorDob' => now()->subYears(18)->toDateString()]), 'minorDob', AdminLinkGuardianRequest::MINOR_NOT_UNDER_18],
    'a date of birth in the future' => [fn () => acs4Payload(acs4Minor(), acs4Adult(), ['minorDob' => now()->addDay()->toDateString()]), 'minorDob'],
    'no date of birth' => [fn () => acs4Payload(acs4Minor(), acs4Adult(), ['minorDob' => null]), 'minorDob'],
    'no reason' => [fn () => acs4Payload(acs4Minor(), acs4Adult(), ['reason' => '   ']), 'reason'],
    'a reason too long' => [fn () => acs4Payload(acs4Minor(), acs4Adult(), ['reason' => str_repeat('x', AdminLinkGuardianRequest::REASON_MAX + 1)]), 'reason'],
    'no child chosen' => [fn () => acs4Payload(acs4Minor(), acs4Adult(), ['minor' => ['mode' => 'existing']]), 'minor.id'],
    'an unknown mode' => [fn () => acs4Payload(acs4Minor(), acs4Adult(), ['guardian' => ['mode' => 'both']]), 'guardian.mode'],
    'a new guardian under 18' => [fn () => acs4Payload(acs4Minor(), acs4NewGuardian(['dob' => now()->subYears(17)->toDateString()])), 'guardian.dob', AdminLinkGuardianRequest::GUARDIAN_NOT_ADULT],
    'a new child without an email' => [fn () => acs4Payload(acs4NewMinor(['email' => '']), acs4Adult()), 'minor.email'],
    'a taken username' => [fn () => acs4Payload(acs4Minor(), acs4NewGuardian(['username' => acs4Adult()->username])), 'guardian.username'],
    'a taken email' => [fn () => acs4Payload(acs4NewMinor(['email' => acs4Adult()->email]), acs4Adult()), 'minor.email'],
    'the same username for both new people' => [fn () => acs4Payload(acs4NewMinor(['username' => 'Shared_Name']), acs4NewGuardian(['username' => 'shared_name'])), 'minor.username', AdminLinkGuardianRequest::SAME_USERNAME],
    'the same email for both new people' => [fn () => acs4Payload(acs4NewMinor(['email' => 'Same@example.test']), acs4NewGuardian(['email' => 'same@example.test'])), 'minor.email', AdminLinkGuardianRequest::SAME_EMAIL],
]);

test('refused, whatever id is posted, with nothing changed', function (Closure $parties, string $message) {
    $admin = acs4Admin();
    [$minor, $guardian] = $parties($admin);
    $dobBefore = $minor instanceof User ? $minor->fresh()?->dob : null;

    acs4Link($this, $admin, acs4Payload($minor, $guardian))->assertUnprocessable()->assertJsonPath('message', $message);

    acs4NothingChanged();
    if ($minor instanceof User && ($fresh = User::withTrashed()->find($minor->id))) {
        expect($fresh->dob?->toDateString())->toBe($dobBefore?->toDateString())->and($fresh->dob_verified_at)->toBeNull();
    }
})->with([
    'the guardian is the administrator' => [fn (User $admin) => [acs4Minor(), $admin], LinkGuardianDirectlyAction::SELF],
    'the guardian is an administrator' => [fn () => [acs4Minor(), acs4Admin(super: false)], LinkGuardianDirectlyAction::GUARDIAN_ADMIN],
    'the guardian is under 18' => [fn () => [acs4Minor(), acs4Minor()], LinkGuardianDirectlyAction::GUARDIAN_NOT_ADULT],
    'the guardian has no date of birth' => [fn () => [acs4Minor(), User::factory()->create()], LinkGuardianDirectlyAction::GUARDIAN_NOT_ADULT],
    'the guardian is suspended' => [fn () => [acs4Minor(), tap(acs4Adult(), fn (User $user) => acs4Suspend($user))], LinkGuardianDirectlyAction::GUARDIAN_SUSPENDED],
    'the guardian\'s account is closed' => [fn () => [acs4Minor(), tap(acs4Adult(), fn (User $user) => $user->delete())], LinkGuardianDirectlyAction::NOT_FOUND],
    'the guardian does not exist' => [fn () => [acs4Minor(), (new User)->forceFill(['id' => 999999])], LinkGuardianDirectlyAction::NOT_FOUND],
    'the child is the administrator' => [fn (User $admin) => [$admin, acs4Adult()], LinkGuardianDirectlyAction::SELF],
    'the child is an administrator' => [fn () => [tap(acs4Admin(super: false), fn (User $user) => $user->update(['dob' => now()->subYears(12)])), acs4Adult()], LinkGuardianDirectlyAction::WARD_ADMIN],
    'the child is an adult' => [fn () => [acs4Adult(), acs4Adult()], LinkGuardianDirectlyAction::WARD_ADULT],
    'the child is suspended' => [fn () => [tap(acs4Minor(), fn (User $user) => acs4Suspend($user)), acs4Adult()], LinkGuardianDirectlyAction::WARD_SUSPENDED],
    'the child\'s account is closed' => [fn () => [tap(acs4Minor(), fn (User $user) => $user->delete()), acs4Adult()], LinkGuardianDirectlyAction::NOT_FOUND],
    'guardian and child are one person' => [fn () => [$same = acs4Minor(['dob' => now()->subYears(17)]), $same], LinkGuardianDirectlyAction::GUARDIAN_NOT_ADULT],
]);

test('the same person posted as both an adult guardian and the child is refused', function () {
    $adult = acs4Adult();

    // The guardian checks pass (an adult), then the child is the same account.
    acs4Link($this, acs4Admin(), acs4Payload($adult, $adult))->assertUnprocessable()->assertJsonPath('message', LinkGuardianDirectlyAction::SAME_PERSON);
    acs4NothingChanged();
});

test('an existing guardian of the child is refused as a duplicate, and the date of birth is left as it was', function () {
    $minor = acs4Minor(['dob' => now()->subYears(10)->toDateString()]);
    $guardian = acs4Adult();
    Guardianship::query()->create(['guardian_id' => $guardian->id, 'ward_id' => $minor->id, 'ward_was_minor_at_creation' => true]);

    acs4Link($this, acs4Admin(), acs4Payload($minor, $guardian))->assertUnprocessable()->assertJsonPath('message', LinkGuardianDirectlyAction::DUPLICATE);

    acs4NothingChanged(guardianships: 1);
    expect($minor->fresh()->dob->toDateString())->toBe(now()->subYears(10)->toDateString())->and($minor->fresh()->dob_verified_at)->toBeNull();
});

test('a refusal after a new account was made rolls it back: no account, no invite', function () {
    $suspendedMinor = tap(acs4Minor(), fn (User $user) => acs4Suspend($user));

    acs4Link($this, acs4Admin(), acs4Payload($suspendedMinor, acs4NewGuardian()))->assertUnprocessable()->assertJsonPath('message', LinkGuardianDirectlyAction::WARD_SUSPENDED);

    expect(User::withTrashed()->where('email', 'efua.asante@example.test')->exists())->toBeFalse();
    acs4NothingChanged();
});

// ---- who is told -----------------------------------------------------------------------------------------------------

test('the child\'s other active guardians are told too -- never the reason; a suspended one is not', function () {
    $minor = acs4Minor();
    $existing = acs4Adult();
    $suspended = acs4Adult();
    Guardianship::query()->create(['guardian_id' => $existing->id, 'ward_id' => $minor->id, 'ward_was_minor_at_creation' => true]);
    Guardianship::query()->create(['guardian_id' => $suspended->id, 'ward_id' => $minor->id, 'ward_was_minor_at_creation' => true]);
    acs4Suspend($suspended);
    $guardian = acs4Adult(['firstName' => 'Newly', 'lastName' => 'Linked']);

    acs4Link($this, acs4Admin(), acs4Payload($minor, $guardian))->assertOk();

    Notification::assertSentToTimes($existing, GuardianLinkedByAdminNotification::class, 1);
    Notification::assertSentTo($existing, GuardianLinkedByAdminNotification::class, function ($notification) use ($existing) {
        $data = $notification->toArray($existing);
        $text = json_encode($data).' '.implode(' ', $notification->toMail($existing)->introLines);

        return $data['kind'] === GuardianLinkedByAdminNotification::ANOTHER
            && str_contains($text, 'Newly Linked')
            && ! str_contains($text, 'birth certificate');
    });
    Notification::assertNotSentTo($suspended, GuardianLinkedByAdminNotification::class);
    Notification::assertSentToTimes($guardian, GuardianLinkedByAdminNotification::class, 1);
    Notification::assertSentTo($guardian, GuardianLinkedByAdminNotification::class, fn ($n) => ! str_contains(json_encode($n->toArray($guardian)), 'birth certificate'));
});

test('a child paused for having no guardian is resumed: told once, never paused', function () {
    $minor = acs4Minor();
    $counsellor = Counsellor::factory()->create(['user_id' => acs4Adult()->id]);
    Therapy::factory()->create([
        'addedby_type' => User::class, 'addedby_id' => $minor->id, 'counsellor_id' => $counsellor->id,
        'status' => TherapyStatusEnum::in_session->value, 'anonymous' => false, 'public' => true, 'client_was_minor_at_creation' => true,
    ]);
    expect($minor->fresh()->isPausedForMissingGuardian())->toBeTrue();

    acs4Link($this, acs4Admin(), acs4Payload($minor, acs4Adult()))->assertOk();

    expect($minor->fresh()->isPausedForMissingGuardian())->toBeFalse();
    Notification::assertSentToTimes($minor, GuardianAccessResumedNotification::class, 1);
    Notification::assertNotSentTo($minor, GuardianAccessPausedNotification::class);
});

test('a pending date of birth change or age verification for the child is closed as superseded, with accurate wording', function () {
    $minor = acs4Minor();
    $parent = acs4Adult();
    $pending = fn (string $type, User $from) => Request::factory()->create([
        'from_type' => User::class, 'from_id' => $from->id, 'to_type' => User::class, 'to_id' => $type === RequestTypeEnum::dobChange->value ? $minor->id : null,
        'for_type' => User::class, 'for_id' => $minor->id,
        'type' => $type, 'status' => RequestStatusEnum::pending->value, 'data' => ['newDob' => now()->subYears(9)->toDateString()],
    ]);
    $dobChange = $pending(RequestTypeEnum::dobChange->value, $parent);
    $ageVerification = $pending(RequestTypeEnum::ageVerification->value, $minor);

    acs4Link($this, acs4Admin(), acs4Payload($minor, acs4Adult()))->assertOk();

    expect($dobChange->fresh()->status)->toBe(RequestStatusEnum::superseded->value)
        ->and($ageVerification->fresh()->status)->toBe(RequestStatusEnum::superseded->value);
    foreach ([$parent, $minor] as $told) {
        Notification::assertSentTo($told, DobChangeRequestSupersededNotification::class, function ($notification) use ($told) {
            $mail = implode(' ', $notification->toMail($told)->introLines);

            return ($notification->toArray($told)['byAdministration'] ?? false) === true
                && str_contains($mail, 'administration has confirmed')
                && ! str_contains($mail, 'age verification');
        });
    }
});

test('a username taken between the form\'s check and the insert is that person\'s field error, and nothing is kept', function () {
    $values = [
        'minor' => ['mode' => 'new', ...acs4NewMinor(['username' => 'twin_name'])],
        'guardian' => ['mode' => 'new', ...acs4NewGuardian(['username' => 'twin_name'])],
        'minorDob' => acs4Dob(),
        'reason' => 'A reason.',
    ];

    try {
        LinkGuardianDirectlyAction::new()->execute(acs4Admin(), $values);
        $this->fail('Expected a validation error.');
    } catch (ValidationException $e) {
        expect(array_keys($e->errors()))->toBe(['minor.username']);
    }

    expect(User::withTrashed()->where('username', 'twin_name')->exists())->toBeFalse();
    acs4NothingChanged();
});

// ---- the picker ------------------------------------------------------------------------------------------------------

test('the people picker says whether a person is still waiting for their invite, and whether their date of birth was verified', function () {
    $waiting = acs4Adult(['firstName' => 'Pendrel', 'email_verified_at' => null, 'password' => null]);
    $set = acs4Adult(['firstName' => 'Pendrel', 'dob_verified_at' => now()]);

    $data = collect($this->actingAs(acs4Admin())->getJson(route('admin.account_setup.people', ['search' => 'Pendrel', 'role' => 'guardian_candidate']))->assertOk()->json('data'))->keyBy('id');

    expect($data[$waiting->id]['invite_pending'])->toBeTrue()->and($data[$set->id]['invite_pending'])->toBeFalse()
        ->and($data[$waiting->id]['dob_verified'])->toBeFalse()->and($data[$set->id]['dob_verified'])->toBeTrue();
});
