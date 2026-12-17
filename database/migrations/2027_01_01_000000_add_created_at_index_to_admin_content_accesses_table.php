<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// SCRUM-555 (review): the admin read log is paged newest first and filtered by day (AdminContentAccessController).
// The table is append-only and only grows; its one date index leads with admin_user_id, so a date range over every
// administrator scanned by id. (created_at, id) serves the range and the order (created_at desc, id desc).
// Adding a secondary index is an online, in-place operation on MySQL 8 (reads and writes continue; the append-only
// triggers are untouched).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('admin_content_accesses', function (Blueprint $table) {
            $table->index(['created_at', 'id'], 'admin_content_accesses_created_at_id_index');
        });
    }

    public function down(): void
    {
        Schema::table('admin_content_accesses', function (Blueprint $table) {
            $table->dropIndex('admin_content_accesses_created_at_id_index');
        });
    }
};
