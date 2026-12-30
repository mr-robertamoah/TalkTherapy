<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// SCRUM-574 (SCRUM-573 M1): one row for each thing a super administrator does through the account-setup tools --
// creating an account, making or verifying a counsellor, linking a guardian, resending an invite
// (AdminAccountSetupEventActionEnum): who did it, to whom, why, from where. Kept indefinitely and append-only -- the
// model refuses updates/deletes and so does the database (same triggers as admin_content_accesses; MySQL with binlog
// needs log_bin_trust_function_creators=1). The administrator is a foreign key (accounts are only ever soft-deleted);
// the rest are ids only, so a counsellor's purge never rewrites the trail.
return new class extends Migration
{
    private const MESSAGE = 'admin_account_setup_events is append-only';

    public function up(): void
    {
        // MySQL DDL isn't transactional: only create the table once if the triggers fail on a run.
        if (! Schema::hasTable('admin_account_setup_events')) {
            Schema::create('admin_account_setup_events', function (Blueprint $table) {
                $table->id();
                $table->foreignId('admin_user_id')->constrained('users')->restrictOnDelete();
                $table->string('action', 30);
                $table->unsignedBigInteger('subject_user_id');
                $table->unsignedBigInteger('related_user_id')->nullable();
                $table->unsignedBigInteger('counsellor_id')->nullable();
                $table->unsignedBigInteger('guardianship_id')->nullable();
                $table->text('reason')->nullable();
                $table->date('old_dob')->nullable();
                $table->date('new_dob')->nullable();
                $table->string('ip', 45)->nullable();
                $table->string('user_agent', 255)->nullable();
                $table->timestamp('created_at')->useCurrent();

                $table->index(['created_at', 'id']);
                $table->index('subject_user_id');
            });
        }

        foreach (['UPDATE', 'DELETE'] as $event) {
            $name = 'aase_no_'.strtolower($event);

            DB::unprepared("DROP TRIGGER IF EXISTS {$name}");
            DB::unprepared(match (DB::getDriverName()) {
                'sqlite' => "CREATE TRIGGER {$name} BEFORE {$event} ON admin_account_setup_events BEGIN SELECT RAISE(ABORT, '".self::MESSAGE."'); END;",
                default => "CREATE TRIGGER {$name} BEFORE {$event} ON admin_account_setup_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '".self::MESSAGE."'",
            });
        }
    }

    // Rolling this back destroys the record of every account an administrator set up. Refused in production -- once
    // the account-setup tools have been used there, never roll back past this migration.
    public function down(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('admin_account_setup_events is the account-setup audit log and is never dropped in production.');
        }

        DB::unprepared('DROP TRIGGER IF EXISTS aase_no_update');
        DB::unprepared('DROP TRIGGER IF EXISTS aase_no_delete');
        Schema::dropIfExists('admin_account_setup_events');
    }
};
