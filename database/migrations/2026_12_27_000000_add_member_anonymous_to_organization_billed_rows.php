<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // SCRUM-535 (security S-M1): whether the member was anonymous in what a row paid for, AS IT WAS when the row was
    // written -- an anonymous therapy, an anonymous group, or a group they had joined anonymously. A therapy made
    // non-anonymous later, or a group left anonymously and rejoined under their name, must not name them on the rows
    // from before (the pattern of SCRUM-73's messages.sender_anonymous). Set by ChargeOrganizationForModelAction and
    // RecordOrganizationInvoiceLineForSessionAction. Defaults to true, so every existing row -- whose anonymity at the
    // time we can't know -- and any row written without it fails closed: never named.
    public function up(): void
    {
        foreach (['transactions', 'organization_invoice_lines'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->boolean('member_anonymous')->default(true);
            });
        }
    }

    public function down(): void
    {
        foreach (['transactions', 'organization_invoice_lines'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropColumn('member_anonymous');
            });
        }
    }
};
