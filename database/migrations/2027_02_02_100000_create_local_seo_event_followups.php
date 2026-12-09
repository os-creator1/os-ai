<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Local SEO — "After every event".
 *
 * business_event_followups   one row per finished event (a completed appointment, or a won deal whose Contact's event date
 *                            has passed). It carries what the owner confirms afterwards (venue, city, photos) and the state of
 *                            the automatic review request. UNIQUE (business_id, source_type, source_id) makes detection
 *                            idempotent: a re-run can never create a second follow-up, a second push or a second request.
 *
 * business_local_seo_settings one row per Business: whether review requests go out automatically after each event, and when.
 *                            Default OFF, so deploying this sends nothing to any existing Business's customers until the
 *                            owner (or their agency) turns it on.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('business_event_followups', function (Blueprint $table) {
            $table->id();
            $table->uuid('uid')->unique();
            $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->unsignedBigInteger('business_location_id')->nullable();
            $table->unsignedBigInteger('contact_id')->nullable();
            $table->string('source_type', 16); // appointment | opportunity
            $table->unsignedBigInteger('source_id');
            $table->date('event_date');
            $table->string('venue_name', 160)->nullable();
            $table->string('venue_city', 120)->nullable();
            $table->string('status', 16)->default('pending'); // pending | done | skipped
            $table->json('photo_asset_uids')->nullable();
            $table->string('area_slug', 160)->nullable();
            $table->string('review_state', 24)->nullable(); // null | scheduled | sent | skipped | failed
            $table->string('review_reason', 64)->nullable();
            $table->timestamp('review_send_at')->nullable();
            $table->unsignedBigInteger('seo_review_request_id')->nullable();
            $table->timestamp('owner_notified_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->unsignedBigInteger('completed_by_user_id')->nullable();
            $table->timestamps();

            $table->unique(['business_id', 'source_type', 'source_id'], 'bef_source_unique');
            $table->index(['business_id', 'status', 'event_date'], 'bef_business_status_date');
            $table->index(['review_state', 'review_send_at'], 'bef_review_due');
        });

        Schema::create('business_local_seo_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->unique()->constrained('businesses')->cascadeOnDelete();
            $table->boolean('auto_review_requests')->default(false);
            $table->unsignedSmallInteger('review_delay_hours')->default(12);
            $table->unsignedBigInteger('updated_by_user_id')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('business_local_seo_settings');
        Schema::dropIfExists('business_event_followups');
    }
};
