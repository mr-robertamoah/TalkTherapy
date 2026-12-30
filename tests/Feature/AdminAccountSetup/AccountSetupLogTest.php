<?php

use App\Actions\CounsellorVerification\RecordCounsellorVerificationEventAction;
use App\Enums\AdminAccountSetupEventActionEnum as SetupEvent;
use App\Enums\AdministratorTypeEnum;
use App\Enums\CounsellorVerificationEventEnum;
use App\Events\GuardianAccessChangedEvent;
use App\Events\TherapyAccessChangedEvent;
use App\Http\Controllers\AdminAccountSetupLogController;
use App\Http\Middleware\EnsureUserIsAdmin;
use App\Models\AdminAccountSetupEvent;
use App\Models\Administrator;
use App\Models\Counsellor;
use App\Models\Profession;
use App\Models\Report;
use App\Models\Suspension;
use App\Models\User;
use App\Notifications\AccountSetupAdminNotification;
use App\Notifications\CounsellorRevocationLiftedAdminNotification;
use App\Support\AdminNavigation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

// SCRUM-578 (SCRUM-573 M5): the account-setup log page (super administrators only; the admin list standard -- 20 a page,
// the action, day and search filters; never an IP, user agent or email address), and the other super administrators
// told when one verifies a counsellor or links a guardian. Helpers are file-local and acs5-prefixed (--parallel).

const ACS5_REASON = 'Vouched for by the team; seen in person.';

function acs5Admin(bool $super = true, array $attributes = []): User
{
    return User::factory()->adult()->has(Administrator::factory()->state(['type' => $super ? AdministratorTypeEnum::super->value : AdministratorTypeEnum::normal->value]))->create($attributes);
}

function acs5Row(User $admin, SetupEvent $action, User $subject, array $extra = []): AdminAccountSetupEvent
{
    return AdminAccountSetupEvent::query()->create([
        'admin_user_id' => $admin->id, 'action' => $action, 'subject_user_id' => $subject->id,
        'ip' => '203.0.113.77', 'user_agent' => 'Acs5Agent/1.0', ...$extra,
    ]);
}

function acs5List($test, User $viewer, array $query = []): array
{
    return $test->actingAs($viewer)->get(route('administrator.account_setup_log', $query))->assertOk()->viewData('page')['props']['events'];
}

function acs5Ids(array $list): array
{
    return array_column($list['data'], 'id');
}

function acs5Revoked(User $revoker): Counsellor
{
    $counsellor = Counsellor::factory()->state(['verification_revoked_at' => now()->subDay()])->create(['user_id' => User::factory()->adult()->create()->id]);
    RecordCounsellorVerificationEventAction::new()->execute($counsellor, CounsellorVerificationEventEnum::revoked, $revoker, reason: 'Licence reported as not theirs.', expiresAt: $counsellor->verification_expires_at);

    return $counsellor;
}

function acs5Suspend(User $user): Suspension
{
    $report = new Report(['description' => 'x', 'data' => []]);
    $report->addedby()->associate(User::factory()->adult()->create());
    $report->save();

    return Suspension::query()->forceCreate(['user_id' => $user->id, 'report_id' => $report->id, 'scope' => 'account',
        'public_reason' => 'Conduct', 'starts_at' => now()->subMinute(), 'ends_at' => now()->addDay()]);
}

// What a super administrator's notification shows anywhere: its saved data, the email and the notification center.
function acs5Text(AccountSetupAdminNotification $notification, User $notifiable): string
{
    $mail = $notification->toMail($notifiable);
    $entry = AccountSetupAdminNotification::present($notification->toArray($notifiable));

    return json_encode($notification->toArray($notifiable)).' '.$mail->subject.' '.implode(' ', $mail->introLines).' '.implode(' ', $mail->outroLines)
        .' '.$entry->title.' '.$entry->message;
}

beforeEach(function () {
    Event::fake([GuardianAccessChangedEvent::class, TherapyAccessChangedEvent::class]);
});

// ---- the page ------------------------------------------------------------------------------------------------------

