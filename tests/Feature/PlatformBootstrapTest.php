<?php

use App\Enums\AdministratorTypeEnum;
use App\Enums\SuspensionScopeEnum;
use App\Models\Administrator;
use App\Models\Language;
use App\Models\LicensingAuthority;
use App\Models\Profession;
use App\Models\Religion;
use App\Models\Report;
use App\Models\Suspension;
use App\Models\TherapyCase;
use App\Models\User;
use App\Support\Terminal;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Contracts\Validation\UncompromisedVerifier;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;

// SCRUM-572: `php artisan talktherapy:bootstrap` -- the first super administrator and the reference data, on any
// server, without demo seeding. Helpers are prefixed pbt (CI runs --parallel).

// Not a real password anywhere: a strong-enough placeholder for these tests only.
const PBT_PASSWORD = 'Bootstrap-Test-9xQ!';

function pbtOptions(array $overrides = []): array
{
    return [
        '--username' => 'first_admin',
        '--email' => 'first.admin@example.com',
        '--first-name' => 'First',
        '--last-name' => 'Admin',
        '--dob' => '1985-04-12',
        ...$overrides,
    ];
}

// A terminal (or none), with what standard input holds for --password-stdin.
function pbtTerminal(bool $attached, ?string $stdin = null): void
{
    app()->instance(Terminal::class, new class($attached, $stdin) extends Terminal
    {
        public function __construct(private bool $isAttached, private ?string $stdin) {}

        public function attached(): bool
        {
            return $this->isAttached;
        }

        public function readLine(): ?string
        {
            return $this->stdin;
        }
    });
}

function pbtReferenceCounts(): array
{
    return [
        Language::query()->count(),
        Religion::query()->count(),
        TherapyCase::query()->count(),
        Profession::query()->count(),
        LicensingAuthority::query()->count(),
    ];
}

function pbtExpectedCounts(): array
{
    return [
        count(ReferenceDataSeeder::LANGUAGES),
        count(ReferenceDataSeeder::RELIGIONS),
        count(ReferenceDataSeeder::THERAPY_CASES),
        count(ReferenceDataSeeder::PROFESSIONS),
        count(ReferenceDataSeeder::LICENSING_AUTHORITIES),
    ];
}

// A super administrator account, closed or under an account suspension.
function pbtInactiveSuperAdmin(string $state): User
{
    $admin = User::factory()->create();
    $admin->administrator()->create(['type' => AdministratorTypeEnum::super->value, 'verified_at' => now()]);

    if ($state === 'closed') {
        $admin->delete();

        return $admin;
    }

    $report = new Report(['description' => 'Seeded for the test.']);
    $report->addedby()->associate(User::factory()->create());
    $report->reportable()->associate($admin);
    $report->save();
    Suspension::query()->create(['user_id' => $admin->id, 'report_id' => $report->id, 'scope' => SuspensionScopeEnum::account->value, 'starts_at' => now()->subMinute(), 'public_reason' => 'Seeded for the test.']);

    return $admin;
}

function pbtNothingCreated(): void
{
    expect(User::query()->count())->toBe(0)
        ->and(Administrator::query()->count())->toBe(0)
        ->and(array_sum(pbtReferenceCounts()))->toBe(0);
}

test('it creates the super administrator and the reference data from an empty database, on production', function () {
    app()->detectEnvironment(fn () => 'production');
    pbtTerminal(attached: true);

    $this->artisan('talktherapy:bootstrap', pbtOptions())
        ->expectsQuestion('Password for the super administrator (at least 12 characters: upper and lower case, a number and a symbol)', PBT_PASSWORD)
        ->expectsQuestion('The same password again', PBT_PASSWORD)
        ->expectsOutputToContain('Super administrator #1 first_admin <first.admin@example.com> created')
        ->expectsOutputToContain('Reference data added: 10 languages, 8 religions, 12 therapy cases, 10 professions, 5 licensing authorities.')
        ->assertSuccessful();

    $admin = User::query()->sole();

    expect($admin->username)->toBe('first_admin')
        ->and($admin->email)->toBe('first.admin@example.com')
        ->and($admin->firstName)->toBe('First')
        ->and($admin->lastName)->toBe('Admin')
        ->and($admin->email_verified_at)->not->toBeNull()
        ->and(Hash::check(PBT_PASSWORD, $admin->password))->toBeTrue()
        ->and($admin->administrator->type)->toBe(AdministratorTypeEnum::super->value)
        ->and($admin->administrator->verified_at)->not->toBeNull()
        ->and($admin->isSuperAdmin())->toBeTrue()
        ->and(pbtReferenceCounts())->toBe(pbtExpectedCounts());
});

