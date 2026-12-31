<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// SCRUM-558: a session whose end an administrator has to decide -- someone said something is wrong with it (disputed),
// the therapy can't go on (cannot_proceed: its counsellor is suspended, or its minor client is paused), whoever asked to
// end it, or everyone who could confirm it, is gone (party_gone), or it was already waiting long before this shipped (backlog). Never auto-confirmed while
// open. An administrator not involved in it decides: held, or abandoned (SCRUM-558 M5).
// open_session_id is the session's id while the review is open and null once closed -- unique, so a session has at most
// one open review, enforced by the database too (the safety_flags open_client_key pattern); SendSessionEndToReviewAction
// also checks under the session's row lock.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('session_end_reviews', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            // A session removed from the database for good leaves its review history (the session id is cleared).
            $table->foreignId('session_id')->nullable()->constrained('sessions')->nullOnDelete();
            $table->unsignedBigInteger('open_session_id')->nullable()->unique();
            $table->string('reason', 20);
            $table->nullableMorphs('raised_by');
            $table->text('note')->nullable();
            // open, decided or superseded (closed undecided: the session stopped waiting, or was deleted).
            $table->string('status', 10)->default('open');
            $table->string('decision', 10)->nullable();
            $table->foreignId('decided_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('decision_reason')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('session_end_reviews');
    }
};
