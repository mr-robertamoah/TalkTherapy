<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // SCRUM-497: the grant an automatic rejoin carried this one forward from (CarryForwardSpeakingGrantAction), so a
    // floor kept across several rejoins traces back to the counsellor's original grant. Null for a grant a counsellor
    // gave. Short constraint name: the generated one passes MySQL's 64-character limit. An audit link only, so it is
    // nulled rather than blocking if the grant it points at is ever deleted (grants are append-only today).
    public function up(): void
    {
        Schema::table('video_session_speaking_grants', function (Blueprint $table) {
            $table->foreignId('carried_from_grant_id')->nullable()->after('video_session_participant_id')
                ->constrained('video_session_speaking_grants', indexName: 'vssg_carried_from_fk')->nullOnDelete();
        });
    }

    public function down(): void
    {
        // SQLite (tests) can't drop a foreign key by name, only by its columns; MySQL needs the explicit name.
        Schema::table('video_session_speaking_grants', function (Blueprint $table) {
            $table->dropForeign(Schema::getConnection()->getDriverName() === 'sqlite' ? ['carried_from_grant_id'] : 'vssg_carried_from_fk');
            $table->dropColumn('carried_from_grant_id');
        });
    }
};
