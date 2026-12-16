<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // SCRUM-545 (P8-5): the organisation payout that claimed (or last claimed) this share -- set with PROCESSING by
    // TriggerOrganizationPayoutAction, and left pointing at a failed payout when the share goes back to PENDING (as
    // counsellor_earnings.counsellor_payout_id is), until a later payout claims it. Existing rows: null (never claimed).
    // Added the same online-safe way as SCRUM-542's revenue_share_organization_id: the column and its index first,
    // then the foreign key with foreign key checks off -- every value is NULL, so there is nothing to validate, and
    // MySQL adds the key in place instead of copying the table with writes blocked.
    public function up(): void
    {
        Schema::table('organization_earnings', function (Blueprint $table) {
            $table->unsignedBigInteger('organization_payout_id')->nullable()->after('status')->index();
        });

        Schema::withoutForeignKeyConstraints(function () {
            Schema::table('organization_earnings', function (Blueprint $table) {
                // Payouts are never deleted: restrict.
                $table->foreign('organization_payout_id')->references('id')->on('organization_payouts')->restrictOnDelete();
            });
        });
    }

    public function down(): void
    {
        Schema::table('organization_earnings', function (Blueprint $table) {
            $table->dropForeign(['organization_payout_id']);
            $table->dropIndex(['organization_payout_id']);
            $table->dropColumn('organization_payout_id');
        });
    }
};
