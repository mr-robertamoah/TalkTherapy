<?php

namespace App\Console\Commands;

use App\Enums\AdministratorTypeEnum;
use App\Models\User;
use App\Rules\PasswordDoesNotContainIdentity;
use App\Support\Terminal;
use App\Support\TwoFactorRequirement;
use App\Support\UsernameRules;
use Closure;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

// SCRUM-572: the one setup a new server gets (the test server and production alike -- no demo seeding there, ever):
// the first platform super administrator and the reference data (ReferenceDataSeeder). Runs from the production image
// (no factories, no Faker) on any APP_ENV. Idempotent: once an active super administrator exists, no account is created
// or touched (their password above all) and only missing reference data is added. When only closed or suspended ones
// are left, it refuses unless --recover is given. One run at a time (a lock). Exits 0 when everything is in place,
// non-zero when it refused.
//
// The password never comes from a default, an option or an env file: a hidden prompt (asked twice) at a terminal, or
// the first line of standard input with --password-stdin (piped into `docker run -i`). It is never printed or logged.
class BootstrapPlatform extends Command
{
    protected $signature = 'talktherapy:bootstrap
                            {--username= : The super administrator\'s username (letters, numbers, - and _)}
                            {--email= : Their email address (marked verified)}
                            {--first-name= : Their first name}
                            {--last-name= : Their last name}
                            {--dob= : Their date of birth, YYYY-MM-DD (an adult; asked at a terminal when left out)}
                            {--password-stdin : Read the password from the first line of standard input instead of asking}
                            {--recover : Create a new super administrator although closed or suspended ones exist}';

    protected $description = 'Set up a new server: the first platform super administrator and the reference data. Safe to run again.';

    // Stricter than the sign-up policy (Password::defaults()): this account can do everything.
    private const MIN_LENGTH = 12;

    // bcrypt only reads the first 72 bytes: anything past them would silently not count.
    private const MAX_BYTES = 72;

    private const LOCK = 'talktherapy:bootstrap';

    // How long to wait for another run to finish before refusing.
    private const LOCK_WAIT_SECONDS = 10;

    public function handle(Terminal $terminal): int
    {
        // Held for the whole run -- the checks, the prompt and the writes -- so two runs at once can't both find no
        // administrator and both create one.
        $release = $this->lock();

        if (! $release) {
            $this->error('Another talktherapy:bootstrap is running (or holds the lock): nothing was done. Try again once it has finished.');

            return self::FAILURE;
        }

        try {
            return $this->bootstrap($terminal);
        } finally {
            $release();
        }
    }

    private function bootstrap(Terminal $terminal): int
    {
        $existing = $this->existingSuperAdmin();

        if ($existing) {
            $this->info("A super administrator already exists (#{$existing->id} {$existing->username}): no administrator created, and no account changed.");

            return $this->report(DB::transaction(fn () => (new ReferenceDataSeeder)->run($existing)));
        }

        // Closed or suspended super administrators only: a new one is a recovery, so it is asked for by name.
        $inactive = $this->inactiveSuperAdmins();

        if ($inactive->isNotEmpty() && ! $this->option('recover')) {
            $this->error('No active super administrator, but inactive ones exist: '.$this->describe($inactive).'.');
            $this->line('Nothing was created. If a new super administrator is really needed (none of these can be restored), run again with --recover.');

            return self::FAILURE;
        }

        // SCRUM-589 (review): a date of birth, like any account -- administrators follow the guardian rules when they take
        // part as clients, and an account without one counts as a minor. Asked at a terminal; refused without it otherwise.
        $dob = $this->option('dob');
        if (($dob === null || $dob === '') && $this->input->isInteractive() && $terminal->attached()) {
            $dob = $this->ask('Date of birth of the super administrator (YYYY-MM-DD, 18 or over)');
        }

        $identity = Validator::make([
            'username' => $this->option('username'),
            'email' => $this->option('email'),
            'first_name' => $this->option('first-name'),
            'last_name' => $this->option('last-name'),
            'dob' => $dob,
        ], [
            'username' => UsernameRules::for(),
            'email' => ['required', 'string', 'email', 'max:255', 'unique:'.User::class],
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            // 18 or over the way User::isAdult() counts it (no overflow on 29 February).
            'dob' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now()->subYearsNoOverflow(18)->toDateString()],
        ], [
            'dob.required' => 'A date of birth is required: pass --dob=YYYY-MM-DD, or run this at a terminal to be asked.',
            'dob.before_or_equal' => 'The super administrator must be 18 or over.',
        ]);

        // The identity first, so a typo is reported before anyone types a password.
        if ($identity->fails()) {
            return $this->refuse($identity->errors()->all());
        }

        $identity = $identity->validated();
        $password = $this->readPassword($terminal);

        if ($password === null) {
            return self::FAILURE;
        }

        $check = Validator::make(
            [...$identity, 'password' => $password[0], 'password_confirmation' => $password[1]],
            ['password' => self::passwordRules()],
        );

        if ($check->fails()) {
            return $this->refuse($check->errors()->all());
        }

        $hash = Hash::make($password[0]);

        [$admin, $added] = DB::transaction(function () use ($identity, $hash) {
            $user = (new User)->forceFill([
                'username' => $identity['username'],
                'email' => $identity['email'],
                'firstName' => $identity['first_name'],
                'lastName' => $identity['last_name'],
                'dob' => $identity['dob'],
                'password' => $hash,
                'email_verified_at' => now(),
                // SCRUM-35b: it has just met the whole policy, the breached-list check included (as signing up).
                'password_checked_at' => config('auth.password_policy.uncompromised') ? now() : null,
            ]);
            $user->save();

            $user->administrator()->create([
                'type' => AdministratorTypeEnum::super->value,
                'verified_at' => now(),
            ]);

            return [$user, (new ReferenceDataSeeder)->run($user)];
        });

        if ($inactive->isNotEmpty()) {
            Log::warning('Platform super administrator created by talktherapy:bootstrap --recover', ['user_id' => $admin->id, 'inactive_super_admin_ids' => $inactive->modelKeys()]);
        } else {
            Log::notice('Platform super administrator created by talktherapy:bootstrap', ['user_id' => $admin->id]);
        }

        // The email echoed back, so a typo shows now rather than when a reset link goes nowhere.
        $this->info("Super administrator #{$admin->id} {$admin->username} <{$admin->email}> created, email marked verified. Sign in at ".url('/login').'.');

        $this->sayTwoFactor();

        return $this->report($added);
    }

