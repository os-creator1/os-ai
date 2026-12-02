<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Newsletters.
 *
 *  - business_email_suppressions: the EMAIL consent record. `contacts.status` is the
 *    SMS subscription state and is never read or written for email; this table is the
 *    separate authority, unique per (business, address).
 *  - business_email_designs: a Business's saved email designs ("templates"). A newsletter
 *    or automation step COPIES a design's content; it never references it live.
 *  - newsletters: one issue. `content` is its own editable copy; `frozen_content` is the
 *    snapshot taken when the owner confirms a send, and is what dispatch renders.
 *  - newsletter_recipients: one row per eligible address. UNIQUE(newsletter_id, email) is
 *    the de-duplication, and the row's operation key is the idempotency key handed to the
 *    Business Email ledger so a retry can never produce a second delivery.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('business_email_suppressions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('business_id')->index();
            $table->string('email', 254);
            $table->string('reason', 24)->default('unsubscribed');
            $table->string('source', 32)->nullable();
            $table->unsignedBigInteger('newsletter_id')->nullable();
            $table->timestamps();

            $table->unique(['business_id', 'email'], 'bes_business_email_unique');
        });

        Schema::create('business_email_designs', function (Blueprint $table) {
            $table->id();
            $table->uuid('uid')->unique();
            $table->unsignedBigInteger('business_id')->index();
            $table->string('name', 160);
            $table->string('mode', 12)->default('designed');
            $table->string('subject', 200)->nullable();
            $table->string('preview_text', 200)->nullable();
            $table->json('content');
            $table->unsignedBigInteger('created_by_user_id')->nullable();
            $table->timestamps();
        });

        Schema::create('newsletters', function (Blueprint $table) {
            $table->id();
            $table->uuid('uid')->unique();
            $table->unsignedBigInteger('business_id')->index();
            $table->string('name', 160);
            $table->string('subject', 200)->default('');
            $table->string('preview_text', 200)->nullable();
            $table->string('mode', 12)->default('simple');
            $table->json('content');
            $table->string('status', 16)->default('draft')->index();
            $table->unsignedBigInteger('contact_group_id')->nullable();
            $table->unsignedBigInteger('business_email_account_id')->nullable();
            $table->string('reply_to', 254)->nullable();
            $table->string('timezone', 64)->nullable();
            $table->timestamp('scheduled_at')->nullable()->index();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('dispatch_started_at')->nullable();
            // Set once the recipient rows exist; continuation batches never rebuild the audience.
            $table->timestamp('audience_materialized_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->json('frozen_content')->nullable();
            $table->string('frozen_subject', 200)->nullable();
            $table->string('frozen_preview_text', 200)->nullable();
            $table->unsignedBigInteger('frozen_account_id')->nullable();
            // The mailbox the owner actually reviewed. An account row can be reconnected to a different mailbox.
            $table->string('frozen_sender_email', 254)->nullable();
            $table->string('frozen_sender_provider', 16)->nullable();
            $table->string('frozen_reply_to', 254)->nullable();
            $table->unsignedBigInteger('source_design_id')->nullable();
            $table->unsignedBigInteger('duplicated_from_id')->nullable();
            $table->unsignedBigInteger('created_by_user_id')->nullable();
            $table->timestamps();

            $table->index(['business_id', 'status']);
        });

        Schema::create('newsletter_recipients', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('newsletter_id');
            $table->unsignedBigInteger('business_id');
            $table->unsignedBigInteger('contact_id')->nullable();
            $table->string('email', 254);
            // pending | accepted | failed | unconfirmed | skipped_suppressed | skipped_invalid
            $table->string('status', 24)->default('pending');
            $table->string('operation_key', 191)->unique();
            $table->unsignedBigInteger('business_email_message_id')->nullable();
            $table->string('outcome_detail', 191)->nullable();
            $table->timestamps();

            $table->unique(['newsletter_id', 'email'], 'nr_newsletter_email_unique');
            $table->index(['newsletter_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('newsletter_recipients');
        Schema::dropIfExists('newsletters');
        Schema::dropIfExists('business_email_designs');
        Schema::dropIfExists('business_email_suppressions');
    }
};
