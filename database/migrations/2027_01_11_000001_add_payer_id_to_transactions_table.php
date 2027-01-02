<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// SCRUM-619 (SCRUM-593 M1): who paid, next to whose place the payment is for. `user_id` stays the beneficiary (the client
// whose therapy, session or group place it buys); `payer_id` is the person whose card paid -- the same person for every
// payment so far, and the ward's guardian once guardians can pay (SCRUM-593 M2). Every existing row is backfilled with
// payer_id = user_id, and Transaction's `creating` hook fills it the same way on every new row, so it is never null in
// practice. The foreign key behaves like user_id's
// (restrict): users are soft-deleted and anonymised, never removed, so a payment always keeps who paid it. The foreign
// key's own index (transactions_payer_id_foreign) serves payer lookups. Kept nullable on purpose: code rolled back to
// before SCRUM-619 doesn't write payer_id (NOT NULL is a follow-up after SCRUM-593 M2). Safe to re-run: the column is
// added only if missing, and the backfill only fills rows still without a payer. Adding a foreign key copies the
// table on MySQL (production checklist).
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('transactions', 'payer_id')) {
            Schema::table('transactions', function (Blueprint $table) {
                $table->foreignId('payer_id')->nullable()->after('user_id')->constrained('users');
            });
        }

        DB::table('transactions')->whereNull('payer_id')->select('id')->chunkById(1000, function ($rows) {
            DB::table('transactions')->whereIn('id', $rows->pluck('id'))->update(['payer_id' => DB::raw('user_id')]);
        });
    }

    // Once guardians can pay (SCRUM-593 M2), rolling this back erases who paid every payment -- roll back the code only
    // (production checklist).
    public function down(): void
    {
        if (Schema::hasColumn('transactions', 'payer_id')) {
            Schema::table('transactions', function (Blueprint $table) {
                $table->dropConstrainedForeignId('payer_id');
            });
        }
    }
};
