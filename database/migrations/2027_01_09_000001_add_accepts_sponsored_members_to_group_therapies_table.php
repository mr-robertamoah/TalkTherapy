<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // SCRUM-595: whether a group accepts members whose organisation pays for their place -- its creator's one-off choice
    // (on the create form, or once on the group's page for a group made before this). Null: not chosen yet, which counts
    // as "not accepted". Once set it never changes (DecideGroupSponsoredMembersAction), so a member an organisation
    // covers never suddenly has to pay for themselves. decided_at records when it was chosen. Never roll this back: it
    // erases every creator's one-off choice (production checklist).
    public function up(): void
    {
        Schema::table('group_therapies', function (Blueprint $table) {
            $table->boolean('accepts_sponsored_members')->nullable()->after('payment_data');
            $table->timestamp('sponsored_members_decided_at')->nullable()->after('accepts_sponsored_members');
        });
    }

    public function down(): void
    {
        Schema::table('group_therapies', function (Blueprint $table) {
            $table->dropColumn(['accepts_sponsored_members', 'sponsored_members_decided_at']);
        });
    }
};
