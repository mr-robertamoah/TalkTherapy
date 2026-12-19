<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // SCRUM-553 (security review M3): every change of an organisation's contact email (organizations.email), with who
    // changed it. Any admin may still change the address, but the previous one and every owner are told, and security
    // notices go to every address the organisation has had in the last 30 days (Organization::recentContactEmails()).
    // No foreign keys; append-only like organization_admin_events (model + triggers; MySQL with binlog needs
    // log_bin_trust_function_creators=1). Creating a table is online on MySQL 8.
    //
    // Also (security review, info): on MySQL both tables take created_at from the database clock -- a BEFORE INSERT
    // trigger never lets a row be dated earlier than now -- so a backdated row can't shorten the 72-hour payout account
    // lock or the 30-day window. (SQLite, used by the tests, can't change NEW in a trigger; the models never
    // mass-assign created_at either.)
    private const TABLE = 'organization_contact_email_events';

    private const INDEX = 'ocee_organization_id_created_at_index';

    private const MESSAGE = 'organization_contact_email_events is append-only';

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            Schema::create(self::TABLE, function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('organization_id');
                $table->unsignedBigInteger('actor_id')->nullable()->index();
                $table->string('from_email')->nullable();
                $table->string('to_email')->nullable();
                $table->timestamp('created_at')->nullable();
            });
        }

        // Named: Laravel's default name is longer than MySQL's 64 characters. Separate, so a run that created the table
        // and then failed still gets its index on the next run.
        if (! Schema::hasIndex(self::TABLE, self::INDEX)) {
            Schema::table(self::TABLE, fn (Blueprint $table) => $table->index(['organization_id', 'created_at'], self::INDEX));
        }

        foreach (['UPDATE', 'DELETE'] as $event) {
            $name = 'ocee_no_'.strtolower($event);

            DB::unprepared("DROP TRIGGER IF EXISTS {$name}");
            DB::unprepared(match (DB::getDriverName()) {
                'sqlite' => "CREATE TRIGGER {$name} BEFORE {$event} ON ".self::TABLE." BEGIN SELECT RAISE(ABORT, '".self::MESSAGE."'); END;",
                default => "CREATE TRIGGER {$name} BEFORE {$event} ON ".self::TABLE." FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '".self::MESSAGE."'",
            });
        }

        // Assumes APP_TIMEZONE=UTC (the default, and production's): the app writes created_at as UTC wall time and
        // compares it with now() in UTC, so the trigger's floor is UTC_TIMESTAMP(). With another app timezone the floor
        // would be off by the offset (a row dated up to that many hours later than meant -- a longer lock, never shorter
        // for a positive offset).
        if (DB::getDriverName() === 'mysql') {
            foreach (['oade_created_at' => 'organization_admin_events', 'ocee_created_at' => self::TABLE] as $name => $table) {
                DB::unprepared("DROP TRIGGER IF EXISTS {$name}");
                DB::unprepared("CREATE TRIGGER {$name} BEFORE INSERT ON {$table} FOR EACH ROW SET NEW.created_at = GREATEST(COALESCE(NEW.created_at, UTC_TIMESTAMP()), UTC_TIMESTAMP())");
            }
        }
    }

    public function down(): void
    {
        foreach (['ocee_no_update', 'ocee_no_delete', 'ocee_created_at', 'oade_created_at'] as $name) {
            DB::unprepared("DROP TRIGGER IF EXISTS {$name}");
        }

        Schema::dropIfExists(self::TABLE);
    }
};
