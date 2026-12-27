<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// SCRUM-561 (TT-7.12): whether a money record was made while payments were simulated ("payments off" on a testing
// server) -- set once when the record is made (from the switch, or copied from its parent) and never changed. The one
// source of truth: no status or status-source value says it too. Real totals, payouts and sweeps leave these rows out
// (whereReal(), App\Traits\Simulatable). Status histories, invoice lines and access grants read it from their parent.
// No index on it alone (review): nearly every row is false, so MySQL would never use one and it would only cost writes.
// A milestone whose hot query needs it adds a composite index there. Online on MySQL 8: a NOT NULL column with a
// constant default added last is an INSTANT change. One statement per table, each skipped when already done (up) or
// already undone (down), so a run that failed partway can be finished or undone. Reversible.
return new class extends Migration
{
    private const TABLES = [
        'transactions',
        'counsellor_earnings',
        'organization_earnings',
        'counsellor_payouts',
        'organization_payouts',
        'organization_invoices',
        'refunds',
        'counsellor_payout_accounts',
        'organization_payout_accounts',
        'organization_payment_instruments',
    ];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            if (! Schema::hasColumn($name, 'is_simulated')) {
                Schema::table($name, fn (Blueprint $table) => $table->boolean('is_simulated')->default(false));
            }
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            if (Schema::hasColumn($name, 'is_simulated')) {
                Schema::table($name, fn (Blueprint $table) => $table->dropColumn('is_simulated'));
            }
        }
    }
};
