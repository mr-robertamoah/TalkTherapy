<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// SCRUM-558: when a session's end was asked for (HELD_CONFIRMATION -- set on entering it, cleared if it steps back out),
// when its one reminder went out, and when the platform confirmed it because nobody did within the window
// (AutoConfirmSessionEndsAction). Sessions already waiting are dealt with by that job, not here: an old one goes to an
// administrator's review, a recent one gets a fresh window.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sessions', function (Blueprint $table) {
            $table->timestamp('end_requested_at')->nullable()->after('ended_at');
            $table->timestamp('end_reminded_at')->nullable()->after('end_requested_at');
            $table->timestamp('end_auto_confirmed_at')->nullable()->after('end_reminded_at');
            $table->index(['status', 'end_requested_at'], 'sessions_status_end_requested_at_index');
        });
    }

    public function down(): void
    {
        Schema::table('sessions', function (Blueprint $table) {
            // The index first: SQLite can't drop an indexed column.
            $table->dropIndex('sessions_status_end_requested_at_index');
        });

        Schema::table('sessions', function (Blueprint $table) {
            $table->dropColumn(['end_requested_at', 'end_reminded_at', 'end_auto_confirmed_at']);
        });
    }
};
