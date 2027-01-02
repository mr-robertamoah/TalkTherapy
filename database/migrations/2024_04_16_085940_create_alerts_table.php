<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('alerts', function (Blueprint $table) {
            $table->id();
            $table->nullableMorphs('alertable');
            $table->foreignIdFor(User::class);
            // The enum's values inline: AlertStatusEnum was removed with alerts (dropped by 2027_01_12_100000).
            $table->enum('status', ['WAITING', 'ALERT', 'ALERT_NOT']);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('alerts');
    }
};
