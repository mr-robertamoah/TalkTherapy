<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// SCRUM-569 (SCRUM-561 M7, review): an index on is_simulated where the admin finance pages ask "is there any simulated
// row?" (SimulatedPayments::adminSectionShown()) and where the simulated figures are summed once that section shows.
// This revisits M1's "no index on it alone": that reasoning holds for the common value (false -- MySQL would scan
// anyway), but these queries look for the rare one (true), which an index answers at once: on a real server, where
// no row is true, each check reads nothing. Single-column, as nothing else in these queries narrows the rows first.
// ADD INDEX is in-place on MySQL 8 by default, with no table lock (writes go on) -- not requested explicitly here; it
// still needs a brief metadata lock at the start and end. Each table skipped when already done (up) or undone
// (down), so a run that failed partway can be finished or undone. Reversible.
return new class extends Migration
{
    private const TABLES = [
        'transactions',
        'organization_earnings',
        'counsellor_payouts',
        'organization_payouts',
        'organization_invoices',
        'refunds',
    ];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            if (! Schema::hasIndex($name, self::index($name))) {
                Schema::table($name, fn (Blueprint $table) => $table->index('is_simulated', self::index($name)));
            }
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            if (Schema::hasIndex($name, self::index($name))) {
                Schema::table($name, fn (Blueprint $table) => $table->dropIndex(self::index($name)));
            }
        }
    }

    private static function index(string $table): string
    {
        return "{$table}_is_simulated_index";
    }
};
