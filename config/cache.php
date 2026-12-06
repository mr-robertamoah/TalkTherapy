<?php

use Illuminate\Support\Str;

return [

    /*
    |--------------------------------------------------------------------------
    | Default Cache Store
    |--------------------------------------------------------------------------
    |
    | This option controls the default cache connection that gets used while
    | using this caching library. This connection is used when another is
    | not explicitly specified when executing a given caching function.
    |
    */

    // CACHE_STORE is checked first (not just CACHE_DRIVER) so phpunit.xml's CACHE_STORE=array
    // override actually takes effect during tests -- see tests/Feature/MessageRateLimitTest.php
    // (SCRUM-105) for the flaky-under-`--parallel` symptom this mismatch caused.
    'default' => env('CACHE_STORE', env('CACHE_DRIVER', 'file')),

    /*
    |--------------------------------------------------------------------------
    | Cache Stores
    |--------------------------------------------------------------------------
    |
    | Here you may define all of the cache "stores" for your application as
    | well as their drivers. You may even define multiple stores for the
    | same cache driver to group types of items stored in your caches.
    |
    | Supported drivers: "apc", "array", "database", "file",
    |         "memcached", "redis", "dynamodb", "octane", "null"
    |
    */

    // SCRUM-373: the scheduler's own store -- its once-only keys (reminders sent, sessions announced)
    // and its heartbeat. Separate from the default store so the deploy's `cache:clear` (which only
    // clears the default store) doesn't make every reminder due in the next 30 minutes go out again.
    // SCRUM-504 (T10): also the scheduler's onOneServer()/withoutOverlapping() locks and VideoJoinLock.
    // "scheduler" (file) only works where every container shares storage/ (local Docker); with
    // replaceable containers or several hosts use "scheduler_database".
    'scheduler_store' => env('SCHEDULER_CACHE_STORE', 'scheduler'),

    'stores' => [

        'scheduler' => [
            'driver' => 'file',
            'path' => storage_path('framework/cache/scheduler'),
            'lock_path' => storage_path('framework/cache/scheduler'),
        ],

        // SCRUM-504 (T10): the shared scheduler store -- its own tables, so `cache:clear` on the default
        // store leaves the once-only keys, locks and the maintenance flag alone.
        'scheduler_database' => [
            'driver' => 'database',
            'connection' => null,
            'table' => 'scheduler_cache',
            'lock_connection' => null,
            'lock_table' => 'scheduler_cache_locks',
        ],

        'apc' => [
            'driver' => 'apc',
        ],

        'array' => [
            'driver' => 'array',
            'serialize' => false,
        ],

        'database' => [
            'driver' => 'database',
            'connection' => null,
            'table' => 'cache',
            'lock_connection' => null,
            'lock_table' => 'cache_locks',
        ],

        'file' => [
            'driver' => 'file',
            'path' => storage_path('framework/cache/data'),
            'lock_path' => storage_path('framework/cache/data'),
        ],

        'memcached' => [
            'driver' => 'memcached',
            'persistent_id' => env('MEMCACHED_PERSISTENT_ID'),
            'sasl' => [
                env('MEMCACHED_USERNAME'),
                env('MEMCACHED_PASSWORD'),
            ],
            'options' => [
                // Memcached::OPT_CONNECT_TIMEOUT => 2000,
            ],
            'servers' => [
                [
                    'host' => env('MEMCACHED_HOST', '127.0.0.1'),
                    'port' => env('MEMCACHED_PORT', 11211),
                    'weight' => 100,
                ],
            ],
        ],

        'redis' => [
            'driver' => 'redis',
            'connection' => 'cache',
            'lock_connection' => 'default',
        ],

        'dynamodb' => [
            'driver' => 'dynamodb',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
            'table' => env('DYNAMODB_CACHE_TABLE', 'cache'),
            'endpoint' => env('DYNAMODB_ENDPOINT'),
        ],

        'octane' => [
            'driver' => 'octane',
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Cache Key Prefix
    |--------------------------------------------------------------------------
    |
    | When utilizing the APC, database, memcached, Redis, or DynamoDB cache
    | stores there might be other applications using the same cache. For
    | that reason, you may prefix every cache key to avoid collisions.
    |
    */

    'prefix' => env('CACHE_PREFIX', Str::slug(env('APP_NAME', 'laravel'), '_').'_cache_'),

    // SCRUM-504 review: the rate limiters' store (null = the default store). Production sets
    // scheduler_database, which the deploy's `cache:clear` leaves alone, so a deploy doesn't reset the sign-up
    // and urgent-help limits.
    'limiter' => env('CACHE_LIMITER_STORE'),

    // SCRUM-504 review: cached values are never unserialized into objects (every value cached here is a scalar
    // or an array), so a row written into a database cache table can't instantiate a class on read. Cache
    // only scalars and arrays; an object comes back as __PHP_Incomplete_Class.
    'serializable_classes' => false,

];
