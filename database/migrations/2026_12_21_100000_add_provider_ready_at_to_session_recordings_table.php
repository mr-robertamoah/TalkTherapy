<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // SCRUM-490 (TT-3.4c): when the provider said a processing recording's file is ready to fetch
    // (ReconcileSessionRecordingsAction). The copy-in (TT-3.4f) takes processing recordings with this set.
    public function up(): void
    {
        Schema::table('session_recordings', function (Blueprint $table) {
            $table->timestamp('provider_ready_at')->nullable()->after('duration_seconds');
        });
    }

    public function down(): void
    {
        Schema::table('session_recordings', function (Blueprint $table) {
            $table->dropColumn('provider_ready_at');
        });
    }
};
