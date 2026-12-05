<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Notify-your-team staff alerts: one row per (workflow run, step, staff member, channel). It is both the delivery
        // record and the idempotency claim, so retrying a step re-attempts only a channel that has not been delivered
        // (a failed SMS) and never repeats one that has (a sent email). Holds no phone number, email address or message text.
        Schema::create('automation_staff_alert_deliveries', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('business_id');
            $table->unsignedBigInteger('enrollment_id');
            $table->unsignedBigInteger('node_id');
            $table->unsignedBigInteger('user_id');
            $table->string('channel', 16);
            $table->string('status', 16)->default('pending');
            $table->string('reason', 64)->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();

            $table->unique(['enrollment_id', 'node_id', 'user_id', 'channel'], 'staff_alert_delivery_unique');
            $table->index(['business_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('automation_staff_alert_deliveries');
    }
};
