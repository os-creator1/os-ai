<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** MotionGrove Owner notifications. Additive: new tables and one new column on the Owner app's own device table. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('owner_notifications', function (Blueprint $table) {
            $table->id();
            $table->uuid('uid')->unique();
            $table->string('type', 32);
            // One occurrence is recorded once, however often it is detected.
            $table->string('dedupe_key', 191)->unique();
            $table->string('title', 160);
            $table->string('detail', 255)->nullable();
            $table->uuid('account_uid')->nullable();
            $table->timestamp('occurred_at');
            // pending | sent | off | failed
            $table->string('push_status', 8)->default('pending');
            $table->timestamp('read_at')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['push_status', 'id']);
        });

        Schema::create('owner_notification_settings', function (Blueprint $table) {
            $table->id();
            $table->json('preferences');
            $table->timestamps();
        });

        Schema::create('owner_uptime_checks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('website_domain_id')->unique();
            $table->unsignedInteger('failures')->default(0);
            $table->timestamp('down_since')->nullable();
            $table->timestamp('checked_at');
        });

        Schema::table('owner_app_devices', function (Blueprint $table) {
            $table->string('push_token', 200)->nullable();
            $table->unsignedTinyInteger('step_up_failures')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('owner_app_devices', fn (Blueprint $table) => $table->dropColumn(['push_token', 'step_up_failures']));

        foreach (['owner_uptime_checks', 'owner_notification_settings', 'owner_notifications'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
