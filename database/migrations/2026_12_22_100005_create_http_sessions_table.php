<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// SCRUM-504 (T10): the database session driver's table (Laravel's schema). Named http_sessions, not
// Laravel's default "sessions", which is the therapy sessions table (2024_03_25_082120). The name is
// fixed here rather than read from config('session.table'), so a changed SESSION_TABLE can never make
// this migration -- or its rollback -- touch another table.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('http_sessions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->foreignId('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('http_sessions');
    }
};
