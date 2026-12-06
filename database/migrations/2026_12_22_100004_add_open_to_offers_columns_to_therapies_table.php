<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // SCRUM-500 (TT-4.43b): "open to offers" -- a client lets verified counsellors offer to help a private individual
    // therapy (Therapy::acceptsOffersFrom()). offers_show_story: whether an offering counsellor's preview shows the
    // background story (SCRUM-501 reads it). Both default off, so existing therapies are unchanged. The index serves the
    // counsellor-side list (Therapy::scopeOpenToOffersFor(): public = false and open_to_offers = true). Additive.
    public function up(): void
    {
        Schema::table('therapies', function (Blueprint $table) {
            $table->boolean('open_to_offers')->default(false)->after('public');
            $table->boolean('offers_show_story')->default(false)->after('open_to_offers');
            $table->index(['public', 'open_to_offers']);
        });
    }

    // The index before its column (SQLite can't drop an indexed column).
    public function down(): void
    {
        Schema::table('therapies', function (Blueprint $table) {
            $table->dropIndex(['public', 'open_to_offers']);
        });

        Schema::table('therapies', function (Blueprint $table) {
            $table->dropColumn(['open_to_offers', 'offers_show_story']);
        });
    }
};