test('--password-stdin reads the password from piped input, with no prompt', function () {
    pbtTerminal(attached: false, stdin: PBT_PASSWORD);

    $this->artisan('talktherapy:bootstrap', pbtOptions(['--password-stdin' => true, '--no-interaction' => true]))
        ->assertSuccessful();

    expect(Hash::check(PBT_PASSWORD, User::query()->sole()->password))->toBeTrue();
});

test('a second run creates nothing, touches no account and keeps the password hash', function () {
    pbtTerminal(attached: false, stdin: PBT_PASSWORD);
    $this->artisan('talktherapy:bootstrap', pbtOptions(['--password-stdin' => true]))->assertSuccessful();

    $admin = User::query()->sole();
    $hash = $admin->password;
    $before = [$admin->fresh()->toArray(), $admin->administrator->fresh()->toArray()];

    // Different identity and password: both ignored. No prompt either.
    pbtTerminal(attached: false, stdin: 'Another-Pass-8zW?');
    $this->artisan('talktherapy:bootstrap', pbtOptions(['--username' => 'second_admin', '--email' => 'second@example.com', '--password-stdin' => true]))
        ->expectsOutputToContain('A super administrator already exists')
        ->expectsOutputToContain('Reference data already in place: nothing added.')
        ->assertSuccessful();

    // With no options at all, too.
    $this->artisan('talktherapy:bootstrap')->assertSuccessful();

    expect(User::query()->count())->toBe(1)
        ->and(Administrator::query()->count())->toBe(1)
        ->and($admin->fresh()->password)->toBe($hash)
        ->and([$admin->fresh()->toArray(), $admin->administrator->fresh()->toArray()])->toBe($before)
        ->and(pbtReferenceCounts())->toBe(pbtExpectedCounts());
});

test('with a super administrator already there, it only adds missing reference data and never changes a row', function () {
    $existing = User::factory()->create();
    $existing->administrator()->create(['type' => AdministratorTypeEnum::super->value, 'verified_at' => now()]);
    $english = Language::query()->forceCreate(['name' => 'English', 'about' => 'Edited by an admin.']);

    $this->artisan('talktherapy:bootstrap')->assertSuccessful();

    expect(Language::query()->where('name', 'English')->sole()->is($english))->toBeTrue()
        ->and($english->fresh()->about)->toBe('Edited by an admin.')
        ->and($english->fresh()->addedby_id)->toBeNull()
        ->and(pbtReferenceCounts())->toBe(pbtExpectedCounts())
        ->and(Religion::query()->first()->addedby->is($existing))->toBeTrue()
        ->and(User::query()->count())->toBe(1);
});

test('with only closed or suspended super administrators, it refuses without --recover and names them', function () {
    $closed = pbtInactiveSuperAdmin('closed');
    $suspended = pbtInactiveSuperAdmin('suspended');
    pbtTerminal(attached: false, stdin: PBT_PASSWORD);

    $this->artisan('talktherapy:bootstrap', pbtOptions(['--password-stdin' => true]))
        ->expectsOutputToContain("#{$closed->id} {$closed->username} (closed), #{$suspended->id} {$suspended->username} (suspended)")
        ->expectsOutputToContain('run again with --recover')
        ->assertFailed();

    expect(User::query()->where('username', 'first_admin')->exists())->toBeFalse()
        ->and(Language::query()->count())->toBe(0);
});

