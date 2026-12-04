<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // SCRUM-491 (TT-3.4d, security review L3): a per-session counter, raised (atomically, by the database) every time
    // the session's public recording status changes. Sent with each video-session.recording-changed broadcast and the
    // join payload, so a browser can drop a broadcast that arrives after a newer state (queued broadcasts can be
    // delivered out of order). Added last with a constant default, so MySQL 8 adds it instantly (no table copy).
    public function up(): void
    {
        Schema::table('sessions', function (Blueprint $table) {
            $table->unsignedBigInteger('recording_status_version')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('sessions', function (Blueprint $table) {
            $table->dropColumn('recording_status_version');
        });
    }
};
