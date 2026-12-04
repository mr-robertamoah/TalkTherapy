<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // SCRUM-491 (TT-3.4d, the user's decisions 2026-12-04), all nullable, additive -- what the recording reconciler
    // needs to finish a deletion later the way it was decided at the time:
    // - kept_after_therapy_deletion_at: the therapy was deleted while a session of it had an open complaint, so its
    //   recordings were kept (expiry brought forward to video.recording.deleted_therapy_retention_days) instead of
    //   deleted. The reconciler leaves them to that expiry rather than deleting them as "a deleted therapy's" the moment
    //   the complaint closes.
    // - admin_delete_requested_at / admin_delete_requested_by: an administrator deleting the therapy asked for its
    //   recordings to go now (security review M2). Set in the deletion's own request, so the reconciler deletes them
    //   (admin_deleted, ignoring any complaint) even if the queued delete never runs. A user id, no foreign key: the
    //   record must outlive the account.
    // - withdrawal_pending_at: someone other than the client withdrew while a complaint held the session, so the
    //   recording was stopped and kept; the reconciler deletes it (consent_withdrawn) once nothing holds it.
    public function up(): void
    {
        Schema::table('session_recordings', function (Blueprint $table) {
            $table->timestamp('kept_after_therapy_deletion_at')->nullable()->after('expires_at');
            $table->timestamp('admin_delete_requested_at')->nullable()->after('kept_after_therapy_deletion_at');
            $table->unsignedBigInteger('admin_delete_requested_by')->nullable()->after('admin_delete_requested_at');
            $table->timestamp('withdrawal_pending_at')->nullable()->after('admin_delete_requested_by');
        });
    }

    public function down(): void
    {
        Schema::table('session_recordings', function (Blueprint $table) {
            $table->dropColumn(['kept_after_therapy_deletion_at', 'admin_delete_requested_at', 'admin_delete_requested_by', 'withdrawal_pending_at']);
        });
    }
};