test('only a super administrator opens the log: another administrator gets a 403, anyone else is sent home', function () {
    acs5Row(acs5Admin(), SetupEvent::userCreated, User::factory()->adult()->create());

    $this->actingAs(acs5Admin(super: false))->get(route('administrator.account_setup_log'))->assertForbidden();
    $this->actingAs(User::factory()->adult()->create())->get(route('administrator.account_setup_log'))
        ->assertRedirect(route('home'))
        ->assertSessionHas('message', EnsureUserIsAdmin::MESSAGE);

    auth()->logout();
    $this->get(route('administrator.account_setup_log'))->assertRedirect(route('login'));

    $this->actingAs(acs5Admin())->get(route('administrator.account_setup_log'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('Admin/AccountSetupLog')->has('events.data', 1));
});

test('the sidebar shows the log to super administrators only, in People', function () {
    $people = fn (User $user) => array_column(collect(AdminNavigation::for($user))->firstWhere('key', 'people')['items'], 'key');

    expect($people(acs5Admin()))->toContain('account-setup-log')
        ->and($people(acs5Admin(super: false)))->not->toContain('account-setup-log');
});

test('20 a page, newest first, with numbered pages', function () {
    $admin = acs5Admin();
    $subject = User::factory()->adult()->create();
    $rows = collect(range(1, 25))->map(fn ($i) => acs5Row($admin, SetupEvent::inviteResent, $subject, ['created_at' => now()->subMinutes(100 - $i)]));

    $first = acs5List($this, $admin);
    $second = acs5List($this, $admin, ['page' => 2]);

    expect($first['data'])->toHaveCount(20)
        ->and($first['meta']['total'])->toBe(25)
        ->and($first['meta']['last_page'])->toBe(2)
        ->and(acs5Ids($first)[0])->toBe($rows->last()->id)
        ->and($second['data'])->toHaveCount(5)
        ->and(acs5Ids($second)[4])->toBe($rows->first()->id);
});

test('filtered by action, by day, and searched over the administrator, the person and the related person', function () {
    $viewer = acs5Admin();
    $actor = acs5Admin(attributes: ['firstName' => 'Akosua', 'lastName' => 'Adminly']);
    $guardian = User::factory()->adult()->create(['firstName' => 'Gifty', 'lastName' => 'Guardianly']);
    $child = User::factory()->create(['firstName' => 'Kwame', 'lastName' => 'Wardson', 'username' => 'kwame_wardson', 'dob' => now()->subYears(12)]);
    $adult = User::factory()->adult()->create(['firstName' => 'Esi', 'lastName' => 'Plain']);

    $created = acs5Row($viewer, SetupEvent::userCreated, $adult, ['created_at' => '2026-11-02 10:00:00']);
    $linked = acs5Row($actor, SetupEvent::guardianLinked, $child, ['related_user_id' => $guardian->id, 'created_at' => '2026-11-05 10:00:00']);

    $ids = fn (array $query) => acs5Ids(acs5List($this, $viewer, $query));

    expect($ids([]))->toBe([$linked->id, $created->id])
        ->and($ids(['action' => SetupEvent::guardianLinked->value]))->toBe([$linked->id])
        ->and($ids(['action' => SetupEvent::userCreated->value]))->toBe([$created->id])
        // An action that isn't one is ignored (the whole list).
        ->and($ids(['action' => 'nonsense']))->toBe([$linked->id, $created->id])
        ->and($ids(['from' => '2026-11-04', 'to' => '2026-11-05']))->toBe([$linked->id])
        ->and($ids(['to' => '2026-11-03']))->toBe([$created->id])
        ->and($ids(['search' => 'Adminly']))->toBe([$linked->id])
        ->and($ids(['search' => 'kwame_ward']))->toBe([$linked->id])
        ->and($ids(['search' => 'Guardianly']))->toBe([$linked->id])
        ->and($ids(['search' => 'Plain']))->toBe([$created->id])
        ->and($ids(['search' => 'Nobody']))->toBe([])
        ->and($ids(['search' => 'Plain', 'action' => SetupEvent::guardianLinked->value]))->toBe([]);

    $list = acs5List($this, $viewer, ['action' => SetupEvent::guardianLinked->value, 'search' => 'Gifty']);
    expect((array) $list['filters'])->toBe(['search' => 'Gifty', 'action' => SetupEvent::guardianLinked->value])
        ->and(collect(((array) $list['options'])['action'])->pluck('value')->all())->toBe(SetupEvent::values());
});

test('a row shows who did what to whom and why -- the date of birth change only for a guardian linked -- never an IP, user agent or email', function () {
    $viewer = acs5Admin();
    $guardian = User::factory()->adult()->create(['email' => 'acs5.guardian@example.test']);
    $child = User::factory()->create(['dob' => now()->subYears(12), 'email' => 'acs5.child@example.test']);
    $counsellor = User::factory()->adult()->create(['email' => 'acs5.counsellor@example.test']);

    acs5Row($viewer, SetupEvent::counsellorVerified, $counsellor, ['reason' => ACS5_REASON, 'new_dob' => '1990-01-01', 'created_at' => now()->subHour()]);
    acs5Row($viewer, SetupEvent::guardianLinked, $child, ['related_user_id' => $guardian->id, 'reason' => 'Birth certificate seen.', 'old_dob' => '2014-03-01', 'new_dob' => '2014-04-01']);

    $list = acs5List($this, $viewer);
    [$linked, $verified] = $list['data'];

    expect($linked['action'])->toBe('guardian_linked')
        ->and($linked['actionLabel'])->toBe(SetupEvent::guardianLinked->label())
        ->and($linked['tone'])->toBe(SetupEvent::guardianLinked->tone())
        ->and($linked['admin'])->toBe(['name' => $viewer->name, 'username' => $viewer->username])
        ->and($linked['subject'])->toBe(['name' => $child->name, 'username' => $child->username])
        ->and($linked['related'])->toBe(['name' => $guardian->name, 'username' => $guardian->username])
        ->and($linked['relatedLabel'])->toBe('Guardian')
        ->and($linked['reason'])->toBe('Birth certificate seen.')
        ->and($linked['dob'])->toBe(['old' => '2014-03-01', 'new' => '2014-04-01'])
        ->and($verified['dob'])->toBeNull()
        ->and($verified['related'])->toBeNull()
        ->and($verified['reason'])->toBe(ACS5_REASON);

    $props = json_encode($this->actingAs($viewer)->get(route('administrator.account_setup_log'))->viewData('page')['props']['events']);
    expect($props)->not->toContain('203.0.113.77')->not->toContain('Acs5Agent')->not->toContain('@example.test')
        ->not->toContain('"ip"')->not->toContain('user_agent')->not->toContain('email');
});

test('a closed (soft-deleted) account found by the search shows as "a deleted account", with no username', function () {
    $viewer = acs5Admin();
    $closed = User::factory()->adult()->create(['firstName' => 'Closedia', 'lastName' => 'Gone', 'username' => 'closedia_gone']);
    $row = acs5Row($viewer, SetupEvent::userCreated, $closed);
    $closed->delete();

    $list = acs5List($this, $viewer, ['search' => 'Closedia']);

    expect(acs5Ids($list))->toBe([$row->id])
        ->and($list['data'][0]['subject'])->toBe(['name' => AdminAccountSetupLogController::DELETED, 'username' => null])
        ->and(json_encode($list['data']))->not->toContain('closedia_gone');
});

test('the people on a page are loaded for the whole page, not per row', function () {
    $viewer = acs5Admin();
    $make = fn () => acs5Row(acs5Admin(), SetupEvent::guardianLinked, User::factory()->create(['dob' => now()->subYears(12)]), ['related_user_id' => User::factory()->adult()->create()->id]);
    $queries = function () use ($viewer) {
        acs5List($this, $viewer);
        DB::flushQueryLog();
        DB::enableQueryLog();
        acs5List($this, $viewer);

        return count(DB::getQueryLog());
    };

    $make();
    $few = $queries();
    foreach (range(1, 5) as $i) {
        $make();
    }
    expect($queries())->toBe($few);
});

// ---- the other super administrators told ---------------------------------------------------------------------------

test('"Verify now": the other super administrators are told, never the one who did it nor an ordinary administrator', function () {
    $actor = acs5Admin();
    $other = acs5Admin(attributes: ['email_verified_at' => now()]);
    $normal = acs5Admin(super: false);
    $counsellor = Counsellor::factory()->lapsed()->create(['user_id' => User::factory()->adult()->create()->id]);
    Notification::fake();

    $this->actingAs($actor)
        ->postJson(route('admin.account_setup.counsellors.verify', ['counsellorId' => $counsellor->id]), ['reason' => ACS5_REASON])
        ->assertOk();

    Notification::assertSentToTimes($other, AccountSetupAdminNotification::class, 1);
    Notification::assertNotSentTo([$actor, $normal, $counsellor->user], AccountSetupAdminNotification::class);
    Notification::assertSentTo($other, AccountSetupAdminNotification::class, function (AccountSetupAdminNotification $n, array $channels) use ($other, $actor, $counsellor) {
        $text = acs5Text($n, $other);

        return $channels === ['database', 'mail']
            && str_contains($text, "{$actor->name} verified {$counsellor->user->name} as a counsellor.")
            && ! str_contains($text, 'Vouched')
            // The email links to the log itself (no username in its URL); in-app it is searched for the person.
            && $n->toMail($other)->actionUrl === route('administrator.account_setup_log')
            && AccountSetupAdminNotification::present($n->toArray($other))->url === route('administrator.account_setup_log', ['search' => $counsellor->user->username]);
    });
});

test('"Add counsellor": the other super administrators are told once, that the person was made a verified counsellor', function () {
    $actor = acs5Admin();
    $other = acs5Admin();
    $person = User::factory()->adult()->create(['email' => 'acs5.person@example.test']);
    $profession = Profession::query()->create(['name' => 'Counselling Psychologist '.uniqid()]);
    Notification::fake();

    $this->actingAs($actor)->postJson(route('admin.account_setup.counsellors.store'), [
        'mode' => 'existing', 'userId' => $person->id, 'professionId' => $profession->id, 'phone' => null, 'reason' => ACS5_REASON,
    ])->assertOk();

    Notification::assertSentToTimes($other, AccountSetupAdminNotification::class, 1);
    Notification::assertNotSentTo($actor, AccountSetupAdminNotification::class);
    Notification::assertSentTo($other, AccountSetupAdminNotification::class, fn ($n) => str_contains(acs5Text($n, $other), "{$actor->name} made {$person->name} a counsellor and verified them.")
        && ! str_contains(acs5Text($n, $other), 'acs5.person@example.test'));
});

test('a lifted revocation: a super administrator who revoked it gets only their own notice; the other super administrators this one', function () {
    $actor = acs5Admin();
    $revoker = acs5Admin();
    $other = acs5Admin();
    $counsellor = acs5Revoked($revoker);
    Notification::fake();

    $this->actingAs($actor)
        ->postJson(route('admin.account_setup.counsellors.verify', ['counsellorId' => $counsellor->id]), ['reason' => ACS5_REASON, 'liftRevocation' => true])
        ->assertOk();

    Notification::assertSentToTimes($revoker, CounsellorRevocationLiftedAdminNotification::class, 1);
    Notification::assertNotSentTo([$revoker, $actor], AccountSetupAdminNotification::class);
    Notification::assertSentTo($other, AccountSetupAdminNotification::class, fn ($n) => str_contains(acs5Text($n, $other), 'lifted the revocation')
        && ! str_contains(acs5Text($n, $other), $revoker->name));
});

test('"Link guardian": the other super administrators are told who linked whom -- never a date of birth, an email or the reason', function () {
    $actor = acs5Admin();
    $other = acs5Admin(attributes: ['email_verified_at' => now()]);
    $normal = acs5Admin(super: false);
    $suspended = acs5Admin();
    acs5Suspend($suspended);
    $guardian = User::factory()->adult()->create(['email' => 'acs5.guardian@example.test']);
    $dob = now()->subYears(13)->subDays(40)->toDateString();
    Notification::fake();

    $this->actingAs($actor)->postJson(route('admin.account_setup.guardianships.store'), [
        'minor' => ['mode' => 'new', 'firstName' => 'Kojo', 'lastName' => 'Asante', 'email' => 'acs5.kojo@example.test', 'username' => null],
        'guardian' => ['mode' => 'existing', 'id' => $guardian->id],
        'minorDob' => $dob,
        'reason' => ACS5_REASON,
    ])->assertOk();

    Notification::assertSentToTimes($other, AccountSetupAdminNotification::class, 1);
    Notification::assertNotSentTo([$actor, $normal, $suspended, $guardian], AccountSetupAdminNotification::class);
    Notification::assertSentTo($other, AccountSetupAdminNotification::class, function ($n) use ($other, $actor, $guardian, $dob) {
        $text = acs5Text($n, $other);
        $mail = $n->toMail($other);
        $mailText = $mail->subject.' '.implode(' ', $mail->introLines).' '.implode(' ', $mail->outroLines).' '.$mail->actionUrl;
        $child = User::query()->where('firstName', 'Kojo')->sole();

        // In-app: who linked whom. By email (safeguarding): nobody's name or username.
        return str_contains(AccountSetupAdminNotification::present($n->toArray($other))->message, "{$actor->name} linked {$guardian->name} as a guardian of Kojo Asante.")
            && str_contains($mailText, 'A super administrator linked a guardian to a child\'s account.')
            && $mail->actionUrl === route('administrator.account_setup_log')
            && collect(['Kojo', 'Asante', $child->username, $guardian->firstName, $guardian->lastName, $guardian->username, $actor->lastName])
                ->every(fn (string $part) => ! str_contains($mailText, $part))
            && ! str_contains($text, $dob) && ! str_contains($text, '@example.test') && ! str_contains($text, 'Vouched');
    });
});

test('"Add counsellor" with a new person: the other super administrators are told once', function () {
    $actor = acs5Admin();
    $other = acs5Admin();
    $profession = Profession::query()->create(['name' => 'Counselling Psychologist '.uniqid()]);
    Notification::fake();

    $this->actingAs($actor)->postJson(route('admin.account_setup.counsellors.store'), [
        'mode' => 'new', 'firstName' => 'Esi', 'lastName' => 'Newly', 'email' => 'acs5.newly@example.test', 'username' => null,
        'dob' => now()->subYears(35)->toDateString(), 'country' => 'Ghana', 'professionId' => $profession->id, 'phone' => null,
        'reason' => ACS5_REASON,
    ])->assertOk();

    Notification::assertSentToTimes($other, AccountSetupAdminNotification::class, 1);
    Notification::assertNotSentTo($actor, AccountSetupAdminNotification::class);
    Notification::assertSentTo($other, AccountSetupAdminNotification::class, fn ($n) => str_contains(acs5Text($n, $other), "{$actor->name} made Esi Newly a counsellor and verified them."));
});

test('with no other super administrator there is nobody to tell, and nothing is logged as critical', function () {
    $counsellor = Counsellor::factory()->lapsed()->create(['user_id' => User::factory()->adult()->create()->id]);
    Notification::fake();
    Log::spy();

    $this->actingAs(acs5Admin())
        ->postJson(route('admin.account_setup.counsellors.verify', ['counsellorId' => $counsellor->id]), ['reason' => ACS5_REASON])
        ->assertOk();

    Notification::assertNotSentTo(User::all(), AccountSetupAdminNotification::class);
    Log::shouldNotHaveReceived('critical');
});

test('the notification center wording copes with old or broken saved data', function () {
    expect(AccountSetupAdminNotification::present([])->title)->toBe('An account was set up')
        ->and(AccountSetupAdminNotification::present([])->url)->toBe(route('administrator.account_setup_log'))
        ->and(AccountSetupAdminNotification::present(['action' => 'guardian_linked', 'adminName' => 'Ama', 'subjectName' => 'Kofi', 'relatedName' => 'Efua'])->message)
        ->toBe('Ama linked Efua as a guardian of Kofi.');
});

// ---- carried over from SCRUM-577's review --------------------------------------------------------------------------

test('"Link guardian" with existing people ignores invalid leftover new-person fields', function () {
    $guardian = User::factory()->adult()->create();
    $child = User::factory()->create(['dob' => now()->subYears(12)->toDateString()]);
    Notification::fake();

    $this->actingAs(acs5Admin())->postJson(route('admin.account_setup.guardianships.store'), [
        'minor' => ['mode' => 'existing', 'id' => $child->id, 'firstName' => str_repeat('x', 300), 'email' => 'not-an-email', 'username' => 'bad name!'],
        'guardian' => ['mode' => 'existing', 'id' => $guardian->id, 'email' => $guardian->email, 'dob' => 'yesterday-ish', 'country' => 'Atlantis'],
        'minorDob' => now()->subYears(12)->toDateString(),
        'reason' => ACS5_REASON,
    ])->assertOk()->assertJsonPath('guardianship.guardian.id', $guardian->id);
});
