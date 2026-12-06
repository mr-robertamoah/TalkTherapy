<?php

use App\Exceptions\VideoException;
use App\Support\VideoJoinLock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

// SCRUM-496: VideoJoinLock's non-blocking attempt() (the idle sweep) and runOrConflict() (a
// counsellor's action on someone else).
//
// SCRUM-504 (T10): each runs on the array store (the test default) and on the shared database scheduler
// store production uses (SCHEDULER_CACHE_STORE=scheduler_database).
// SCRUM-504 review (L3): in the mysql-stores group, so CI's MySQL job runs the database-store cases there too.
pest()->group('mysql-stores');

function vjlStores(): array
{
    return ['array store' => ['array'], 'database store' => ['scheduler_database']];
}

function vjlHold(int $sessionId, int $userId)
{
    $lock = Cache::store(config('cache.scheduler_store'))->lock("video-join:{$sessionId}:{$userId}", 30);
    expect($lock->get())->toBeTrue();

    return $lock;
}

beforeEach(function () {
    config(['video.join_lock_wait_seconds' => 0]);
});

test('attempt runs the callback and releases the lock', function (string $store) {
    config(['cache.scheduler_store' => $store]);
    $ran = false;

    expect(VideoJoinLock::attempt(1, 2, function () use (&$ran) {
        $ran = true;
    }))->toBeTrue()
        ->and($ran)->toBeTrue();
    vjlHold(1, 2);
})->with(vjlStores());

test('attempt returns false without running the callback while the lock is held', function (string $store) {
    config(['cache.scheduler_store' => $store]);
    $held = vjlHold(1, 2);
    $ran = false;

    expect(VideoJoinLock::attempt(1, 2, function () use (&$ran) {
        $ran = true;
    }))->toBeFalse()
        ->and($ran)->toBeFalse();

    // Someone else's lock in the same session is separate.
    expect(VideoJoinLock::attempt(1, 3, fn () => null))->toBeTrue();
    $held->release();
})->with(vjlStores());

test('attempt releases the lock when the callback throws, and the exception propagates', function (string $store) {
    config(['cache.scheduler_store' => $store]);
    expect(fn () => VideoJoinLock::attempt(1, 2, fn () => throw new RuntimeException('boom')))
        ->toThrow(RuntimeException::class, 'boom');

    vjlHold(1, 2);
})->with(vjlStores());

test('runOrConflict is the calm 409 while the lock is held, and runs once it is free', function (string $store) {
    config(['cache.scheduler_store' => $store]);
    $held = vjlHold(1, 2);

    try {
        VideoJoinLock::runOrConflict(1, 2, fn () => 'ran');
        $this->fail('Expected a 409.');
    } catch (VideoException $exception) {
        expect($exception->getCode())->toBe(409)
            ->and($exception->getMessage())->toBe(VideoJoinLock::PERSON_JOINING);
    }

    $held->release();
    expect(VideoJoinLock::runOrConflict(1, 2, fn () => 'ran'))->toBe('ran');
    vjlHold(1, 2);
})->with(vjlStores());

test('runOrConflict lets the callback\'s own lock timeout through and releases the lock', function (string $store) {
    config(['cache.scheduler_store' => $store]);
    expect(fn () => VideoJoinLock::runOrConflict(1, 2, fn () => throw new LockTimeoutException))
        ->toThrow(LockTimeoutException::class);

    vjlHold(1, 2);
})->with(vjlStores());