test('--recover creates a new super administrator next to closed or suspended ones, logged as a warning', function (string $state) {
    $inactive = pbtInactiveSuperAdmin($state);
    Log::spy();
    pbtTerminal(attached: false, stdin: PBT_PASSWORD);

    $this->artisan('talktherapy:bootstrap', pbtOptions(['--password-stdin' => true, '--recover' => true]))->assertSuccessful();

    $admin = User::query()->where('username', 'first_admin')->sole();
    expect($admin->isSuperAdmin())->toBeTrue();
    Log::shouldHaveReceived('warning')->once()->withArgs(fn ($message, $context = []) => str_contains($message, '--recover')
        && $context === ['user_id' => $admin->id, 'inactive_super_admin_ids' => [$inactive->id]]);
})->with(['closed', 'suspended']);

test('on an empty platform --recover is not needed, and with an active super administrator it creates nothing', function () {
    $active = User::factory()->create();
    $active->administrator()->create(['type' => AdministratorTypeEnum::super->value, 'verified_at' => now()]);
    pbtInactiveSuperAdmin('suspended');

    $this->artisan('talktherapy:bootstrap', pbtOptions(['--recover' => true]))
        ->expectsOutputToContain("A super administrator already exists (#{$active->id}")
        ->assertSuccessful();

    expect(User::query()->where('username', 'first_admin')->exists())->toBeFalse();
});

test('it refuses while another run holds the lock, and gives the lock back after a run', function () {
    $held = Cache::lock('talktherapy:bootstrap', 600);
    expect($held->get())->toBeTrue();
    pbtTerminal(attached: false, stdin: PBT_PASSWORD);

    $this->artisan('talktherapy:bootstrap', pbtOptions(['--password-stdin' => true]))
        ->expectsOutputToContain('Another talktherapy:bootstrap is running')
        ->assertFailed();
    pbtNothingCreated();

    $held->release();
    $this->artisan('talktherapy:bootstrap', pbtOptions(['--password-stdin' => true]))->assertSuccessful();

    expect(Cache::lock('talktherapy:bootstrap', 600)->get())->toBeTrue();
});

test('it warns to set up two-factor sign-in when it is not yet required for administrators', function (bool $enabled, ?string $from, string $why) {
    config(['auth.two_factor.enabled' => $enabled, 'auth.two_factor.admins_required_from' => $from]);
    pbtTerminal(attached: false, stdin: PBT_PASSWORD);

    $this->artisan('talktherapy:bootstrap', pbtOptions(['--password-stdin' => true]))
        ->expectsOutputToContain("Two-factor sign-in is not yet required for administrators ({$why})")
        ->expectsOutputToContain('Sign in now and set it up on your profile, and set TWO_FACTOR_ENABLED=true and TWO_FACTOR_ADMINS_REQUIRED_FROM to a past date.')
        ->assertSuccessful();
})->with([
    'switched off' => [false, '2020-01-01', 'TWO_FACTOR_ENABLED is off'],
    'no date' => [true, null, 'TWO_FACTOR_ADMINS_REQUIRED_FROM is not set'],
    'a future date' => [true, '2999-01-01', 'TWO_FACTOR_ADMINS_REQUIRED_FROM is 2999-01-01, in the future'],
]);

test('it refuses a weak password and creates nothing', function (string $password) {
    pbtTerminal(attached: false, stdin: $password);

    $this->artisan('talktherapy:bootstrap', pbtOptions(['--password-stdin' => true]))
        ->expectsOutputToContain('Nothing was created')
        ->assertFailed();

    pbtNothingCreated();
})->with([
    'too short' => 'Sh0rt-Pass!',
    'no upper case' => 'all-lower-case-9x!',
    'no number' => 'No-Numbers-Here-At-All!',
    'no symbol' => 'NoSymbolsHere12345',
    'contains the username' => 'X9!first_admin-Abc',
    'contains the email name' => 'X9!First.Admin-Abc',
    'over 72 bytes' => 'Aa1!'.str_repeat('x', 69),
    'over 72 bytes, under 72 characters' => 'Aa1!'.str_repeat('é', 35),
]);

