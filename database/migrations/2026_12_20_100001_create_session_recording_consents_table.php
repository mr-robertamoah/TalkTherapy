<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// SCRUM-489 (TT-3.4b): each person's answers about recording a session, one row per answer (agree, or withdraw), with
// the version of the consent wording they were shown. Deliberately not video_consents (a guardian's consent for a
// minor's video, polymorphic, with WATCH/SPEAK levels). A person's current answer is their latest row
// (by id -- SessionRecordingConsent::currentFor; written only through SessionRecordingConsent::record). session_recording_id is the recording the answer was given for, where one
// exists. Append-only -- the model refuses updates/deletes and so does the database (the admin_content_accesses
// triggers; MySQL with binlog needs log_bin_trust_function_creators=1). Foreign keys restrict, so no foreign-key action
// ever rewrites a row (SQLite would fire the triggers on one).
return new class extends Migration
{
    private const MESSAGE = 'session_recording_consents is append-only';

    public function up(): void
    {
        // MySQL DDL isn't transactional: if the triggers below failed, the table already exists on the re-run.
        if (! Schema::hasTable('session_recording_consents')) {
            Schema::create('session_recording_consents', function (Blueprint $table) {
                $table->id();
                $table->foreignId('session_id')->constrained();
                $table->foreignId('session_recording_id')->nullable()->constrained();
                $table->foreignId('user_id')->constrained();
                $table->string('decision', 20);
                $table->string('wording_version', 40);
                $table->timestamp('created_at')->useCurrent();

                // A person's latest answer is their highest id (insert order), never created_at.
                $table->index(['session_id', 'user_id', 'id'], 'src_session_user_latest_index');
            });
        }

        foreach (['UPDATE', 'DELETE'] as $event) {
            $name = 'src_no_'.strtolower($event);

            DB::unprepared("DROP TRIGGER IF EXISTS {$name}");
            DB::unprepared(match (DB::getDriverName()) {
                'sqlite' => "CREATE TRIGGER {$name} BEFORE {$event} ON session_recording_consents BEGIN SELECT RAISE(ABORT, '".self::MESSAGE."'); END;",
                default => "CREATE TRIGGER {$name} BEFORE {$event} ON session_recording_consents FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '".self::MESSAGE."'",
            });
        }
    }

    // Security review: rolling this back destroys the consent trail for every recording. Refused in production --
    // once recording has been live, never roll back past this migration.
    public function down(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('session_recording_consents is the recording consent record and is never dropped in production.');
        }

        DB::unprepared('DROP TRIGGER IF EXISTS src_no_update');
        DB::unprepared('DROP TRIGGER IF EXISTS src_no_delete');
        Schema::dropIfExists('session_recording_consents');
    }
};
