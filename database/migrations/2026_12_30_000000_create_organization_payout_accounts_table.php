<?php

use App\Enums\OrganizationPayoutAccountStatusEnum;
use App\Enums\PayoutDestinationTypeEnum;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // SCRUM-544 (P8-4): where a provider organisation's revenue share is paid -- one row per organisation (unique), like
    // counsellor_payout_accounts. Only an owner sets it (SetOrganizationPayoutAccountAction); every first account and
    // every change goes back to PENDING_REVIEW until a platform administrator approves it against the organisation's
    // legal_name (ReviewOrganizationPayoutAccountAction). Payouts (P8-5) use it only once APPROVED and usable_from has
    // passed (OrganizationPayoutAccount::isUsableForPayouts()). Its history is organization_payout_account_events.
    public function up(): void
    {
        Schema::create('organization_payout_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->unique()->constrained()->cascadeOnDelete();
            $table->enum('type', PayoutDestinationTypeEnum::values());
            // Paystack's bank/mobile-money provider code.
            $table->string('bank_code');
            $table->string('bank_name');
            // The holder name Paystack's resolve returned -- what the administrator compares with legal_name.
            $table->string('account_name');
            // Never the full account number, e.g. "**** 1234": the full one goes to Paystack only.
            $table->string('masked_account_number');
            // Paystack's Transfer Recipient code. Not unique (unlike counsellor_payout_accounts): Paystack can hand back
            // the same recipient for the same account details, and two organisations giving one account must reach the
            // administrator's review rather than fail on a constraint.
            $table->string('recipient_code')->index();
            $table->string('currency', 3);
            $table->enum('status', OrganizationPayoutAccountStatusEnum::values())->default(OrganizationPayoutAccountStatusEnum::pendingReview->value);
            // Goes up by one on every change: an administrator's decision names the revision they looked at, so an
            // approval can't land on details changed after the page was opened.
            $table->unsignedInteger('revision')->default(1);
            // Optional, for statements (P8-8). Encrypted by the model's cast, so text: the ciphertext is long.
            $table->text('tax_identification_number')->nullable();
            // The owner who submitted the current details (set again on every change; the events keep each one).
            $table->foreignId('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            // The last decision -- cleared by a change.
            $table->foreignId('reviewed_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('rejection_reason')->nullable();
            // Approval time plus payments.organization_payout_account.usable_after_hours; null until approved.
            $table->timestamp('usable_from')->nullable();
            $table->timestamps();

            // The administrators' review list.
            $table->index(['status', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('organization_payout_accounts');
    }
};
