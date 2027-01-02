<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// SCRUM-616: a client covered by their organisation's retainer may choose to pay for one of their therapies themselves
// ("I'll pay for this therapy myself") -- once, and for good (DeclineTherapyOrganizationCoverAction). Null: not chosen.
// Named 01_10 to sort after the latest migration on develop (2027_01_09_000002).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('therapies', function (Blueprint $table) {
            $table->timestamp('organization_cover_declined_at')->nullable();
        });
    }

    // Rolling back forgets every client's choice: their organisation's retainer would cover (and be billed for) those
    // therapies again from the next held session. Don't roll back to undo SCRUM-616 (production checklist).
    public function down(): void
    {
        Schema::table('therapies', function (Blueprint $table) {
            $table->dropColumn('organization_cover_declined_at');
        });
    }
};