    // The new password's rules: the app's policy (Password::defaults() -- PasswordRules::basics(), plus Have I Been Pwned
    // when that check is on, which allows the password if the service doesn't answer in time), with mixed case and a
    // symbol, at least 12 characters (or PASSWORD_MIN_LENGTH, if higher), at most 72 bytes, and not the username or email.
    private static function passwordRules(): array
    {
        return [
            'required',
            'string',
            'confirmed',
            'min:'.self::minLength(),
            function (string $attribute, mixed $value, Closure $fail) {
                if (is_string($value) && strlen($value) > self::MAX_BYTES) {
                    $fail('The password must be at most '.self::MAX_BYTES.' bytes (the most a password hash reads): use a shorter one, or fewer accented or other non-ASCII characters.');
                }
            },
            Password::defaults()->mixedCase()->symbols(),
            new PasswordDoesNotContainIdentity,
        ];
    }

    private static function minLength(): int
    {
        return max(self::MIN_LENGTH, (int) config('auth.password_policy.min'));
    }

    // SCRUM-34d: an administrator account without two-factor sign-in is the weakest point on a new server -- said loudly
    // unless the app already sends them to set it up on first sign-in.
    private function sayTwoFactor(): void
    {
        $from = config('auth.two_factor.enabled') ? TwoFactorRequirement::startsAt() : null;

        if ($from && ! $from->isFuture()) {
            $this->line('Two-factor sign-in is required for administrators here: the first sign-in leads to the profile to set it up.');

            return;
        }

        $why = ! config('auth.two_factor.enabled')
            ? 'TWO_FACTOR_ENABLED is off'
            : ($from ? "TWO_FACTOR_ADMINS_REQUIRED_FROM is {$from->toDateString()}, in the future" : 'TWO_FACTOR_ADMINS_REQUIRED_FROM is not set');

        $this->warn("Two-factor sign-in is not yet required for administrators ({$why}).");
        $this->warn('Sign in now and set it up on your profile, and set TWO_FACTOR_ENABLED=true and TWO_FACTOR_ADMINS_REQUIRED_FROM to a past date.');
    }

