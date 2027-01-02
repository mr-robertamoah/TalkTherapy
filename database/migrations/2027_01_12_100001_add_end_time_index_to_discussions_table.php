<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// The every-minute discussion.started sweep (BroadcastStartedSessionsAndDiscussionsAction) reads only discussions not
// yet past their end, by end time -- as it does sessions (2026_12_08_100000).
return new class extends Migration
{
    // Guarded both ways, so a re-run (or a rollback after a partial run) does nothing rather than fail.
    public function up(): void
    {
        if (Schema::hasIndex('discussions', ['end_time'])) {
            return;
        }

        Schema::table('discussions', function (Blueprint $table) {
            $table->index('end_time');
        });
    }

    public function down(): void
    {
        if (! Schema::hasIndex('discussions', ['end_time'])) {
            return;
        }

        Schema::table('discussions', function (Blueprint $table) {
            $table->dropIndex(['end_time']);
        });
    }
};
