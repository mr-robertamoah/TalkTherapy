<?php

use App\Actions\Cache\PruneExpiredDatabaseCacheAction;
use App\Support\SchedulerHeartbeat;
use App\Support\SchedulerOnce;
use Illuminate\Cache\RateLimiter;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\MaintenanceModeManager;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// SCRUM-504 (T10): shared database stores for sessions, the cache and its locks, the scheduler, and
// maintenance mode -- so replaceable containers (web, worker, scheduler) see the same state.
//
// SCRUM-504 review (L3): also run on MySQL in CI (the mysql-stores group in the CI workflow's MySQL job).
pest()->group('mysql-stores');

// The CI MySQL job doesn't build the frontend, so the page requests here must not need the Vite manifest -- they
// test where the session and maintenance state are stored, not the page itself.
beforeEach(fn () => $this->withoutVite());

function sdsUseDatabaseStores(): void
{
    config([
        'cache.default' => 'database',
        'cache.scheduler_store' => 'scheduler_database',
    ]);
}

function sdsCacheRow(string $table, string $key, int $expiration): void
{
    DB::table($table)->insert(str_ends_with($table, '_locks')
        ? ['key' => $key, 'owner' => 'sds-owner', 'expiration' => $expiration]
        : ['key' => $key, 'value' => serialize(true), 'expiration' => $expiration]);
}

function sdsUseCacheMaintenance(): void
{
    config(['app.maintenance.driver' => 'cache', 'app.maintenance.store' => 'scheduler_database']);
    app()->forgetInstance(MaintenanceModeManager::class);
}

test('the session table comes from SESSION_TABLE, defaulting to http_sessions, never the therapy sessions table', function () {
    expect(config('session.table'))->toBe('http_sessions');

    putenv('SESSION_TABLE=custom_sessions');

    try {
        expect((require base_path('config/session.php'))['table'])->toBe('custom_sessions');
    } finally {
        putenv('SESSION_TABLE');
    }

    expect(Schema::hasColumns('http_sessions', ['id', 'user_id', 'ip_address', 'user_agent', 'payload', 'last_activity']))->toBeTrue()
        // The domain table keeps its own shape.
        ->and(Schema::hasColumns('sessions', ['for_type', 'for_id', 'start_time', 'end_time']))->toBeTrue();
});

test('the database session driver stores a request\'s session in the configured table', function () {
    config(['session.driver' => 'database']);

    $this->get(route('login'))->assertOk();

    expect(DB::table('http_sessions')->count())->toBe(1)
        ->and(DB::table('sessions')->count())->toBe(0);
});

test('the database cache store keeps values in the cache table', function () {
    sdsUseDatabaseStores();

    Cache::put('sds-key', ['a' => 1], 60);

    expect(Cache::get('sds-key'))->toBe(['a' => 1])
        ->and(Cache::add('sds-key', 'other', 60))->toBeFalse()
        ->and(DB::table('cache')->where('key', 'like', '%sds-key')->exists())->toBeTrue()
        ->and(DB::table('scheduler_cache')->count())->toBe(0);
});

test('database locks are exclusive and only their owner releases them', function (string $store) {
    $first = Cache::store($store)->lock('sds-lock', 30);
    $second = Cache::store($store)->lock('sds-lock', 30);

    expect($first->get())->toBeTrue()
        ->and($second->get())->toBeFalse()
        // Not the owner: the release is refused and the lock stays.
        ->and($second->release())->toBeFalse()
        ->and($second->get())->toBeFalse();

    // The owner, restored from its token (as a queued job would), can release it.
    expect(Cache::store($store)->restoreLock('sds-lock', $first->owner())->release())->toBeTrue()
        ->and($second->get())->toBeTrue();

    $second->release();
})->with([
    'default store (cache_locks)' => ['database'],
    'scheduler store (scheduler_cache_locks)' => ['scheduler_database'],
]);

test('a database lock past its expiry can be taken by someone else', function () {
    $first = Cache::store('database')->lock('sds-expiring', 10);
    expect($first->get())->toBeTrue();

    $this->travel(11)->seconds();

    $second = Cache::store('database')->lock('sds-expiring', 10);
    expect($second->get())->toBeTrue()
        // The old owner no longer holds it, so its release doesn't free the new owner's lock.
        ->and($first->release())->toBeFalse()
        ->and(Cache::store('database')->lock('sds-expiring', 10)->get())->toBeFalse();
});

