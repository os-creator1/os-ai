<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Platform Owner → Website Analytics: the public getmotiongrove.com marketing site as ONE platform-owned analytics property.
 *
 *  - `website_analytics_properties.platform_site` is a UNIQUE key ('marketing') so exactly one platform property can exist,
 *    even if two first page views race. Agency and Growth properties leave it null. The property row itself is created lazily
 *    by AnalyticsProperties::ensureForPlatform() the first time a public marketing page is served.
 *  - `website_analytics_events.utm_*` hold the three standard campaign parameters of a landing page view (page views only).
 *    Nothing else about the query string is stored.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('website_analytics_properties', function (Blueprint $table) {
            $table->string('platform_site', 24)->nullable()->unique()->after('website_id');
        });

        Schema::table('website_analytics_events', function (Blueprint $table) {
            $table->string('utm_source', 80)->nullable()->after('referrer_host');
            $table->string('utm_medium', 80)->nullable()->after('utm_source');
            $table->string('utm_campaign', 120)->nullable()->after('utm_medium');
        });
    }

    public function down(): void
    {
        Schema::table('website_analytics_events', function (Blueprint $table) {
            $table->dropColumn(['utm_source', 'utm_medium', 'utm_campaign']);
        });

        Schema::table('website_analytics_properties', function (Blueprint $table) {
            $table->dropUnique(['platform_site']);
            $table->dropColumn('platform_site');
        });
    }
};
