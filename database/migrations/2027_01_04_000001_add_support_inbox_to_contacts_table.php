<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // SCRUM-580 (SCRUM-560 M2): "Contact us" messages get an admin inbox. Each message is open until an administrator
    // marks it handled (existing rows stay open -- the user's decision), may be about one of the sender's therapies,
    // groups or sessions (`about`), and keeps a history (contact_events: handled, reopened and, from SCRUM-582, replies).
    // The `type` enum column is left as it is (its labels live in lang/en). Every step is guarded on its own (each
    // column, index and the foreign key), so a run that failed half-way can be run again. On MySQL 8 the columns and
    // indexes are added online; the handled_by foreign key needs a brief table copy -- contacts is a small table.
    private const INDEX = 'contacts_status_type_created_at_index';

    private const ABOUT_INDEX = 'contacts_about_type_about_id_index';

    private const HANDLED_BY_FOREIGN = 'contacts_handled_by_foreign';

    private const EVENTS_INDEX = 'contact_events_contact_id_id_index';

    public function up(): void
    {
        $columns = [
            'status' => fn (Blueprint $table) => $table->string('status', 20)->default('open')->after('content'),
            'handled_at' => fn (Blueprint $table) => $table->timestamp('handled_at')->nullable()->after('status'),
            'handled_by' => fn (Blueprint $table) => $table->unsignedBigInteger('handled_by')->nullable()->after('handled_at'),
            'about_type' => fn (Blueprint $table) => $table->string('about_type')->nullable(),
            'about_id' => fn (Blueprint $table) => $table->unsignedBigInteger('about_id')->nullable(),
        ];

        foreach ($columns as $column => $add) {
            if (! Schema::hasColumn('contacts', $column)) {
                Schema::table('contacts', $add);
            }
        }

        if (! $this->hasForeignKey()) {
            Schema::table('contacts', fn (Blueprint $table) => $table->foreign('handled_by', self::HANDLED_BY_FOREIGN)->references('id')->on('users')->nullOnDelete());
        }

        foreach ([self::ABOUT_INDEX => ['about_type', 'about_id'], self::INDEX => ['status', 'type', 'created_at']] as $name => $indexed) {
            if (! Schema::hasIndex('contacts', $name)) {
                Schema::table('contacts', fn (Blueprint $table) => $table->index($indexed, $name));
            }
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

        if ($this->hasForeignKey()) {
            Schema::table('contacts', fn (Blueprint $table) => $table->dropForeign(['handled_by']));
        }

        foreach ([self::INDEX, self::ABOUT_INDEX] as $name) {
            if (Schema::hasIndex('contacts', $name)) {
                Schema::table('contacts', fn (Blueprint $table) => $table->dropIndex($name));
            }
        }

        foreach (['about_id', 'about_type', 'handled_by', 'handled_at', 'status'] as $column) {
            if (Schema::hasColumn('contacts', $column)) {
                Schema::table('contacts', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }

    private function hasForeignKey(): bool
    {
        return collect(Schema::getForeignKeys('contacts'))->contains(fn (array $key) => $key['name'] === self::HANDLED_BY_FOREIGN
            || $key['columns'] === ['handled_by']);
    }
};
