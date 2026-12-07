<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Mobile activity centre read state and notification preferences, both per person per Business.
 * `mobile_activity_reads` stores nothing about the activity itself (the feed is a read model over existing records): only which
 * item keys this person has opened / a "read all" cut-off. `mobile_notification_preferences` is one row per (user, Business, key);
 * a missing row means the default (on), so existing people keep getting exactly what they got before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mobile_activity_reads', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('business_id');
            $table->string('item_key', 64)->nullable(); // null = "read all" cut-off row
            $table->timestamp('read_at')->useCurrent();
            $table->unique(['user_id', 'business_id', 'item_key'], 'mobile_activity_reads_unique');
        });

        Schema::create('mobile_notification_preferences', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('business_id');
            $table->string('pref_key', 40);
            $table->boolean('enabled');
            $table->timestamps();
            $table->unique(['user_id', 'business_id', 'pref_key'], 'mobile_notification_preferences_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mobile_notification_preferences');
        Schema::dropIfExists('mobile_activity_reads');
    }
};
