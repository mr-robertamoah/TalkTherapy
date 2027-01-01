<?php

use App\Models\GroupTherapy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // SCRUM-596: a group paid for once per therapy (PER_THERAPY) is billed to a member's retainer once, on the first held
    // session they are covered for -- not once per session. Those lines name the group here, and a member is billed at
    // most one line per counsellor for it: the database's own guard against two of the group's sessions held at the same
    // moment both billing them. Null on every other line (per-session groups, one-to-one therapies, lines from before).
    public function up(): void
    {
        Schema::table('organization_invoice_lines', function (Blueprint $table) {
            $table->foreignIdFor(GroupTherapy::class, 'per_therapy_group_id')->nullable()->after('user_id')->constrained('group_therapies')->nullOnDelete();
            $table->unique(['per_therapy_group_id', 'user_id', 'counsellor_id'], 'organization_invoice_lines_per_therapy_unique');
        });
    }

    public function down(): void
    {
        Schema::table('organization_invoice_lines', function (Blueprint $table) {
            // The index before its column (SQLite can't drop an indexed column). The unique index starts with the column, so
            // the foreign key is dropped first on MySQL, where it needs an index.
            $table->dropForeign(['per_therapy_group_id']);
            $table->dropUnique('organization_invoice_lines_per_therapy_unique');
            $table->dropColumn('per_therapy_group_id');
        });
    }
};
