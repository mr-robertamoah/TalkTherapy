<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // SCRUM-513: the last time an administrator lifted the organisation's billing suspension -- when, who, and their
        // (required) reason. resumeBilling() clears the suspension's own reason, so this is what keeps the decision on
        // record. Additive and nullable: existing rows have never been lifted (or were lifted before it was recorded).
        // The admin's id is indexed but not a foreign key: on SQLite, adding a constraint rebuilds the table, which
        // drops the organizations CHECK (is_provider OR is_consumer) that can only be declared inline there.
        Schema::table('organizations', function (Blueprint $table) {
            $table->timestamp('billing_suspension_lifted_at')->nullable();
            $table->unsignedBigInteger('billing_suspension_lifted_by_id')->nullable()->index();
            $table->text('billing_suspension_lift_reason')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->dropIndex(['billing_suspension_lifted_by_id']);
            $table->dropColumn(['billing_suspension_lifted_at', 'billing_suspension_lifted_by_id', 'billing_suspension_lift_reason']);
        });
    }
};