test('a password over 72 bytes is refused with a message saying so', function () {
    pbtTerminal(attached: false, stdin: 'Aa1!'.str_repeat('é', 35));

    $this->artisan('talktherapy:bootstrap', pbtOptions(['--password-stdin' => true]))
        ->expectsOutputToContain('The password must be at most 72 bytes')
        ->assertFailed();
});

test('exactly 72 bytes is accepted', function () {
    pbtTerminal(attached: false, stdin: 'Aa1!'.str_repeat('x', 68));

    $this->artisan('talktherapy:bootstrap', pbtOptions(['--password-stdin' => true]))->assertSuccessful();
});

test('it refuses a breached password when that check is on', function () {
    config(['auth.password_policy.uncompromised' => true]);
    app()->instance(UncompromisedVerifier::class, new class implements UncompromisedVerifier
    {
        public function verify($data)
        {
            return false;
        }
    });
    pbtTerminal(attached: false, stdin: PBT_PASSWORD);

    $this->artisan('talktherapy:bootstrap', pbtOptions(['--password-stdin' => true]))->assertFailed();

    pbtNothingCreated();
});

test('it refuses a mismatched confirmation at the prompt', function () {
    pbtTerminal(attached: true);

    $this->artisan('talktherapy:bootstrap', pbtOptions())
        ->expectsQuestion('Password for the super administrator (at least 12 characters: upper and lower case, a number and a symbol)', PBT_PASSWORD)
        ->expectsQuestion('The same password again', PBT_PASSWORD.'x')
        ->expectsOutputToContain('Nothing was created')
        ->assertFailed();

    pbtNothingCreated();
});

test('it refuses when there is no password to read', function (bool $attached, ?string $stdin, array $options, string $message) {
    pbtTerminal($attached, $stdin);

    $this->artisan('talktherapy:bootstrap', pbtOptions($options))
        ->expectsOutputToContain($message)
        ->assertFailed();

    pbtNothingCreated();
})->with([
    'nothing piped' => [false, null, ['--password-stdin' => true], 'No password on standard input'],
    'an empty line piped' => [false, '', ['--password-stdin' => true], 'No password on standard input'],
    '--password-stdin at a terminal' => [true, PBT_PASSWORD, ['--password-stdin' => true], '--password-stdin reads a password piped into docker run -i'],
    'no terminal to ask at' => [false, PBT_PASSWORD, [], 'No password given'],
    'prompts turned off' => [true, PBT_PASSWORD, ['--no-interaction' => true], 'No password given'],
]);

test('it refuses a missing or invalid identity before asking for a password', function (array $overrides) {
    // A terminal with no expected questions: asking one would fail the test.
    pbtTerminal(attached: true);

    $this->artisan('talktherapy:bootstrap', pbtOptions($overrides))
        ->expectsOutputToContain('Nothing was created')
        ->assertFailed();

    pbtNothingCreated();
})->with([
    'no username' => [['--username' => null]],
    'no email' => [['--email' => null]],
    'no first name' => [['--first-name' => null]],
    'no last name' => [['--last-name' => null]],
    'a username with spaces' => [['--username' => 'first admin']],
    'a non-ASCII username' => [['--username' => 'fírst_admin']],
    'an invalid email' => [['--email' => 'not-an-email']],
]);

test('it refuses a username or email that is already taken, and never promotes that account', function (array $taken) {
    $someone = User::factory()->create($taken);
    pbtTerminal(attached: true);

    $this->artisan('talktherapy:bootstrap', pbtOptions())
        ->expectsOutputToContain('has already been taken')
        ->assertFailed();

    expect(User::query()->count())->toBe(1)
        ->and($someone->fresh()->isAdmin())->toBeFalse()
        ->and(Administrator::query()->count())->toBe(0);
})->with([
    'username' => [['username' => 'first_admin']],
    'email' => [['email' => 'first.admin@example.com']],
]);

