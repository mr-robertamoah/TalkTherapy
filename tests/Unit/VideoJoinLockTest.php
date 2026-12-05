<?php

use App\Exceptions\VideoException;
use App\Support\VideoJoinLock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

// SCRUM-496: VideoJoinLock's non-blocking attempt() (the idle sweep) and runOrConflict() (a
// counsellor's action on someone else).

function vjlHold(int $sessionId, int $userId)
{
    $lock = Cache::store(config('cache.scheduler_store'))->lock("video-join:{$sessionId}:{$userId}", 30);
    expect($lock->get())->toBeTrue();

    return $lock;
}

beforeEach(function () {
    config(['video.join_lock_wait_seconds' => 0]);
});

test('attempt runs the callback and releases the lock', function () {
    $ran = false;

    expect(VideoJoinLock::attempt(1, 2, function () use (&$ran) {
        $ran = true;
    }))->toBeTrue()
        ->and($ran)->toBeTrue();
    vjlHold(1, 2);
});

test('attempt returns false without running the callback while the lock is held', function () {
    $held = vjlHold(1, 2);
    $ran = false;

    expect(VideoJoinLock::attempt(1, 2, function () use (&$ran) {
        $ran = true;
    }))->toBeFalse()
        ->and($ran)->toBeFalse();

    // Someone else's lock in the same session is separate.
    expect(VideoJoinLock::attempt(1, 3, fn () => null))->toBeTrue();
    $held->release();
});

test('attempt releases the lock when the callback throws, and the exception propagates', function () {
    expect(fn () => VideoJoinLock::attempt(1, 2, fn () => throw new RuntimeException('boom')))
        ->toThrow(RuntimeException::class, 'boom');

    vjlHold(1, 2);
});

test('runOrConflict is the calm 409 while the lock is held, and runs once it is free', function () {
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
});

test('runOrConflict lets the callback\'s own lock timeout through and releases the lock', function () {
    expect(fn () => VideoJoinLock::runOrConflict(1, 2, fn () => throw new LockTimeoutException))
        ->toThrow(LockTimeoutException::class);

    vjlHold(1, 2);
});