test('the scheduler store is its own tables, which the default store\'s cache:clear leaves alone', function () {
    sdsUseDatabaseStores();

    expect(config('cache.stores.scheduler_database.table'))->toBe('scheduler_cache')
        ->and(config('cache.stores.scheduler_database.lock_table'))->toBe('scheduler_cache_locks');

    expect(SchedulerOnce::key('sds-once', now()->addHour()))->toBeTrue();
    SchedulerHeartbeat::beat();
    $lock = Cache::store('scheduler_database')->lock('sds-scheduler-lock', 30);
    expect($lock->get())->toBeTrue();
    Cache::put('sds-default', true, 60);

    expect(DB::table('scheduler_cache')->count())->toBe(2)
        ->and(DB::table('scheduler_cache_locks')->count())->toBe(1);

    $this->artisan('cache:clear')->assertExitCode(0);

    expect(Cache::get('sds-default'))->toBeNull()
        ->and(SchedulerOnce::key('sds-once', now()->addHour()))->toBeFalse()
        ->and(SchedulerHeartbeat::isHealthy())->toBeTrue()
        ->and(Cache::store('scheduler_database')->lock('sds-scheduler-lock', 30)->get())->toBeFalse();

    $lock->release();
});

test('every scheduled task runs on one server, through the scheduler store, keeping its overlap lock', function () {
    Artisan::call('schedule:list');
    $events = collect(app(Schedule::class)->events());

    expect($events)->not->toBeEmpty()
        ->and($events->reject(fn ($event) => $event->onOneServer)->map->description->values()->all())->toBe([]);

    $withoutOverlapping = $events->filter(fn ($event) => $event->withoutOverlapping)->map->description->values()->all();
    expect($withoutOverlapping)->toContain(
        'reconcile-stale-org-charges', 'apply-due-email-changes', 'sweep-help-requests',
        'end-expired-safeguarding-exceptions', 'expire-idle-speaking-grants', 'prune-database-cache',
    );

    // SCRUM-504 review: no overlap lock keeps the 24-hour default -- a killed scheduler's lock would hold
    // its task back that long in a database store.
    expect($events->filter(fn ($event) => $event->withoutOverlapping && $event->expiresAt > 120)
        ->map(fn ($event) => "{$event->description} ({$event->expiresAt})")->values()->all())->toBe([]);
});

test('the payload in http_sessions is encrypted when SESSION_ENCRYPT is on', function (bool $encrypt) {
    config(['session.driver' => 'database', 'session.encrypt' => $encrypt]);

    $this->get(route('login'))->assertOk();

    $payload = base64_decode(DB::table('http_sessions')->value('payload'));

    if ($encrypt) {
        expect($payload)->not->toContain('_token')
            ->and(unserialize(Crypt::decrypt($payload)))->toHaveKey('_token');
    } else {
        expect(unserialize($payload))->toHaveKey('_token');
    }
})->with(['encrypted' => [true], 'plain' => [false]]);

test('SESSION_ENCRYPT is off unless set', function () {
    putenv('SESSION_ENCRYPT=true');

    try {
        expect((require base_path('config/session.php'))['encrypt'])->toBeTrue();
    } finally {
        putenv('SESSION_ENCRYPT');
    }

    expect((require base_path('config/session.php'))['encrypt'])->toBeFalse();
});

test('the database cache prune deletes only expired rows, from every database store\'s tables', function () {
    $past = now()->subMinute()->getTimestamp();
    $future = now()->addHour()->getTimestamp();
    $tables = ['cache', 'cache_locks', 'scheduler_cache', 'scheduler_cache_locks'];

    foreach ($tables as $table) {
        sdsCacheRow($table, 'sds-expired', $past);
        sdsCacheRow($table, 'sds-expired-2', $past);
        sdsCacheRow($table, 'sds-live', $future);
    }

    // Batches of one: the loop goes round until nothing expired is left.
    expect(PruneExpiredDatabaseCacheAction::new()->execute(1))->toEqual([
        'scheduler_cache' => 2, 'scheduler_cache_locks' => 2, 'cache' => 2, 'cache_locks' => 2,
    ]);

    foreach ($tables as $table) {
        expect(DB::table($table)->pluck('key')->all())->toBe(['sds-live']);
    }
});

