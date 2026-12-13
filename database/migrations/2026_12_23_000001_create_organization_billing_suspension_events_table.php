<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // SCRUM-513 (security review L1): every billing suspension of an organisation and every lift, with the reason and
    // who did it (actor_id null when nobody in particular did -- a failed settlement suspends it). Written only by
    // Organization::suspendBilling() / resumeBilling(); the organisation's billing_suspension_lifted_* columns stay as the
    // denormalised "last lift".
    //
    // No foreign keys, so the history outlives what it's about -- an organisation or an administrator deleted later.
    // (A foreign-key action would also be an UPDATE/DELETE the append-only triggers below refuse on SQLite.)
    //
    // Append-only: the model refuses updates and deletes, and so does the database (the same triggers as
    // platform_fee_waiver_events; MySQL with binlog needs log_bin_trust_function_creators=1).
    private const MESSAGE = 'organization_billing_suspension_events is append-only';

    public function up(): void
    {
        // MySQL DDL isn't transactional: only create the table once if the triggers fail on a run.
        if (! Schema::hasTable('organization_billing_suspension_events')) {
            Schema::create('organization_billing_suspension_events', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('organization_id')->index();
                $table->string('action', 20);
                $table->text('reason')->nullable();
                $table->unsignedBigInteger('actor_id')->nullable()->index();
                $table->timestamp('created_at')->nullable();
            });
        }

        foreach (['UPDATE', 'DELETE'] as $event) {
            $name = 'obse_no_'.strtolower($event);

            DB::unprepared("DROP TRIGGER IF EXISTS {$name}");
            DB::unprepared(match (DB::getDriverName()) {
                'sqlite' => "CREATE TRIGGER {$name} BEFORE {$event} ON organization_billing_suspension_events BEGIN SELECT RAISE(ABORT, '".self::MESSAGE."'); END;",
                default => "CREATE TRIGGER {$name} BEFORE {$event} ON organization_billing_suspension_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '".self::MESSAGE."'",
            });
        }
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS obse_no_update');
        DB::unprepared('DROP TRIGGER IF EXISTS obse_no_delete');
        Schema::dropIfExists('organization_billing_suspension_events');
    }
};
