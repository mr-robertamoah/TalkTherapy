<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // SCRUM-490 (TT-3.4c), for ReconcileSessionRecordingsAction. Both nullable, additive.
    // - start_sent_at: when we were about to tell the provider to start (the consenting -> starting update). Daily's
    //   start answers only "sent", so a recording it lists in our room is only taken for ours if it started close to
    //   this.
    // - provider_ready_at: when the provider said a processing recording's file is ready to fetch. The copy-in
    //   (TT-3.4f) takes processing recordings with this set.
    public function up(): void
    {
        Schema::table('session_recordings', function (Blueprint $table) {
            $table->timestamp('start_sent_at')->nullable()->after('provider_instance_id');
            $table->timestamp('provider_ready_at')->nullable()->after('duration_seconds');
        });
    }

    public function down(): void
    {
        Schema::table('session_recordings', function (Blueprint $table) {
            $table->dropColumn(['start_sent_at', 'provider_ready_at']);
        });
    }
};
