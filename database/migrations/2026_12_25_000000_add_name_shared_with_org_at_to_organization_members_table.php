<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // SCRUM-535 (P7): a member's consent to be named on what their organisation pays for (its reconciliation page,
    // CSVs and invoice PDFs) -- when they gave it, or null (the default: never named). Additive and nullable: every
    // existing membership starts without consent, which is today's behaviour.
    public function up(): void
    {
        Schema::table('organization_members', function (Blueprint $table) {
            $table->timestamp('name_shared_with_org_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('organization_members', function (Blueprint $table) {
            $table->dropColumn('name_shared_with_org_at');
        });
    }
};
