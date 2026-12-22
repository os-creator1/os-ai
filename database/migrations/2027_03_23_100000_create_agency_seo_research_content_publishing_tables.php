<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The agency owner's standing consent for one kind of recurring paid work or outbound email.
        Schema::create('agency_seo_authorizations', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('agency_workspace_id');
            $t->unsignedBigInteger('business_id')->nullable();
            $t->string('kind', 40);
            $t->json('terms');
            $t->unsignedBigInteger('max_monthly_micros')->default(0);
            $t->unsignedBigInteger('approved_by_user_id');
            $t->timestamp('approved_at')->nullable();
            $t->timestamp('revoked_at')->nullable();
            $t->timestamp('next_run_at')->nullable();
            $t->timestamp('last_run_at')->nullable();
            $t->string('last_error', 250)->nullable();
            $t->timestamps();
            $t->index(['agency_workspace_id', 'kind', 'revoked_at'], 'aseo_auth_lookup');
        });

        Schema::create('agency_seo_spend', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('agency_workspace_id');
            $t->unsignedBigInteger('business_id');
            $t->string('kind', 40);
            $t->unsignedBigInteger('micros');
            $t->string('status', 12); // reserved | spent | released
            $t->string('idempotency_key', 120)->unique();
            $t->timestamps();
            $t->index(['agency_workspace_id', 'created_at'], 'aseo_spend_month');
        });

        Schema::create('seo_google_properties', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('business_id');
            $t->string('product', 24);
            $t->string('property_id', 255);
            $t->string('label', 255)->nullable();
            $t->unsignedBigInteger('selected_by_user_id')->nullable();
            $t->timestamp('last_synced_at')->nullable();
            $t->string('last_error', 250)->nullable();
            $t->timestamps();
            $t->unique(['business_id', 'product']);
        });

        Schema::create('seo_google_metrics', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('business_id');
            $t->string('product', 24);
            $t->date('date');
            $t->string('dimension', 8); // total | query | page
            $t->string('item', 255)->default('');
            $t->char('item_hash', 40);
            $t->unsignedInteger('clicks')->default(0);
            $t->unsignedInteger('impressions')->default(0);
            $t->decimal('position', 8, 2)->nullable();
            $t->unsignedInteger('sessions')->default(0);
            $t->unsignedInteger('conversions')->default(0);
            $t->unique(['business_id', 'product', 'date', 'dimension', 'item_hash'], 'seo_google_metrics_unique');
        });

        Schema::create('agency_seo_keyword_metrics', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('business_id');
            $t->string('phrase', 120);
            $t->unsignedInteger('location_code');
            $t->unsignedInteger('volume')->nullable();
            $t->unsignedSmallInteger('difficulty')->nullable();
            $t->decimal('competition', 5, 2)->nullable();
            $t->decimal('cpc', 8, 2)->nullable();
            $t->json('monthly')->nullable();
            $t->timestamp('fetched_at')->nullable();
            $t->unique(['business_id', 'phrase', 'location_code'], 'aseo_kw_metrics_unique');
        });

        Schema::table('agency_seo_competitors', function (Blueprint $t) {
            $t->json('metrics')->nullable();
        });

        // The last Google profile audit read for a client (profile, appointment links, photo counts, similar listings).
        Schema::create('agency_seo_gbp_audits', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('business_id')->unique();
            $t->unsignedBigInteger('business_google_location_id');
            $t->json('data');
            $t->timestamp('fetched_at')->nullable();
        });

        Schema::create('agency_seo_contents', function (Blueprint $t) {
            $t->id();
            $t->uuid('uid')->unique();
            $t->unsignedBigInteger('agency_workspace_id');
            $t->unsignedBigInteger('business_id');
            $t->unsignedBigInteger('relationship_id');
            $t->string('type', 24);
            $t->string('slot_key', 80);
            $t->string('title', 190);
            $t->mediumText('body');
            $t->json('meta')->nullable();
            $t->date('scheduled_for');
            $t->string('source', 12)->default('template'); // template | ai | person
            $t->unsignedBigInteger('cost_micros')->default(0);
            $t->timestamp('published_at')->nullable();
            $t->string('published_ref', 190)->nullable();
            $t->timestamps();
            $t->unique(['agency_workspace_id', 'business_id', 'slot_key'], 'aseo_content_slot');
        });

        // Approved public changes to a hosted static site, applied when the page is served.
        Schema::create('agency_seo_site_changes', function (Blueprint $t) {
            $t->id();
            $t->uuid('uid')->unique();
            $t->unsignedBigInteger('business_id');
            $t->string('site_key', 64);
            $t->string('path', 190);
            $t->string('kind', 16); // title | description | block | page
            $t->json('value');
            $t->unsignedInteger('version');
            $t->string('status', 12); // published | superseded | reverted
            $t->unsignedBigInteger('published_by_user_id')->nullable();
            $t->timestamp('published_at')->nullable();
            $t->timestamp('verified_at')->nullable();
            $t->timestamps();
            $t->index(['site_key', 'status']);
        });
    }

    public function down(): void
    {
        foreach (['agency_seo_site_changes', 'agency_seo_contents', 'agency_seo_gbp_audits', 'agency_seo_keyword_metrics', 'seo_google_metrics',
            'seo_google_properties', 'agency_seo_spend', 'agency_seo_authorizations'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('agency_seo_competitors', fn (Blueprint $t) => $t->dropColumn('metrics'));
    }
};
