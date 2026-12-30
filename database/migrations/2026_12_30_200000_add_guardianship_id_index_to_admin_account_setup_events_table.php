<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// SCRUM-577 (SCRUM-573 M4): Admin > People > Guardianships asks, for each row, whether an account-setup log row points at
// the guardianship ("Made by: Administration"). An index only -- the table's append-only triggers are about UPDATE and
// DELETE of rows, not its schema.
return new class extends Migration
{
    private const INDEX = 'admin_account_setup_events_guardianship_id_index';

    public function up(): void
    {
        // MySQL DDL isn't transactional: only add it once if a run stops part-way.
        if (! Schema::hasIndex('admin_account_setup_events', self::INDEX)) {
            Schema::table('admin_account_setup_events', fn (Blueprint $table) => $table->index('guardianship_id', self::INDEX));
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('admin_account_setup_events', self::INDEX)) {
            Schema::table('admin_account_setup_events', fn (Blueprint $table) => $table->dropIndex(self::INDEX));
        }
    }
};
