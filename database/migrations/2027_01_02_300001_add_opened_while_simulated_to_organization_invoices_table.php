<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// SCRUM-566 (SCRUM-561 M4): a simulated retainer invoice whose billing period OPENED while payments were simulated --
// the period's first invoice, made while the switch was on. After the switch goes off, the rest of such a period stays
// free: every session goes on this invoice (RecordOrganizationInvoiceLineForSessionAction). A simulated invoice made
// for a therapy started while simulated, after the switch is off, or after the period already had a real invoice,
// doesn't carry it, so it never pulls real sessions onto it. False on every existing row. A boolean with a default
// added last: an INSTANT change on MySQL 8. Safe to re-run; reversible.
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('organization_invoices', 'opened_while_simulated')) {
            Schema::table('organization_invoices', fn (Blueprint $table) => $table->boolean('opened_while_simulated')->default(false));
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('organization_invoices', 'opened_while_simulated')) {
            Schema::table('organization_invoices', fn (Blueprint $table) => $table->dropColumn('opened_while_simulated'));
        }
    }
};
