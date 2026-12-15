<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // SCRUM-542 (P8-2): the share of this earning a provider organisation took under its revenue-share terms, in minor
    // units, and which organisation took it (null: none). The invariant becomes
    // gross_amount = fee_amount + organization_share_amount + net_amount. The organisation's own claim, with its own
    // status, is the matching organization_earnings row. Existing rows: no share (0, null) -- exactly what they paid.
    // Named revenue_share_organization_id, not organization_id: on the money path that means the organisation that PAID
    // (transactions.organization_id); this one is paid. Organisations are only soft-deleted (restrictOnDelete).
    public function up(): void
    {
        Schema::table('counsellor_earnings', function (Blueprint $table) {
            $table->unsignedBigInteger('organization_share_amount')->default(0)->after('waived_fee_amount');
            $table->unsignedBigInteger('revenue_share_organization_id')->nullable()->after('organization_share_amount')->index();
        });

        // The foreign key separately, with foreign key checks off: every value is NULL at this point, so there is nothing
        // to validate, and with checks off MySQL adds the key in place (metadata only) instead of copying the whole table
        // with writes blocked (tested on MySQL 8.0.46: 0.02 s, against an 8 s blocking COPY at 250,000 rows).
        Schema::withoutForeignKeyConstraints(function () {
            Schema::table('counsellor_earnings', function (Blueprint $table) {
                $table->foreign('revenue_share_organization_id')->references('id')->on('organizations')->restrictOnDelete();
            });
        });
    }

    public function down(): void
    {
        Schema::table('counsellor_earnings', function (Blueprint $table) {
            $table->dropForeign(['revenue_share_organization_id']);
            $table->dropIndex(['revenue_share_organization_id']);
            $table->dropColumn(['revenue_share_organization_id', 'organization_share_amount']);
        });
    }
};
