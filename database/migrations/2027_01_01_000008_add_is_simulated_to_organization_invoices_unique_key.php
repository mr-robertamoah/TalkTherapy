<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// SCRUM-561 (TT-7.12): an organisation's billing period is its OrganizationInvoice, one per (organisation, currency,
// period). A period may now have a real invoice and a simulated one side by side -- e.g. a session of a therapy started
// while payments were simulated, held after the switch went off, goes on the period's simulated invoice, so no invoice
// ever mixes real and simulated lines. So is_simulated joins the unique key.
//
// The new key is added before the old one is dropped (and the reverse going down): organization_id's foreign key always
// has an index starting with it on MySQL. Going down fails if a period has both a real and a simulated invoice --
// delete the simulated ones first.
return new class extends Migration
{
    private const TABLE = 'organization_invoices';

    private const OLD = 'organization_invoices_org_currency_period_unique';

    private const NEW = 'organization_invoices_org_currency_period_simulated_unique';

    public function up(): void
    {
        $this->addUnique(self::NEW, ['organization_id', 'currency', 'period_start', 'is_simulated']);
        $this->dropUnique(self::OLD);
    }

    public function down(): void
    {
        $this->addUnique(self::OLD, ['organization_id', 'currency', 'period_start']);
        $this->dropUnique(self::NEW);
    }

    // Each statement skipped when already done, so a run that failed partway can be finished or undone.
    private function addUnique(string $name, array $columns): void
    {
        if (! Schema::hasIndex(self::TABLE, $name)) {
            Schema::table(self::TABLE, fn (Blueprint $table) => $table->unique($columns, $name));
        }
    }

    private function dropUnique(string $name): void
    {
        if (Schema::hasIndex(self::TABLE, $name)) {
            Schema::table(self::TABLE, fn (Blueprint $table) => $table->dropUnique($name));
        }
    }
};
