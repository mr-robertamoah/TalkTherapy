<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// SCRUM-586: each time someone agreed to the Terms of service -- which version, and when. Append-only (the model refuses
// changes). No network address or device: the account, the version and the time are what the record needs (privacy
// minimisation; the decision log). Kept when an account is closed and its personal details erased -- it names nobody by
// itself; removed only with the account's row.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('terms_acceptances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('version', 32);
            $table->timestamp('accepted_at');

            // Agreeing to the same version twice (two tabs, a double click) records it once.
            $table->unique(['user_id', 'version']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('terms_acceptances');
    }
};
