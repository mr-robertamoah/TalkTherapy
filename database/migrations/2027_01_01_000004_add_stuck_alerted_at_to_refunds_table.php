<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // SCRUM-549: when the platform administrators were told this refund is stuck in PENDING or PROCESSING
    // (AlertStuckRefundsAction) -- claimed with a conditional update before the alert goes out, so a re-run (or two
    // schedulers at once) never alerts twice. Null: never alerted. A nullable column on an existing table: online-safe.
    public function up(): void
    {
        Schema::table('refunds', function (Blueprint $table) {
            $table->timestamp('stuck_alerted_at')->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('refunds', function (Blueprint $table) {
            $table->dropColumn('stuck_alerted_at');
        });
    }
};
