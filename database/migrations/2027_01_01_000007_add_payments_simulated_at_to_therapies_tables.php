<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// SCRUM-561 (TT-7.12): when a therapy or group therapy was started while payments were simulated. Set when it is
// made, if the switch is on; it then stays free after the switch goes off (SimulatedPayments::appliesTo()) -- a new
// session or a new member is still a simulated payment. Null: payments are real. A nullable column added last: an
// INSTANT change on MySQL 8. Reversible.
return new class extends Migration
{
    private const TABLES = ['therapies', 'group_therapies'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            if (! Schema::hasColumn($name, 'payments_simulated_at')) {
                Schema::table($name, fn (Blueprint $table) => $table->timestamp('payments_simulated_at')->nullable());
            }
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            if (Schema::hasColumn($name, 'payments_simulated_at')) {
                Schema::table($name, fn (Blueprint $table) => $table->dropColumn('payments_simulated_at'));
            }
        }
    }
};
