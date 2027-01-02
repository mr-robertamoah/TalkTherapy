<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// A therapy page no longer registers that it is waiting for its session to start: the scheduler announces every
// session as it becomes active (BroadcastStartedSessionsAndDiscussionsAction). The rows were only ever kept for a
// minute, so nothing is lost.
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('alerts');
    }

    public function down(): void
    {
        if (Schema::hasTable('alerts')) {
            return;
        }

        Schema::create('alerts', function (Blueprint $table) {
            $table->id();
            $table->nullableMorphs('alertable');
            $table->foreignId('user_id');
            $table->enum('status', ['WAITING', 'ALERT', 'ALERT_NOT']);
            $table->timestamps();
        });
    }
};
