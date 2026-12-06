<?php

namespace App\Support;

use App\Exceptions\VideoException;
use App\Models\GroupTherapy;
use App\Models\Session;
use App\Models\Therapy;
use Closure;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

// SCRUM-378: one person's join to one session's video, and the background retry of their removal
// (RetryVideoParticipantRemovalJob), never interleave. Without it a rejoin could land between the
// retry's "have they been let back in?" check and its provider eject, and the retry would throw out
// someone a counsellor had just readmitted. Per person and session, so nobody else's join waits.
// It must outlive a slow join: Daily allows 5s to connect + 10s per call, and a first join makes two
// (room, token). 90s leaves room for that and for Chime. Kept in the scheduler's store
// (cache.scheduler_store), which the deploy's cache:clear doesn't flush. Locally that is the file
// driver, shared by every container through the bind-mounted storage/; with separate or replaceable
// containers it must be the shared database store (SCHEDULER_CACHE_STORE=scheduler_database,
// SCRUM-504), whose release is owner-checked like the file store's.
//
// lockSessionRows() is the other half of the video locking: the DB lock on Session rows that a join
// and "make this group anonymous" both take (SCRUM-334), defined once here so the two can't drift.
final class VideoJoinLock
{
    public const SECONDS = 90;

    // The 409 a counsellor's action on someone gets while that person's join holds the lock
    // (removal, and SCRUM-496's grant/revoke of their speaking permission).
    public const PERSON_JOINING = 'This person is joining the video call right now. Please try again in a moment.';

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     *
     * @throws LockTimeoutException
     */
    public static function run(int $sessionId, int $userId, Closure $callback): mixed
    {
        return self::lock($sessionId, $userId)->block((int) config('video.join_lock_wait_seconds'), $callback);
    }

    // SCRUM-496: run() for a counsellor's action on someone else (removal, grant/revoke of their
    // speaking permission) -- a busy lock is the calm PERSON_JOINING 409. Only the wait for the lock
    // is translated: a LockTimeoutException from inside the callback propagates unchanged.
    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     *
     * @throws VideoException
     */
    public static function runOrConflict(int $sessionId, int $userId, Closure $callback): mixed
    {
        $lock = self::lock($sessionId, $userId);

        try {
            $lock->block((int) config('video.join_lock_wait_seconds'));
        } catch (LockTimeoutException) {
            throw new VideoException(self::PERSON_JOINING, 409);
        }

        try {
            return $callback();
        } finally {
            $lock->release();
        }
    }

    // SCRUM-496: the same lock without waiting, for the idle speaking-grant sweep -- a busy person is
    // skipped and the next run retries, so one slow join never holds up the sweep. Whether the lock
    // was free (and the callback ran).
    public static function attempt(int $sessionId, int $userId, Closure $callback): bool
    {
        $lock = self::lock($sessionId, $userId);

        if (! $lock->get()) {
            return false;
        }

        try {
            $callback();
        } finally {
            $lock->release();
        }

        return true;
    }

    private static function lock(int $sessionId, int $userId): Lock
    {
        return Cache::store(config('cache.scheduler_store'))->lock("video-join:{$sessionId}:{$userId}", self::SECONDS);
    }

    // Locks the Session rows a video join reads its therapy's anonymity under: one session (a join),
    // or every session of a therapy or group (making it anonymous). Call inside a DB transaction.
    public static function lockSessionRows(Session|Therapy|GroupTherapy $subject): void
    {
        $query = $subject instanceof Session
            ? Session::query()->whereKey($subject->getKey())
            : Session::query()->where('for_type', $subject::class)->where('for_id', $subject->getKey());

        $query->lockForUpdate()->get(['id']);
    }
}
