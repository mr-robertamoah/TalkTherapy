<?php

use App\Enums\TransactionStatusEnum;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// SCRUM-612: a payment records the price it was started at (`price_snapshot`: TherapyPrice::snapshotOfPayable()), so a
// success that comes back after the price changed can be told apart and refunded (TransactionStatusEnum::priceChanged),
// and a personal checkout keeps its provider link (`authorization_url`), so starting it again within the hour reopens
// the same checkout rather than a second one (InitiatePaystackChargeAction). Both `status` columns are native MySQL
// enums, so the new value means re-applying the full value list with ->change() (the approach the
// 2026_09_06_100000 counsellor-earning migration took). Rows from before this have no snapshot and are never checked.
// Dated to sort after the latest migration on develop (2027_01_07), so fresh and existing databases run it in the
// same order.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->json('price_snapshot')->nullable()->after('currency');
            $table->text('authorization_url')->nullable()->after('price_snapshot');
            $table->enum('status', TransactionStatusEnum::values())->change();
        });

        Schema::table('transaction_status_histories', function (Blueprint $table) {
            $table->enum('status', TransactionStatusEnum::values())->change();
        });
    }

    // Leaves PRICE_CHANGED in both enum lists on purpose: rows may hold it, and removing a value rows still use fails on
    // MySQL (or, without strict mode, blanks them). Don't roll this back to undo SCRUM-612 -- it drops the snapshots of
    // payments still pending, which are then accepted at whatever price. See the production checklist.
    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropColumn(['price_snapshot', 'authorization_url']);
        });
    }
};
