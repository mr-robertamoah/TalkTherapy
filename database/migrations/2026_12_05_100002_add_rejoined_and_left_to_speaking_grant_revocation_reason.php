<?php

use App\Enums\SpeakingPermissionRevocationReasonEnum;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // SCRUM-497: a grant closed because an automatic rejoin carried the floor to the new join row (REJOINED), or because
    // its holder left the call (LEFT).
    public function up(): void
    {
        Schema::table('video_session_speaking_grants', function (Blueprint $table) {
            $table->enum('revocation_reason', SpeakingPermissionRevocationReasonEnum::values())->nullable()->change();
        });
    }

    public function down(): void
    {
        // The nearest older reason: closed on purpose, not by the idle sweep, a removal or a guardian.
        DB::table('video_session_speaking_grants')->whereIn('revocation_reason', ['REJOINED', 'LEFT'])->update(['revocation_reason' => 'MANUAL']);

        Schema::table('video_session_speaking_grants', function (Blueprint $table) {
            $table->enum('revocation_reason', ['MANUAL', 'IDLE_AUTO_EXPIRY', 'PARTICIPANT_REMOVED', 'GUARDIAN_CONSENT'])->nullable()->change();
        });
    }
};
