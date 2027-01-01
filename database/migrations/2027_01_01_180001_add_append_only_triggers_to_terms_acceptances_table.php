<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // SCRUM-586 (security review): terms_acceptances is append-only in the model (TermsAcceptance uses AppendOnly) and, with
    // these, in the database -- the same triggers as counsellor_recognition_events; MySQL with binlog needs
    // log_bin_trust_function_creators=1.
    //
    // MySQL doesn't fire triggers for foreign-key actions, so deleting a user's row still removes their agreements
    // (cascade). SQLite does fire them, so there a cascade onto these rows is refused (no code hard-deletes a user).
    private const MESSAGE = 'terms_acceptances is append-only';

    public function up(): void
    {
        foreach (['UPDATE', 'DELETE'] as $event) {
            $name = 'ta_no_'.strtolower($event);

            DB::unprepared("DROP TRIGGER IF EXISTS {$name}");
            DB::unprepared(match (DB::getDriverName()) {
                'sqlite' => "CREATE TRIGGER {$name} BEFORE {$event} ON terms_acceptances BEGIN SELECT RAISE(ABORT, '".self::MESSAGE."'); END;",
                default => "CREATE TRIGGER {$name} BEFORE {$event} ON terms_acceptances FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '".self::MESSAGE."'",
            });
        }
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS ta_no_update');
        DB::unprepared('DROP TRIGGER IF EXISTS ta_no_delete');
    }
};
