<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // SCRUM-493 (TT-3.4f, the user's decision D3): who deleted the therapy, written on its recordings in the deletion's
    // own request -- only when that was a participant, never an administrator outside the therapy. A recording kept after
    // the deletion (kept_after_therapy_deletion_at) is listed on "What we hold about you" only for that person. A user id,
    // no foreign key (as admin_delete_requested_by): the record must outlive the account. Nullable, additive.
    public function up(): void
    {
        Schema::table('session_recordings', function (Blueprint $table) {
            $table->unsignedBigInteger('therapy_deleted_by')->nullable()->after('kept_after_therapy_deletion_at');
        });
    }

    public function down(): void
    {
        Schema::table('session_recordings', function (Blueprint $table) {
            $table->dropColumn('therapy_deleted_by');
        });
    }
};