test('the password is never printed or logged', function () {
    Log::spy();
    pbtTerminal(attached: false, stdin: PBT_PASSWORD);

    Artisan::call('talktherapy:bootstrap', pbtOptions(['--password-stdin' => true]));
    $created = Artisan::output();

    // A refused one too (its confirmation differs).
    pbtTerminal(attached: false, stdin: 'weak');
    User::query()->delete();
    Artisan::call('talktherapy:bootstrap', pbtOptions(['--password-stdin' => true, '--username' => 'other_admin', '--email' => 'other@example.com']));
    $refused = Artisan::output();

    expect($created)->toContain('created')
        ->and($created)->not->toContain(PBT_PASSWORD)
        ->and($refused)->not->toContain('weak');

    Log::shouldHaveReceived('notice')->once()->withArgs(fn ($message, $context = []) => ! str_contains(json_encode([$message, $context]), PBT_PASSWORD));
});

test('the new administrator can sign in and reach the admin area', function () {
    pbtTerminal(attached: false, stdin: PBT_PASSWORD);
    $this->artisan('talktherapy:bootstrap', pbtOptions(['--password-stdin' => true]))->assertSuccessful();

    $this->post('/login', ['username' => 'first_admin', 'password' => PBT_PASSWORD])->assertRedirect();
    $this->assertAuthenticatedAs(User::query()->sole());

    // SCRUM-586: like every account nobody signed up for, it agrees to the Terms of service first -- then goes on.
    $this->get('/administrator')->assertRedirect(route('terms.accept.show'));
    $this->post(route('terms.accept.store'), ['agree' => true])->assertRedirect(url('/administrator'));
    $this->get('/administrator')->assertOk();
});

test('where administrators must use two-factor sign-in, the first sign-in leads to setting it up, not a dead end', function () {
    config(['auth.two_factor.enabled' => true, 'auth.two_factor.admins_required_from' => now()->subDay()->toDateString()]);
    pbtTerminal(attached: false, stdin: PBT_PASSWORD);
    $this->artisan('talktherapy:bootstrap', pbtOptions(['--password-stdin' => true]))
        ->expectsOutputToContain('Two-factor sign-in is required for administrators here')
        ->doesntExpectOutputToContain('not yet required')
        ->assertSuccessful();

    $this->post('/login', ['username' => 'first_admin', 'password' => PBT_PASSWORD]);
    $this->assertAuthenticated();

    $this->get('/administrator')->assertRedirect(route('profile.show'));
    // SCRUM-586: the Terms of service first (open to them before two-factor is set up), then back to setting it up.
    $this->get(route('profile.show'))->assertRedirect(route('terms.accept.show'));
    $this->get(route('terms.accept.show'))->assertOk();
    $this->post(route('terms.accept.store'), ['agree' => true])->assertRedirect(route('profile.show'));
    $this->get(route('profile.show'))->assertOk();
});

test('the reference data is the same lists the local seed made, in the same order, with no duplicates on a rerun', function () {
    $admin = User::factory()->create();

    expect((new ReferenceDataSeeder)->run($admin))->toBe([
        'languages' => 10, 'religions' => 8, 'therapy cases' => 12, 'professions' => 10, 'licensing authorities' => 5,
    ]);
    expect((new ReferenceDataSeeder)->run($admin))->toBe([
        'languages' => 0, 'religions' => 0, 'therapy cases' => 0, 'professions' => 0, 'licensing authorities' => 0,
    ]);

    expect(Language::query()->orderBy('id')->pluck('name')->all())->toBe(['English', 'French', 'Twi', 'Ewe', 'Ga', 'Spanish', 'German', 'Mandarin', 'Arabic', 'Portuguese'])
        ->and(Religion::query()->orderBy('id')->pluck('name')->all())->toBe(['Christianity', 'Islam', 'Traditional', 'Atheist', 'Judaism', 'Buddhism', 'Hinduism', 'Agnostic'])
        ->and(TherapyCase::query()->orderBy('id')->first()->only('name', 'description'))->toBe(['name' => 'Anxiety Disorders', 'description' => 'General anxiety, panic attacks, social anxiety'])
        ->and(Profession::query()->orderBy('id')->value('name'))->toBe('Clinical Psychologist')
        ->and(LicensingAuthority::query()->orderBy('id')->get(['name', 'type', 'license_type'])->toArray())->toBe([
            ['name' => 'National Identification Authority', 'type' => 'GOVERMENTAL', 'license_type' => 'BOTH'],
            ['name' => 'Ghana Psychology Council', 'type' => 'GOVERMENTAL', 'license_type' => 'FILE'],
            ['name' => 'American Psychological Association', 'type' => 'GOVERMENTAL', 'license_type' => 'FILE'],
            ['name' => 'British Psychological Society', 'type' => 'GOVERMENTAL', 'license_type' => 'FILE'],
            ['name' => 'National Association of Social Workers', 'type' => 'GOVERMENTAL', 'license_type' => 'FILE'],
        ])
        ->and(Profession::query()->whereNot('addedby_id', $admin->id)->count())->toBe(0);
});

