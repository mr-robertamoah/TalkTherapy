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
        // SCRUM-541 (P8-1): the share of the counsellor's personal earnings the organisation takes, in basis points
        // (0..10000 = 0%..100%), agreed through the compensation negotiation. Null = no revenue share. Only the terms --
        // nothing reads it to split an earning yet (documentation/provider-organisation-payouts-proposal.md, 4.1).
        Schema::table('organization_counsellor_compensations', function (Blueprint $table) {
            $table->unsignedSmallInteger('revenue_share_bps')->nullable()->after('negotiated_rate_amount');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('organization_counsellor_compensations', function (Blueprint $table) {
            $table->dropColumn('revenue_share_bps');
        });
    }
};
