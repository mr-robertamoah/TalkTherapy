<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // SCRUM-519: an organisation's owner or admin can end a membership or a counsellor's affiliation -- when, who
    // and their (optional) reason are kept on the row. Additive and nullable: no existing row has been ended this way.
    // The admin's id is indexed but not a foreign key, as billing_suspension_lifted_by_id (an admin account closed
    // later must not block or cascade into this record).
    public function up(): void
    {
        foreach (['organization_members', 'organization_counsellors'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->timestamp('ended_at')->nullable();
                $table->unsignedBigInteger('ended_by_id')->nullable()->index();
                $table->text('end_reason')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['organization_members', 'organization_counsellors'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropIndex(['ended_by_id']);
                $table->dropColumn(['ended_at', 'ended_by_id', 'end_reason']);
            });
        }
    }
};
