<?php

use App\Enums\TransactionStatusEnum;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// SCRUM-595 (review decisions, 2027-01-01):
// - An organisation caps what it pays for one member's place in a group (organization_member_billing_configs,
//   group_place_cap_amount in minor units + its currency). No cap: groups aren't covered. Existing configs have none.
// - A group place's payment that succeeds while that member's place is already paid for is refused and refunded
//   (TransactionStatusEnum::alreadyPaid). Both `status` columns are native MySQL enums, so the full value list is
//   re-applied with ->change() (as 2027_01_08_000001 did for PRICE_CHANGED).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organization_member_billing_configs', function (Blueprint $table) {
            $table->unsignedBigInteger('group_place_cap_amount')->nullable()->after('include_group_therapies');
            $table->string('group_place_cap_currency', 3)->nullable()->after('group_place_cap_amount');
        });

        Schema::table('transactions', function (Blueprint $table) {
            $table->enum('status', TransactionStatusEnum::values())->change();
        });

        Schema::table('transaction_status_histories', function (Blueprint $table) {
            $table->enum('status', TransactionStatusEnum::values())->change();
        });
    }

    // Leaves ALREADY_PAID in both enum lists on purpose (rows may hold it; see 2027_01_08_000001). Dropping the cap columns
    // loses every organisation's group cap -- don't roll back to undo SCRUM-595 (production checklist).
    public function down(): void
    {
        Schema::table('organization_member_billing_configs', function (Blueprint $table) {
            $table->dropColumn(['group_place_cap_amount', 'group_place_cap_currency']);
        });
    }
};
