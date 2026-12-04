<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // SCRUM-491 (TT-3.4d, the user's decision 2026-12-04): when a therapy is deleted while a session of it has an open
    // complaint, that session's recordings are kept (expiry shortened to video.recording.deleted_therapy_retention_days)
    // instead of being deleted at once. This marks them, so the reconciler leaves them to their expiry rather than
    // deleting them as "a deleted therapy's" the moment the complaint closes. Nullable, additive.
    public function up(): void
    {
        Schema::table('session_recordings', function (Blueprint $table) {
            $table->timestamp('kept_after_therapy_deletion_at')->nullable()->after('expires_at');
        });
    }

    public function down(): void
    {
        Schema::table('session_recordings', function (Blueprint $table) {
            $table->dropColumn('kept_after_therapy_deletion_at');
        });
    }
};
