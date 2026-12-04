<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // SCRUM-491 (TT-3.4d), the consent flow. Both nullable, additive.
    // - consent_expires_at: when a request to record stops waiting for answers (video.recording.consent_window_seconds
    //   after the counsellor asked). Still consenting then, without both agreements, it becomes not_recorded -- the
    //   same outcome at the same time whether someone declined or nobody answered.
    // - consented_at: when the second agreement arrived and the start was queued. A request with it set no longer
    //   expires on consent_expires_at (the start may run just after); one whose start never ran is not_recorded after
    //   video.recording.reconcile_after_minutes.
    public function up(): void
    {
        Schema::table('session_recordings', function (Blueprint $table) {
            $table->timestamp('consent_expires_at')->nullable()->after('status');
            $table->timestamp('consented_at')->nullable()->after('consent_expires_at');
            // The expiry sweep (ExpireSessionRecordingRequestsAction).
            $table->index(['status', 'consent_expires_at']);
        });
    }

    public function down(): void
    {
        Schema::table('session_recordings', function (Blueprint $table) {
            $table->dropIndex(['status', 'consent_expires_at']);
            $table->dropColumn(['consent_expires_at', 'consented_at']);
        });
    }
};