    // An active super administrator: the account isn't closed (soft-deleted) or suspended. Neither can act as one.
    private function existingSuperAdmin(): ?User
    {
        return User::query()->whereSuperAdmin()->whereNotAccountSuspended()->orderBy('id')->first();
    }

    // Super administrators that can't act: closed accounts, and suspended ones (called only when no active one exists).
    private function inactiveSuperAdmins(): Collection
    {
        return User::withTrashed()->whereSuperAdmin()->orderBy('id')->get();
    }

    private function describe(Collection $admins): string
    {
        return $admins->map(fn (User $admin) => "#{$admin->id} {$admin->username} (".($admin->trashed() ? 'closed' : 'suspended').')')->implode(', ');
    }

    // The lock, and how to give it back; null when another run holds it. MySQL's GET_LOCK on a server: it lives in the
    // database every run shares, whatever the cache store (a one-off container's file cache is its own). Elsewhere
    // (SQLite in tests and local runs), a cache lock.
    private function lock(): ?Closure
    {
        if (DB::connection()->getDriverName() === 'mysql') {
            $got = DB::selectOne('SELECT GET_LOCK(?, ?) AS got', [self::LOCK, self::LOCK_WAIT_SECONDS])->got ?? null;

            return (int) $got === 1 ? fn () => DB::selectOne('SELECT RELEASE_LOCK(?) AS released', [self::LOCK]) : null;
        }

        $lock = Cache::lock(self::LOCK, 600);

        return $lock->get() ? fn () => $lock->release() : null;
    }

    // [password, confirmation], or null (said why) when there is none to read.
    private function readPassword(Terminal $terminal): ?array
    {
        if ($this->option('password-stdin')) {
            // At a terminal, the typed password would show: piped input only.
            if ($terminal->attached()) {
                $this->error('--password-stdin reads a password piped into docker run -i. At a terminal, leave it off to be asked without it showing.');

                return null;
            }

            $password = $terminal->readLine();

            if ($password === null || $password === '') {
                $this->error('No password on standard input. Pipe it into docker run -i as the first line.');

                return null;
            }

            // Scripted: nobody typed it, so there is nothing to confirm.
            return [$password, $password];
        }

        if (! $this->input->isInteractive() || ! $terminal->attached()) {
            $this->error('No password given: run this at a terminal (docker run -it ...) to be asked, or pipe it in with --password-stdin.');

            return null;
        }

        $password = (string) $this->secret('Password for the super administrator (at least '.self::minLength().' characters: upper and lower case, a number and a symbol)', false);
        $confirmation = (string) $this->secret('The same password again', false);

        return [$password, $confirmation];
    }

    // What ReferenceDataSeeder added (by list).
    private function report(array $added): int
    {
        if (array_sum($added) === 0) {
            $this->info('Reference data already in place: nothing added.');
        } else {
            $this->info('Reference data added: '.collect($added)->filter()->map(fn (int $count, string $list) => "{$count} {$list}")->implode(', ').'.');
        }

        return self::SUCCESS;
    }

    private function refuse(array $messages): int
    {
        $this->error('Nothing was created:');

        foreach ($messages as $message) {
            $this->line("  - {$message}");
        }

        return self::FAILURE;
    }
}