test('run on its own (db:seed --class), it records the rows against the first super administrator, or refuses', function () {
    expect(fn () => $this->artisan('db:seed', ['--class' => ReferenceDataSeeder::class, '--force' => true]))
        ->toThrow(RuntimeException::class, 'talktherapy:bootstrap');
    expect(array_sum(pbtReferenceCounts()))->toBe(0);

    $super = User::factory()->create();
    $super->administrator()->create(['type' => AdministratorTypeEnum::super->value, 'verified_at' => now()]);

    $this->artisan('db:seed', ['--class' => ReferenceDataSeeder::class, '--force' => true])->assertSuccessful();

    expect(pbtReferenceCounts())->toBe(pbtExpectedCounts())
        ->and(Language::query()->whereNot('addedby_id', $super->id)->count())->toBe(0);
});

test('run on its own, the seeder skips a suspended super administrator', function () {
    pbtInactiveSuperAdmin('suspended');

    expect(fn () => (new ReferenceDataSeeder)->run())->toThrow(RuntimeException::class, 'No active super administrator');

    $active = User::factory()->create();
    $active->administrator()->create(['type' => AdministratorTypeEnum::super->value, 'verified_at' => now()]);
    (new ReferenceDataSeeder)->run();

    expect(Language::query()->whereNot('addedby_id', $active->id)->count())->toBe(0)
        ->and(Language::query()->count())->toBe(10);
});

test('SCRUM-589: it records the date of birth, refuses a minor, and refuses none when nobody can be asked', function () {
    pbtTerminal(attached: false, stdin: PBT_PASSWORD);

    $this->artisan('talktherapy:bootstrap', pbtOptions(['--dob' => null, '--password-stdin' => true, '--no-interaction' => true]))
        ->expectsOutputToContain('A date of birth is required')
        ->assertFailed();
    $this->artisan('talktherapy:bootstrap', pbtOptions(['--dob' => now()->subYears(17)->toDateString(), '--password-stdin' => true]))
        ->expectsOutputToContain('must be 18 or over')
        ->assertFailed();
    pbtNothingCreated();

    $this->artisan('talktherapy:bootstrap', pbtOptions(['--password-stdin' => true]))->assertSuccessful();
    expect(User::query()->sole()->dob->toDateString())->toBe('1985-04-12')
        ->and(User::query()->sole()->isAdult())->toBeTrue();
});

test('SCRUM-589: at a terminal it asks for the date of birth when --dob is left out', function () {
    pbtTerminal(attached: true);

    $this->artisan('talktherapy:bootstrap', pbtOptions(['--dob' => null]))
        ->expectsQuestion('Date of birth of the super administrator (YYYY-MM-DD, 18 or over)', '1979-01-31')
        ->expectsQuestion('Password for the super administrator (at least 12 characters: upper and lower case, a number and a symbol)', PBT_PASSWORD)
        ->expectsQuestion('The same password again', PBT_PASSWORD)
        ->assertSuccessful();

    expect(User::query()->sole()->isAdult())->toBeTrue();
});
