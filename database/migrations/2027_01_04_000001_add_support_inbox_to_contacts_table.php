<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // SCRUM-580 (SCRUM-560 M2): "Contact us" messages get an admin inbox. Each message is open until an administrator
    // marks it handled (existing rows stay open -- the user's decision), may be about one of the sender's therapies,
    // groups or sessions (`about`), and keeps a history (contact_events: handled, reopened and, from SCRUM-582, replies).
    // The `type` enum column is left as it is (its labels live in lang/en). Guarded, so a run that failed half-way can be
    // run again; adding nullable columns and an index is online on MySQL 8.
    private const INDEX = 'contacts_status_type_created_at_index';

    private const EVENTS_INDEX = 'contact_events_contact_id_id_index';

    public function up(): void
    {
        Schema::table('contacts', function (Blueprint $table) {
            if (! Schema::hasColumn('contacts', 'status')) {
                $table->string('status', 20)->default('open')->after('content');
            }
            if (! Schema::hasColumn('contacts', 'handled_at')) {
                $table->timestamp('handled_at')->nullable()->after('status');
            }
            if (! Schema::hasColumn('contacts', 'handled_by')) {
                $table->foreignId('handled_by')->nullable()->after('handled_at')->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('contacts', 'about_type')) {
                $table->nullableMorphs('about');
            }
        });

        if (! Schema::hasIndex('contacts', self::INDEX)) {
            Schema::table('contacts', fn (Blueprint $table) => $table->index(['status', 'type', 'created_at'], self::INDEX));
        }

        if (! Schema::hasTable('contact_events')) {
            Schema::create('contact_events', function (Blueprint $table) {
                $table->id();
                $table->foreignId('contact_id')->constrained()->cascadeOnDelete();
                $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
                $table->string('event', 20); // handled | reopened | replied
                // SCRUM-582: a reply's words, and when its email could not be sent.
                $table->text('body')->nullable();
                $table->timestamp('mail_failed_at')->nullable();
                $table->timestamp('created_at')->nullable();
                $table->index(['contact_id', 'id'], self::EVENTS_INDEX);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('contact_events');

        if (Schema::hasIndex('contacts', self::INDEX)) {
            Schema::table('contacts', fn (Blueprint $table) => $table->dropIndex(self::INDEX));
        }

        Schema::table('contacts', function (Blueprint $table) {
            if (Schema::hasColumn('contacts', 'about_type')) {
                $table->dropMorphs('about');
            }
            if (Schema::hasColumn('contacts', 'handled_by')) {
                $table->dropConstrainedForeignId('handled_by');
            }
            $columns = array_values(array_filter(['handled_at', 'status'], fn ($column) => Schema::hasColumn('contacts', $column)));
            if ($columns) {
                $table->dropColumn($columns);
            }
        });
    }
};
