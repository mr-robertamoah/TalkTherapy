<?php

use App\Enums\OrganizationEarningStatusEnum;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // SCRUM-542 (P8-2): a provider organisation's revenue share of one counsellor earning from a personal payment --
    // written in the same database transaction as that earning (GenerateCounsellorEarningsAction), never recomputed.
    // Everything needed to explain the amount later is copied onto the row: the terms row used, the amount the share
    // was taken from (base_amount: gross minus the fee that would apply without any waiver) and the basis points.
    // counsellor_earning_id is unique: at most one share per earning, so a retry or webhook replay can't add another.
    // No organization_payout_id yet -- the payouts table comes with P8-5, which adds the column with its foreign key.
    public function up(): void
    {
        Schema::create('organization_earnings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            // Restrict, not cascade: deleting an earning or a payment by hand must never silently erase what an
            // organisation is owed -- its share has to be dealt with first.
            $table->foreignId('counsellor_earning_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('transaction_id')->constrained()->restrictOnDelete();
            $table->foreignId('counsellor_id')->constrained();
            // Explicit short name: the generated one is over MySQL's 64-character limit.
            $table->foreignId('organization_counsellor_compensation_id')
                ->constrained(indexName: 'org_earnings_compensation_id_fk')
                ->restrictOnDelete();
            // Minor units, like counsellor_earnings.
            $table->unsignedBigInteger('base_amount');
            $table->unsignedSmallInteger('share_bps');
            $table->unsignedBigInteger('amount');
            $table->string('currency', 3);
            $table->enum('status', OrganizationEarningStatusEnum::values())->default(OrganizationEarningStatusEnum::pending->value);
            $table->timestamps();

            // An organisation's PENDING balance, and its earnings by status.
            $table->index(['organization_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('organization_earnings');
    }
};
