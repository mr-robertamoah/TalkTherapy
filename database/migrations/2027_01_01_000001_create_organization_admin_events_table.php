<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // SCRUM-553: every change to who runs an organisation -- an owner or admin added, removed, or their role changed --
    // with who did it. Before this there was no history (organization_admins is a pivot, changed in place), so the
    // record starts with this migration; nothing is backfilled. Read by the payout-account review (roster changes in the
    // last 7 days) and by EnsureCanSetOrganizationPayoutAccountAction (no payout account change for 72 hours after an
    // owner or admin was removed or demoted). Mirrors organization_payout_account_events: no foreign keys, so the
    // history outlives the organisation or the people; append-only, refused by the model and by these triggers (MySQL
    // with binlog needs log_bin_trust_function_creators=1). Creating a new table is online on MySQL 8.
    private const MESSAGE = 'organization_admin_events is append-only';

    public function up(): void
    {
        // MySQL DDL isn't transactional: only create the table once if the triggers fail on a run.
        if (! Schema::hasTable('organization_admin_events')) {
            Schema::create('organization_admin_events', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('organization_id');
                // added | removed | role_changed
                $table->string('action', 20);
                // Whose role it was.
                $table->unsignedBigInteger('user_id')->nullable()->index();
                $table->unsignedBigInteger('actor_id')->nullable()->index();
                // OWNER | ADMIN -- the role before (removed, role_changed) and after (added, role_changed).
                $table->string('from_role', 10)->nullable();
                $table->string('to_role', 10)->nullable();
                $table->timestamp('created_at')->nullable();

                $table->index(['organization_id', 'created_at']);
            });
        }

        foreach (['UPDATE', 'DELETE'] as $event) {
            $name = 'oade_no_'.strtolower($event);

            DB::unprepared("DROP TRIGGER IF EXISTS {$name}");
            DB::unprepared(match (DB::getDriverName()) {
                'sqlite' => "CREATE TRIGGER {$name} BEFORE {$event} ON organization_admin_events BEGIN SELECT RAISE(ABORT, '".self::MESSAGE."'); END;",
                default => "CREATE TRIGGER {$name} BEFORE {$event} ON organization_admin_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '".self::MESSAGE."'",
            });
        }
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS oade_no_update');
        DB::unprepared('DROP TRIGGER IF EXISTS oade_no_delete');
        Schema::dropIfExists('organization_admin_events');
    }
};
