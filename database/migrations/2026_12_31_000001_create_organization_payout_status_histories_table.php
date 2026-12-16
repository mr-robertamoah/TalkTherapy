<?php

use App\Enums\CounsellorPayoutStatusEnum;
use App\Enums\CounsellorPayoutStatusSourceEnum;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // SCRUM-545 (P8-5): every status change of an organisation payout -- counsellor_payout_status_histories' shape.
    public function up(): void
    {
        Schema::create('organization_payout_status_histories', function (Blueprint $table) {
            $table->id();
            // Explicit short name: the generated one is over MySQL's 64-character limit.
            $table->foreignId('organization_payout_id')
                ->constrained(indexName: 'org_payout_status_history_payout_id_fk')
                ->cascadeOnDelete();
            $table->enum('status', CounsellorPayoutStatusEnum::values());
            $table->enum('source', CounsellorPayoutStatusSourceEnum::values());
            $table->text('message')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('organization_payout_status_histories');
    }
};
