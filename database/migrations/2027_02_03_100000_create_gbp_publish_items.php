<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Google publishing queue (docs/product/GBP-PUBLISHING.md). One row is one thing that may change a Business's Google
 * profile — a post, a photo upload or a review reply — and nothing is sent until a person approves that row.
 *
 * No Google Content is kept beyond what the approver needs: a review's text is stored only as a short excerpt and is
 * cleared after `google_business_profile.publishing.review_text_days` (≤ 30). No googleUrl is ever stored.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gbp_publish_items', function (Blueprint $table) {
            $table->id();
            $table->uuid('uid')->unique();
            $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignId('business_google_location_id')->constrained('business_google_locations')->cascadeOnDelete();
            $table->string('kind', 16);                        // post | photo | review_reply
            $table->string('status', 16)->default('draft');    // draft | approved | sending | published | failed | rejected
            $table->string('source', 24);                      // website_photo | event | review | manual
            $table->text('body')->nullable();                  // post summary or reply text
            $table->string('cta_type', 16)->nullable();
            $table->string('cta_url', 500)->nullable();
            $table->unsignedBigInteger('website_asset_id')->nullable();
            $table->string('review_resource_name', 255)->nullable();
            $table->unsignedTinyInteger('review_rating')->nullable();
            $table->string('review_excerpt', 300)->nullable();
            $table->timestamp('review_text_expires_at')->nullable();
            $table->string('google_resource_name', 255)->nullable();
            $table->string('failure_reason', 40)->nullable();
            $table->foreignId('approved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamp('owner_notified_at')->nullable();
            $table->timestamps();

            $table->unique(['business_google_location_id', 'review_resource_name'], 'gbp_items_review_unique');
            $table->index(['business_id', 'status']);
            $table->index(['business_google_location_id', 'kind', 'created_at'], 'gbp_items_location_kind');
            $table->index(['status', 'approved_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gbp_publish_items');
    }
};
