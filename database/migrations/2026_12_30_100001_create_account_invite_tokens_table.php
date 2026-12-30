<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// SCRUM-574: the `invites` password broker's tokens (config/auth.php) -- an account a super administrator created gets
// a link to set its own password. Kept apart from password_reset_tokens so an invite lasts days (the reset link an hour)
// and asking for a password reset never replaces, or is replaced by, an invite. Same shape as password_reset_tokens: one
// hashed token per address.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_invite_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_invite_tokens');
    }
};
