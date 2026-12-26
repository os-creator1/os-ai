<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Google Business Profile Autopilot (docs/seo/GBP-AUTOPILOT.md): modes, authorizations, history and media rights. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gbp_automation_settings', function (Blueprint $t) {
            $t->id();
            $t->foreignId('agency_workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $t->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
            $t->string('mode', 12)->nullable(); // manual | assisted | autopilot; null follows the agency default
            $t->json('options')->nullable();
            $t->unsignedBigInteger('updated_by_user_id')->nullable();
            $t->timestamps();
            $t->string('alerted_hash', 40)->nullable();
            $t->unique(['agency_workspace_id', 'business_id'], 'gbp_settings_client');
        });

        Schema::table('agency_seo_settings', function (Blueprint $t) {
            $t->json('gbp_defaults')->nullable();
        });

        // Standing, specific consent. Rows are never edited: a change revokes one and writes another.
        Schema::create('gbp_autopilot_authorizations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('agency_workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $t->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
            $t->unsignedBigInteger('relationship_id');
            $t->string('operation', 16); // post | photo | review_reply
            $t->json('terms');
            $t->string('consent_note', 300);
            $t->unsignedBigInteger('granted_by_user_id');
            $t->timestamp('granted_at')->nullable();
            $t->unsignedBigInteger('revoked_by_user_id')->nullable();
            $t->timestamp('revoked_at')->nullable();
            $t->string('revoke_reason', 120)->nullable();
            $t->timestamps();
            $t->index(['business_id', 'agency_workspace_id', 'revoked_at'], 'gbp_auth_lookup');
        });

        // Google content: encrypted, and deleted after at most 30 days.
        Schema::create('gbp_profile_snapshots', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
            $t->unsignedBigInteger('business_google_location_id');
            $t->char('fingerprint', 64);
            $t->longText('data');
            $t->timestamp('captured_at');
            $t->index(['business_id', 'captured_at'], 'gbp_snapshot_time');
        });

        Schema::create('gbp_profile_changes', function (Blueprint $t) {
            $t->id();
            $t->uuid('uid')->unique();
            $t->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
            $t->unsignedBigInteger('business_google_location_id');
            $t->string('field', 32);
            $t->longText('before')->nullable();
            $t->longText('after')->nullable();
            $t->string('origin', 16); // external | motiongrove
            $t->string('status', 16)->default('open'); // open | acknowledged | restoring
            $t->timestamp('detected_at');
            $t->index(['business_id', 'status', 'detected_at'], 'gbp_change_queue');
        });

        Schema::create('gbp_media_approvals', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
            $t->unsignedBigInteger('website_asset_id');
            $t->string('decision', 8); // approved | excluded
            $t->string('category', 24)->default('ADDITIONAL');
            $t->unsignedBigInteger('decided_by_user_id');
            $t->timestamp('decided_at');
            $t->unique(['business_id', 'website_asset_id'], 'gbp_media_asset');
        });

        Schema::table('gbp_publish_items', function (Blueprint $t) {
            $t->string('topic_type', 12)->default('STANDARD');
            $t->json('event')->nullable();
            $t->string('media_category', 24)->nullable();
            $t->char('content_hash', 64)->nullable();
            $t->string('reply_state', 12)->nullable();
            $t->string('reply_violation', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('gbp_publish_items', fn (Blueprint $t) => $t->dropColumn(['topic_type', 'event', 'media_category', 'content_hash', 'reply_state', 'reply_violation']));
        foreach (['gbp_media_approvals', 'gbp_profile_changes', 'gbp_profile_snapshots', 'gbp_autopilot_authorizations', 'gbp_automation_settings'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('agency_seo_settings', fn (Blueprint $t) => $t->dropColumn('gbp_defaults'));
    }
};