test('the database cache prune skips tables that do not exist, and runs as a command', function () {
    Schema::drop('scheduler_cache_locks');
    sdsCacheRow('cache', 'sds-expired', now()->subMinute()->getTimestamp());

    expect(PruneExpiredDatabaseCacheAction::new()->execute())->not->toHaveKey('scheduler_cache_locks')
        ->toHaveKey('cache', 1);

    sdsCacheRow('cache', 'sds-expired', now()->subMinute()->getTimestamp());
    $this->artisan('cache:prune-database')->assertExitCode(0);
    expect(DB::table('cache')->count())->toBe(0);
});

test('the prune runs daily, on one server, without overlapping', function () {
    Artisan::call('schedule:list');
    $event = collect(app(Schedule::class)->events())->first(fn ($event) => $event->description === 'prune-database-cache');

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('30 3 * * *')
        ->and($event->onOneServer)->toBeTrue()
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->expiresAt)->toBe(30);
});

test('rate limiters can live in the scheduler store, which cache:clear leaves alone', function () {
    sdsUseDatabaseStores();
    expect(config('cache.limiter'))->toBeNull();

    config(['cache.limiter' => 'scheduler_database']);
    app()->forgetInstance(RateLimiter::class);
    $limiter = app(RateLimiter::class);

    $limiter->hit('sds-limit', 60);
    $limiter->hit('sds-limit', 60);
    $this->artisan('cache:clear')->assertExitCode(0);

    expect($limiter->attempts('sds-limit'))->toBe(2)
        ->and(DB::table('scheduler_cache')->where('key', 'like', '%sds-limit%')->exists())->toBeTrue();
});

test('the cache never unserializes objects', function (string $store) {
    Cache::store($store)->put('sds-object', new ArrayObject(['a' => 1]), 60);
    Cache::store($store)->put('sds-array', ['a' => 1, 'b' => [true, 'x']], 60);

    expect(Cache::store($store)->get('sds-object'))->toBeInstanceOf(__PHP_Incomplete_Class::class)
        ->and(Cache::store($store)->get('sds-array'))->toBe(['a' => 1, 'b' => [true, 'x']]);
})->with(['database', 'scheduler_database']);

test('the scheduler\'s one-server lock is taken in the configured scheduler store', function () {
    sdsUseDatabaseStores();
    $time = now()->startOfMinute();
    // Two scheduler containers, each with its own Schedule, running the same minute.
    [$first, $second] = collect([new Schedule, new Schedule])->map(function (Schedule $schedule) {
        $schedule->useCache('scheduler_database');

        return [$schedule, $schedule->call(fn () => null)->name('sds-task')->everyMinute()->onOneServer()];
    })->all();

    expect($first[0]->serverShouldRun($first[1], $time))->toBeTrue()
        ->and($second[0]->serverShouldRun($second[1], $time))->toBeFalse()
        ->and(DB::table('scheduler_cache_locks')->count())->toBe(1);
});

test('maintenance mode on the cache driver is shared through the database and survives cache:clear', function () {
    sdsUseDatabaseStores();
    sdsUseCacheMaintenance();

    try {
        $this->artisan('down', ['--retry' => 60])->assertExitCode(0);

        expect(app()->isDownForMaintenance())->toBeTrue()
            ->and(DB::table('scheduler_cache')->where('key', 'like', '%illuminate:foundation:down')->exists())->toBeTrue();
        $this->get(route('login'))->assertStatus(503);

        // The deploy clears the default store while the site is down.
        $this->artisan('cache:clear')->assertExitCode(0);
        expect(app()->isDownForMaintenance())->toBeTrue();
    } finally {
        $this->artisan('up')->assertExitCode(0);
    }

    expect(app()->isDownForMaintenance())->toBeFalse();
    $this->get(route('login'))->assertOk();
});

test('the maintenance store defaults to the scheduler\'s database store', function () {
    expect((require base_path('config/app.php'))['maintenance']['store'])->toBe('scheduler_database');
});
