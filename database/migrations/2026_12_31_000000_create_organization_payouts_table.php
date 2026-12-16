<?php

use App\Enums\CounsellorPayoutStatusEnum;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // SCRUM-545 (P8-5): one payout of a provider organisation's PENDING revenue shares (organization_earnings) to its
    // approved payout account (provider-organisation-payouts-proposal.md 4.4). The counsellor_payouts shape, plus:
    // - payout_account_revision and recipient_code: the account exactly as it was when the payout claimed its earnings.
    //   ProcessOrganizationPayoutJob sends only while the account is still usable AND still at that revision, so a
    //   change made after the claim can never redirect the money.
    // - failure_reason: why it failed, for the organisation's own list (the status history keeps every message).
    // The status values are CounsellorPayoutStatusEnum's (the same lifecycle). reference is `org_payout_<uuid>`, which
    // is how the Paystack webhook tells an organisation payout from a counsellor one.
    public function up(): void
    {
        Schema::create('organization_payouts', function (Blueprint $table) {
            $table->id();
            // Organisations are only soft-deleted: restrict.
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            // The owner or platform administrator who started it; kept as null if that account is ever deleted.
            $table->foreignId('initiated_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reference')->unique();
            $table->string('transfer_code')->nullable();
            // Written and committed just before Paystack is first called (SendPaystackTransferAction), as on
            // counsellor_payouts: once set, the transfer may exist at Paystack whatever the queue's attempt count says.
            $table->timestamp('send_attempted_at')->nullable();
            // Minor units, like counsellor_payouts.amount.
            $table->unsignedBigInteger('amount');
            $table->string('currency', 3);
            $table->enum('status', CounsellorPayoutStatusEnum::values())->default(CounsellorPayoutStatusEnum::pending->value);
            $table->unsignedInteger('payout_account_revision');
            $table->string('recipient_code');
            $table->text('failure_reason')->nullable();
            $table->timestamps();

            // An organisation's payouts, newest first (the dashboard and admin lists).
            $table->index(['organization_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('organization_payouts');
    }
};
