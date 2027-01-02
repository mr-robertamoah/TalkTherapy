<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// SCRUM-624 (SCRUM-593 M6): when a minor last asked their guardians to pay for one thing (a 1:1 therapy, a group place or
// a session) -- one row per ward and thing, its time moved on each new ask. It holds the "asked" state across reloads and
// the once-a-day limit (AskGuardiansToPayAction). No words, only ids and a time.
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('guardian_payment_asks')) {
            return;
        }

        Schema::create('guardian_payment_asks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ward_id')->constrained('users')->cascadeOnDelete();
            // 'therapy', 'group_therapy' or 'session' (the pay card's subject), and its id.
            $table->string('payable_type', 20);
            $table->unsignedBigInteger('payable_id');
            $table->timestamp('asked_at');
            $table->timestamps();

            $table->unique(['ward_id', 'payable_type', 'payable_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('guardian_payment_asks');
    }
};
