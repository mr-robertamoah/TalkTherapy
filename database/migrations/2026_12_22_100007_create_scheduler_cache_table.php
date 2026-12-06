<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// SCRUM-504 (T10): the scheduler's shared store (config/cache.php 'scheduler_database'), in its own
// tables so the deploy's `cache:clear` on the default store leaves its once-only keys, its
// onOneServer()/withoutOverlapping() and VideoJoinLock locks, and the maintenance flag alone.
// Same schema as the cache tables.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('scheduler_cache', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->mediumText('value');
            $table->bigInteger('expiration')->index();
        });

        Schema::create('scheduler_cache_locks', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->string('owner');
            $table->bigInteger('expiration')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scheduler_cache_locks');
        Schema::dropIfExists('scheduler_cache');
    }
};
