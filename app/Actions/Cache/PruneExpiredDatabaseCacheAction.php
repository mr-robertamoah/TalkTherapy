<?php

namespace App\Actions\Cache;

use App\Actions\Action;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// SCRUM-504 review: the database cache stores never delete an expired row themselves (a read just
// ignores it), so keys written once -- the scheduler's once-only keys, rate limiter buckets, expired
// locks -- would pile up. Deletes expired rows from the value and lock tables of every database store
// in config/cache.php whose table exists, in batches. Only expired rows go, which a read already treats
// as missing, so it changes nothing anyone sees. A store that isn't in use just has nothing to delete.
class PruneExpiredDatabaseCacheAction extends Action
{
    private const BATCH = 1000;

    /**
     * @return array<string, int> rows deleted, by table
     */
    public function execute(int $batch = self::BATCH): array
    {
        $now = now()->getTimestamp();
        $deleted = [];

        foreach ($this->tables() as $table => $connection) {
            if (! Schema::connection($connection)->hasTable($table)) {
                continue;
            }

            $deleted[$table] = 0;

            do {
                $keys = DB::connection($connection)->table($table)
                    ->where('expiration', '<=', $now)
                    ->limit($batch)
                    ->pluck('key');

                if ($keys->isNotEmpty()) {
                    $deleted[$table] += DB::connection($connection)->table($table)
                        ->whereIn('key', $keys->all())
                        ->where('expiration', '<=', $now)
                        ->delete();
                }
            } while ($keys->count() === $batch);
        }

        return $deleted;
    }

    /**
     * @return array<string, string|null> table => connection
     */
    private function tables(): array
    {
        $tables = [];

        foreach (config('cache.stores') as $store) {
            if (($store['driver'] ?? null) !== 'database') {
                continue;
            }

            $tables[$store['table']] = $store['connection'] ?? null;
            $tables[$store['lock_table'] ?? $store['table'].'_locks'] = $store['lock_connection'] ?? $store['connection'] ?? null;
        }

        return $tables;
    }
}
