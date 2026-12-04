<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // SCRUM-489 (TT-3.4b): one row per recording attempt in a video session (App\Enums\SessionRecordingStatusEnum).
    // A deleted recording keeps its row as a tombstone (status DELETED, deleted_at, deletion_reason) -- the model does
    // not use SoftDeletes, so it stays visible to every query. Foreign keys restrict, as video_sessions' own do:
    // sessions and video sessions are never hard-deleted, and a recording row must never vanish with them.
    //
    // At most one recording in progress per video session, enforced by the database: active_video_session_id is the
    // video session's id while the status is non-terminal and NULL otherwise, under a unique index (NULLs never
    // collide on MySQL or SQLite). A stored generated column, not a partial index, because MySQL 8 has no partial
    // indexes. Its status list is fixed here on purpose and must match SessionRecordingStatusEnum::nonTerminal() --
    // a new non-terminal status needs a migration that redefines the column.
    public function up(): void
    {
        Schema::create('session_recordings', function (Blueprint $table) {
            $table->id();
            // Must stay restrict: MySQL refuses ON DELETE/UPDATE CASCADE or SET NULL on a base column of a stored
            // generated column (active_video_session_id below).
            $table->foreignId('video_session_id')->constrained();
            // Denormalised from video_sessions, for per-session lookups (consents, playback lists, erasure).
            $table->foreignId('session_id')->constrained();
            $table->foreignId('requested_by_user_id')->constrained('users');
            $table->string('status', 20);
            // As video_sessions.provider: recorded per row, so a later provider switch can't misdirect a delete.
            $table->string('provider');
            $table->string('provider_recording_id')->nullable();
            // Our own instanceId sent with the provider's start call (the SCRUM-488 spike): any recording the provider
            // reports without one we hold is stopped and deleted.
            $table->uuid('provider_instance_id')->nullable()->unique();
            // Where our copy lives (the session_recordings disk), once copied in.
            $table->string('disk')->nullable();
            $table->string('path')->nullable();
            $table->unsignedInteger('duration_seconds')->nullable();
            $table->timestamp('stop_requested_at')->nullable();
            $table->timestamp('available_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('deleted_at')->nullable();
            $table->string('deletion_reason', 30)->nullable();
            $table->timestamp('provider_deleted_at')->nullable();
            $table->timestamps();

            $table->unsignedBigInteger('active_video_session_id')->nullable()->storedAs(
                "CASE WHEN status IN ('REQUESTED', 'CONSENTING', 'STARTING', 'RECORDING', 'STOPPING', 'PROCESSING') THEN video_session_id ELSE NULL END"
            );
            $table->unique('active_video_session_id');

            $table->index('provider_recording_id');
            // The retention sweep (TT-3.4f).
            $table->index(['status', 'expires_at']);
        });

        // Security review: only known statuses, so a typo can't make a row silently "terminal" and slip past the
        // unique index. MySQL 8.0.16+ enforces CHECK; SQLite can't add one after CREATE TABLE (the tests run there),
        // so it's MySQL only. Like the CASE list above, it must list every SessionRecordingStatusEnum value.
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE session_recordings ADD CONSTRAINT session_recordings_status_check CHECK (status IN ('REQUESTED', 'CONSENTING', 'STARTING', 'RECORDING', 'STOPPING', 'PROCESSING', 'AVAILABLE', 'DELETED', 'NOT_RECORDED', 'FAILED'))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('session_recordings');
    }
};
