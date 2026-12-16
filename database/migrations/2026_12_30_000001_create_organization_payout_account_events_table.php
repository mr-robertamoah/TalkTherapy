<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // SCRUM-544 (P8-4): every change to an organisation's payout account -- created, changed, approved, rejected -- with
    // who did it and (for a rejection) why. Mirrors organization_billing_suspension_events: no foreign keys, so the
    // history outlives the organisation, the account row or the person; append-only, refused by the model and by these
    // triggers (MySQL with binlog needs log_bin_trust_function_creators=1). The masked number and bank name are copied
    // on, with Paystack's account name, the revision and the organisation's legal name at that moment, because the account
    // row and the legal name can both change later. Never the full number or the tax number.
    private const MESSAGE = 'organization_payout_account_events is append-only';

    public function up(): void
    {
        // MySQL DDL isn't transactional: only create the table once if the triggers fail on a run.
        if (! Schema::hasTable('organization_payout_account_events')) {
            Schema::create('organization_payout_account_events', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('organization_id')->index();
                $table->string('action', 20);
                $table->text('reason')->nullable();
                $table->unsignedBigInteger('actor_id')->nullable()->index();
                // Snapshots at that moment (the account row and the organisation's legal name both change later).
                $table->unsignedInteger('revision')->nullable();
                $table->string('masked_account_number')->nullable();
                $table->string('bank_name')->nullable();
                $table->string('account_name')->nullable();
                $table->string('legal_name')->nullable();
                $table->timestamp('created_at')->nullable();
            });
        }

        foreach (['UPDATE', 'DELETE'] as $event) {
            $name = 'opae_no_'.strtolower($event);

            DB::unprepared("DROP TRIGGER IF EXISTS {$name}");
            DB::unprepared(match (DB::getDriverName()) {
                'sqlite' => "CREATE TRIGGER {$name} BEFORE {$event} ON organization_payout_account_events BEGIN SELECT RAISE(ABORT, '".self::MESSAGE."'); END;",
                default => "CREATE TRIGGER {$name} BEFORE {$event} ON organization_payout_account_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '".self::MESSAGE."'",
            });
        }
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS opae_no_update');
        DB::unprepared('DROP TRIGGER IF EXISTS opae_no_delete');
        Schema::dropIfExists('organization_payout_account_events');
    }
};
