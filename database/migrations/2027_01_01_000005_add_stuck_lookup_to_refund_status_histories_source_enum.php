<?php

use App\Enums\RefundStatusSourceEnum;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // SCRUM-549: `source` is a native enum column -- adding STUCK_LOOKUP means re-applying the full current value list,
    // as 2026_11_04_110100 did for RETRY_LOOKUP. Only MySQL/MariaDB have native enums; elsewhere (the SQLite test
    // database) the create-table migration already builds the column from the current enum values.
    public function up(): void
    {
        if (! in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        Schema::table('refund_status_histories', function (Blueprint $table) {
            $table->enum('source', RefundStatusSourceEnum::values())->change();
        });
    }

    // Deliberately empty, like the earlier enum additions: narrowing the list again would fail (or truncate) on any row
    // already recorded with STUCK_LOOKUP.
    public function down(): void
    {
        //
    }
};
