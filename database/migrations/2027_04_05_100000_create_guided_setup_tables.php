<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Conversational onboarding (guided setup). All tables are new and owned by this feature; no existing table
 * is altered. Rows hold drafts and provenance only: everything that is actually set up lives in the ordinary
 * MotionGrove tables, so it stays editable through the normal screens.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('guided_setup_batches', function (Blueprint $table) {
            $table->id();
            $table->uuid('uid')->unique();
            $table->foreignId('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->foreignId('created_by_user_id')->constrained('users')->cascadeOnDelete();
            $table->string('name', 120);
            $table->timestamps();
        });

        Schema::create('guided_setup_agency_templates', function (Blueprint $table) {
            $table->id();
            $table->uuid('uid')->unique();
            $table->foreignId('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->foreignId('created_by_user_id')->constrained('users')->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('playbook_key', 40)->nullable();
            $table->json('defaults')->nullable();
            $table->timestamps();
            $table->unique(['workspace_id', 'name'], 'gs_templates_workspace_name_unique');
        });

        Schema::create('guided_setup_sessions', function (Blueprint $table) {
            $table->id();
            $table->uuid('uid')->unique();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('business_id')->nullable()->constrained('businesses')->cascadeOnDelete();
            $table->foreignId('agency_workspace_id')->nullable()->constrained('workspaces')->cascadeOnDelete();
            $table->foreignId('batch_id')->nullable()->constrained('guided_setup_batches')->cascadeOnDelete();
            $table->foreignId('agency_template_id')->nullable()->constrained('guided_setup_agency_templates')->nullOnDelete();
            // An agency draft handed to a client: only that linked client Workspace may claim it.
            $table->foreignId('shared_with_workspace_id')->nullable()->constrained('workspaces')->nullOnDelete();
            $table->string('label', 150)->nullable();
            $table->string('status', 16)->default('open');
            $table->string('step', 16)->default('discover');
            $table->string('playbook_key', 40)->nullable();
            $table->string('website_url', 2048)->nullable();
            $table->json('answers')->nullable();
            $table->json('skipped')->nullable();
            $table->json('results')->nullable();
            // Per-connection state: attempts, last outcome, chosen to skip.
            $table->json('connections')->nullable();
            // Agency drafts: who the client is and what they do, as typed by the agency.
            $table->string('client_email', 191)->nullable()->index();
            $table->string('business_type', 40)->nullable();
            // The owner's explicit opt-in to the paid AI pass for this setup.
            $table->boolean('ai_reading_opt_in')->default(false);
            // "Not now" on the Home reminder.
            $table->timestamp('dismissed_at')->nullable();
            $table->unsignedInteger('version')->default(0);
            $table->timestamp('started_at')->nullable();
            $table->timestamp('configured_at')->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->timestamp('first_action_at')->nullable();
            $table->timestamp('last_activity_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'status']);
        });

        Schema::create('guided_setup_sources', function (Blueprint $table) {
            $table->id();
            $table->uuid('uid')->unique();
            $table->foreignId('session_id')->constrained('guided_setup_sessions')->cascadeOnDelete();
            $table->string('type', 24);
            $table->string('label', 190);
            $table->string('url', 2048)->nullable();
            $table->string('status', 16)->default('pending');
            $table->string('error_code', 48)->nullable();
            $table->char('content_hash', 64)->nullable();
            $table->mediumText('body')->nullable();
            $table->json('meta')->nullable();
            $table->timestamps();
            $table->index(['session_id', 'status']);
        });

        Schema::create('guided_setup_suggestions', function (Blueprint $table) {
            $table->id();
            $table->uuid('uid')->unique();
            $table->foreignId('session_id')->constrained('guided_setup_sessions')->cascadeOnDelete();
            $table->foreignId('source_id')->nullable()->constrained('guided_setup_sources')->nullOnDelete();
            $table->string('field_key', 48);
            $table->string('item_key', 96)->default('');
            $table->json('value');
            $table->string('confidence', 8);
            $table->string('evidence', 500)->nullable();
            $table->string('status', 12)->default('suggested');
            $table->boolean('replace_existing')->default(false);
            // When the client themselves last decided this card; only that is permission to redo a change of theirs.
            $table->timestamp('client_decided_at')->nullable();
            $table->timestamps();
            $table->unique(['session_id', 'field_key', 'item_key'], 'gs_suggestions_identity_unique');
        });

        Schema::create('guided_setup_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('session_id')->constrained('guided_setup_sessions')->cascadeOnDelete();
            $table->string('role', 12);
            $table->string('kind', 24)->default('text');
            $table->text('body');
            $table->json('payload')->nullable();
            $table->uuid('client_message_id')->nullable();
            $table->timestamps();
            $table->unique(['session_id', 'client_message_id'], 'gs_messages_client_unique');
        });

        // The idempotency ledger: one row per thing this feature created for a Business. A repeated setup
        // finds the row and leaves the record alone, whatever the owner has since done to it.
        Schema::create('guided_setup_artifacts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignId('session_id')->nullable()->constrained('guided_setup_sessions')->nullOnDelete();
            $table->string('artifact_type', 32);
            $table->string('artifact_key', 96);
            $table->unsignedBigInteger('record_id')->nullable();
            $table->string('record_uid', 64)->nullable();
            $table->timestamps();
            $table->unique(['business_id', 'artifact_type', 'artifact_key'], 'gs_artifacts_identity_unique');
        });

        Schema::create('guided_setup_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('session_id')->constrained('guided_setup_sessions')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name', 48);
            $table->json('meta')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['name', 'created_at']);
            $table->index(['session_id', 'name']);
        });

        // Bytes we hold only for this setup: a logo to preview, or an upload waiting to be read. Kept in the database
        // so that deleting the setup (or the account) removes them with it.
        Schema::create('guided_setup_files', function (Blueprint $table) {
            $table->id();
            $table->uuid('uid')->unique();
            $table->foreignId('session_id')->constrained('guided_setup_sessions')->cascadeOnDelete();
            $table->foreignId('source_id')->nullable()->constrained('guided_setup_sources')->cascadeOnDelete();
            $table->string('kind', 16);
            $table->string('mime', 60);
            $table->string('name', 190)->nullable();
            $table->mediumText('bytes_base64');
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->string('source_url', 2048)->nullable();
            $table->string('content_hash', 64);
            $table->timestamps();
            $table->index(['session_id', 'kind']);
        });

        // Whose each Business detail is: what setup wrote, and when anyone else last changed it.
        Schema::create('guided_setup_field_states', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('field', 64);
            $table->char('written_hash', 64)->nullable();
            $table->timestamp('edited_at')->nullable();
            $table->timestamps();
            $table->unique(['business_id', 'field'], 'gs_field_states_identity_unique');
        });

        // How this Business wants to be paid, only as its owner confirmed it.
        Schema::create('business_payment_preferences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->unique()->constrained('businesses')->cascadeOnDelete();
            $table->foreignId('confirmed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('deposit_type', 10);
            $table->unsignedTinyInteger('deposit_percent')->nullable();
            $table->unsignedBigInteger('deposit_amount_minor')->nullable();
            $table->char('currency_code', 3);
            $table->string('balance_due', 20)->nullable();
            $table->unsignedSmallInteger('balance_days_before')->nullable();
            $table->text('payment_terms')->nullable();
            $table->text('invoice_notes')->nullable();
            $table->text('cancellation_terms')->nullable();
            $table->string('tax_note', 500)->nullable();
            $table->timestamp('confirmed_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('business_payment_preferences');

        foreach (['field_states', 'files', 'events', 'artifacts', 'messages', 'suggestions', 'sources', 'sessions', 'agency_templates', 'batches'] as $name) {
            Schema::dropIfExists('guided_setup_'.$name);
        }
    }
};
