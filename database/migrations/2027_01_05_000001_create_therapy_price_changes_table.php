<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// SCRUM-592: a record of every change to a therapy's or group's price (who, when, old -> new). Prices lock once anyone
// has paid or a session has been held (EnsureTherapyPriceCanChangeAction), so these are the changes made before that.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('therapy_price_changes', function (Blueprint $table) {
            $table->id();
            $table->morphs('for');
            $table->foreignId('changed_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->json('old');
            $table->json('new');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('therapy_price_changes');
    }
};
