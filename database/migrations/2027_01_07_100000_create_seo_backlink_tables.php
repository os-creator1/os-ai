<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SEO Backlinks — four tables, all Business-scoped.
 *
 *  seo_backlink_venues         a place/partner MotionGrove has a relationship with (from completed events, partner
 *                              contacts, or an owner-added URL). A venue alone is RELATIONSHIP EVIDENCE only.
 *  seo_backlink_pages          a specific public page (on a venue's own site) that is checked on a schedule.
 *  seo_backlink_opportunities  one actionable record per (source page, type): evidence, destination, recipient, draft,
 *                              workflow state and the last verified result. Created ONLY from a fetched page.
 *  seo_backlink_requests       the send ledger: exactly one row per opportunity (UNIQUE), so a double click, a retry
 *                              or a second teammate can never produce a second request.
 *
 * Nothing here stores a fabricated mention, contact or link: every opportunity carries the quote and page it came from.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('seo_backlink_venues', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uid')->unique();
            $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->unsignedBigInteger('location_id')->nullable();
            $table->string('name', 191);
            $table->string('name_key', 191);
            $table->string('website_url', 2048)->nullable();
            $table->string('website_host', 191)->nullable();
            // contact_field | partner_contact | owner — where the usable website address came from.
            $table->string('url_origin', 24)->nullable();
            $table->unsignedBigInteger('contact_id')->nullable();
            $table->string('contact_email', 191)->nullable();
            // [{kind, label, at, ref}] — e.g. a completed appointment or a won deal at this venue.
            $table->json('relationship_evidence')->nullable();
            $table->timestamp('suppressed_at')->nullable();
            $table->unsignedBigInteger('suppressed_by_user_id')->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamp('next_check_at')->nullable();
            $table->unsignedBigInteger('created_by_user_id')->nullable();
            $table->timestamps();

            $table->unique(['business_id', 'name_key'], 'sbv_business_name_unique');
            $table->index(['business_id', 'next_check_at'], 'sbv_business_next_check_index');
        });

        Schema::create('seo_backlink_pages', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uid')->unique();
            $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignId('venue_id')->constrained('seo_backlink_venues')->cascadeOnDelete();
            $table->string('url', 2048);
            $table->char('url_hash', 64);
            $table->string('host', 191);
            // owner (typed in) | discovered (found from the venue's public site)
            $table->string('origin', 16)->default('discovered');
            // pending (never fetched) | ok | transient (timeout/5xx/429: "Check pending") | missing (404/410) | blocked (robots)
            $table->string('fetch_state', 16)->default('pending');
            $table->unsignedSmallInteger('last_http_status')->nullable();
            $table->string('last_error', 64)->nullable();
            $table->unsignedSmallInteger('consecutive_failures')->default(0);
            $table->string('title', 255)->nullable();
            $table->string('page_kind', 16)->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamp('last_ok_at')->nullable();
            $table->timestamp('next_check_at')->nullable();
            $table->timestamps();

            $table->unique(['business_id', 'url_hash'], 'sbp_business_url_unique');
            $table->index(['venue_id'], 'sbp_venue_index');
            $table->index(['next_check_at'], 'sbp_next_check_index');
        });

        Schema::create('seo_backlink_opportunities', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uid')->unique();
            $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->unsignedBigInteger('location_id')->nullable();
            $table->foreignId('venue_id')->constrained('seo_backlink_venues')->cascadeOnDelete();
            $table->foreignId('page_id')->constrained('seo_backlink_pages')->cascadeOnDelete();
            // unlinked_mention | preferred_vendor | broken_link | lost_link
            $table->string('type', 24);
            // broken_link: destination_missing. lost_link: link_removed. Others null.
            $table->string('variant', 24)->nullable();
            // open | sending | sent | send_failed | verified | dismissed | blocked
            $table->string('status', 16)->default('open');
            // The page could not be checked right now; the stored evidence and last verified result are kept as they were.
            $table->boolean('check_pending')->default(false);
            $table->string('fingerprint', 64);
            $table->unsignedSmallInteger('priority')->default(0);
            $table->json('evidence');
            $table->string('destination_url', 2048);
            $table->string('recipient_email', 191)->nullable();
            $table->unsignedBigInteger('recipient_contact_id')->nullable();
            // contact (a stored partner contact) | owner (typed in by an authorised user)
            $table->string('recipient_source', 16)->nullable();
            $table->string('recipient_label', 191)->nullable();
            $table->string('draft_subject', 255);
            $table->text('draft_body');
            $table->timestamp('first_seen_at')->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->unsignedBigInteger('sent_by_user_id')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->string('verified_link_url', 2048)->nullable();
            // Set when a later successful check of the source page no longer finds a link that was verified. The row keeps
            // its last verified result; a separate lost_link opportunity carries the follow-up.
            $table->timestamp('lost_at')->nullable();
            // The last page check that actually found the link. Preserved across failed or negative later checks.
            $table->json('last_verified_snapshot')->nullable();
            $table->timestamp('dismissed_at')->nullable();
            $table->unsignedBigInteger('dismissed_by_user_id')->nullable();
            $table->timestamps();

            $table->unique(['business_id', 'fingerprint'], 'sbo_business_fingerprint_unique');
            $table->index(['business_id', 'status', 'priority'], 'sbo_business_status_priority_index');
            $table->index(['page_id'], 'sbo_page_index');
            $table->index(['venue_id'], 'sbo_venue_index');
        });

        Schema::create('seo_backlink_requests', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uid')->unique();
            $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
            // UNIQUE: one request per opportunity, ever. A retry re-uses this row.
            $table->foreignId('opportunity_id')->unique()->constrained('seo_backlink_opportunities')->cascadeOnDelete();
            $table->unsignedBigInteger('contact_id')->nullable();
            $table->string('to_email', 191);
            $table->string('subject', 255);
            $table->text('body');
            $table->unsignedBigInteger('approved_by_user_id');
            $table->timestamp('approved_at');
            // sending | sent | failed | unconfirmed
            $table->string('state', 16)->default('sending');
            $table->string('failure_reason', 64)->nullable();
            // The BusinessEmailSender operation key; bumped only after a provider-rejected (never accepted) attempt.
            $table->unsignedSmallInteger('attempt')->default(1);
            $table->unsignedBigInteger('business_email_message_id')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->index(['business_id', 'state'], 'sbr_business_state_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('seo_backlink_requests');
        Schema::dropIfExists('seo_backlink_opportunities');
        Schema::dropIfExists('seo_backlink_pages');
        Schema::dropIfExists('seo_backlink_venues');
    }
};
