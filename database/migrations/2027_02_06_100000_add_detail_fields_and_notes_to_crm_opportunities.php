<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * CRM opportunity detail page — the three inline-editable details that had no
 * storage (event date, package, owner) and persistent opportunity notes.
 *
 * All additive and nullable. `catalog_item_id` points at the Business's own
 * Packages & Products catalog (the service layer proves the Business matches);
 * `owner_user_id` is a user who is an eligible member of the Business (also
 * proven in the service layer). Deleting either simply clears the field.
 *
 * Notes are append-only text with the author; `client_token` (unique per deal)
 * lets a double-submit or a retried request converge on one note.
 *
 * `crm_opportunity_field_changes` is the Activity record of inline edits to the
 * value, event date, package and owner: what the field showed before and after,
 * as display labels frozen at the time of the change, and who made it. It is a
 * separate table, not new `crm_opportunity_history` events, because that table's
 * rows drive automation triggers and growth facts whose meaning must not change.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('crm_opportunities', function (Blueprint $table): void {
            $table->date('event_date')->nullable()->after('lost_reason');
            $table->foreignId('catalog_item_id')->nullable()->after('event_date')->constrained('catalog_items')->nullOnDelete();
            $table->foreignId('owner_user_id')->nullable()->after('catalog_item_id')->constrained('users')->nullOnDelete();
        });

        Schema::create('crm_opportunity_notes', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uid')->unique();
            $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignId('opportunity_id')->constrained('crm_opportunities')->cascadeOnDelete();
            $table->text('body');
            $table->foreignId('author_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->char('client_token', 36)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['opportunity_id', 'client_token'], 'crm_opportunity_notes_token_unique');
            $table->index(['opportunity_id', 'id'], 'crm_opportunity_notes_timeline_index');
        });

        Schema::create('crm_opportunity_field_changes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignId('opportunity_id')->constrained('crm_opportunities')->cascadeOnDelete();
            $table->string('field', 20);
            $table->string('from_label', 191)->nullable();
            $table->string('to_label', 191)->nullable();
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['opportunity_id', 'id'], 'crm_opportunity_field_changes_timeline_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('crm_opportunity_field_changes');
        Schema::dropIfExists('crm_opportunity_notes');

        Schema::table('crm_opportunities', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('owner_user_id');
            $table->dropConstrainedForeignId('catalog_item_id');
            $table->dropColumn('event_date');
        });
    }
};
