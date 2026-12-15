<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Bugfix (2026-12-14, security review): when ProcessCounsellorPayoutJob first called Paystack for this payout --
    // written and committed just before the call, so any later run knows the transfer may already exist, whatever
    // the queue's attempt count says (a fresh dispatch or queue:retry resets that). Additive and nullable, no
    // backfill: an existing row's null reads as "never sent", the same as the job assumed before this column existed
    // -- see documentation/decision-log.md (2026-12-14) for why that is safe and what to check before deploying.
    public function up(): void
    {
        Schema::table('counsellor_payouts', function (Blueprint $table) {
            $table->timestamp('send_attempted_at')->nullable()->after('transfer_code');
        });
    }

    public function down(): void
    {
        Schema::table('counsellor_payouts', function (Blueprint $table) {
            $table->dropColumn('send_attempted_at');
        });
    }
};
