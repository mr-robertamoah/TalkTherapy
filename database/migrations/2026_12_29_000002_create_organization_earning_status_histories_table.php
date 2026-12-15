<?php

use App\Enums\OrganizationEarningStatusEnum;
use App\Enums\OrganizationEarningStatusSourceEnum;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // SCRUM-542 (P8-2): every status change of an organisation earning is its own row -- the
    // counsellor_earning_status_histories shape, plus who did it (actor_id: null for the system).
    public function up(): void
    {
        Schema::create('organization_earning_status_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_earning_id')
                ->constrained(indexName: 'org_earning_status_history_earning_id_fk')
                ->cascadeOnDelete();
            $table->enum('status', OrganizationEarningStatusEnum::values());
            $table->enum('source', OrganizationEarningStatusSourceEnum::values());
            $table->text('message')->nullable();
            $table->foreignId('actor_id')->nullable()
                ->constrained('users', indexName: 'org_earning_status_history_actor_id_fk')
                ->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('organization_earning_status_histories');
    }
};
