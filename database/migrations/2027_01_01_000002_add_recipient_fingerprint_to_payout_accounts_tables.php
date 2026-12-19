<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// SCRUM-553: a keyed hash (HMAC-SHA256 with the app key, App\Support\PayoutRecipientFingerprint) of the Paystack
// recipient's identity -- the bank or mobile-money provider code and the account number -- on both payout destination
// tables, so the payout-account review can say "this account is also used by another organisation / by a counsellor"
// without the full number ever being stored (it isn't, on either table). Set on every new or changed destination;
// rows made before this are filled by `php artisan payouts:backfill-recipient-fingerprints` (asks Paystack for each
// recipient's details; chunked, idempotent). Nullable until then.
// Online on MySQL 8: a nullable column added last is an INSTANT change and a secondary index is built in place
// (reads and writes continue). Reversible.
return new class extends Migration
{
    private const TABLES = ['organization_payout_accounts', 'counsellor_payout_accounts'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            if (Schema::hasColumn($name, 'recipient_fingerprint')) {
                continue;
            }

            // Two statements, not one: the column alone is INSTANT; combined with the index MySQL would rebuild the table.
            Schema::table($name, fn (Blueprint $table) => $table->char('recipient_fingerprint', 64)->nullable());
            Schema::table($name, fn (Blueprint $table) => $table->index('recipient_fingerprint', $name.'_recipient_fingerprint_index'));
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            if (! Schema::hasColumn($name, 'recipient_fingerprint')) {
                continue;
            }

            Schema::table($name, function (Blueprint $table) use ($name) {
                $table->dropIndex($name.'_recipient_fingerprint_index');
                $table->dropColumn('recipient_fingerprint');
            });
        }
    }
};
