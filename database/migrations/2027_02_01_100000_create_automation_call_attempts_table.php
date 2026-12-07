<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Call me, then call the lead": ONE attempt per workflow execution + step. The unique key is the first guard against a double dial
 * (a queue retry or a replayed trigger finds the same row); `lead_dial_claimed_at` is the second (a conditional update only one
 * caller can win). Holds no raw phone number: the lead is the Contact row, the sender is a stored selector token.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('automation_call_attempts', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uid')->unique();
            $table->unsignedBigInteger('business_id');
            $table->unsignedBigInteger('enrollment_id');
            $table->unsignedBigInteger('node_id');
            $table->unsignedBigInteger('contact_id');
            $table->unsignedBigInteger('staff_user_id');
            $table->string('from_selector', 64);

            // ringing_staff -> accepting -> staff_ringing -> staff_connected -> dialing_lead -> connected -> completed
            // terminal: declined, timed_out, staff_unavailable, staff_ended, lead_unreachable, lead_not_called, failed, completed
            $table->string('status', 24)->default('ringing_staff');
            $table->string('outcome', 48)->nullable();
            $table->string('outcome_detail', 191)->nullable();

            $table->unsignedBigInteger('accepted_by_user_id')->nullable();
            $table->unsignedBigInteger('voice_call_id')->nullable();
            $table->string('accepted_device', 64)->nullable();
            $table->timestamp('invited_at')->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('staff_connected_at')->nullable();
            $table->timestamp('lead_dial_claimed_at')->nullable();
            $table->timestamp('lead_answered_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->unique(['enrollment_id', 'node_id'], 'acat_enrollment_node_unique');
            $table->index(['staff_user_id', 'status'], 'acat_staff_status_idx');
            $table->index(['status', 'expires_at'], 'acat_status_expires_idx');
            $table->foreign('business_id', 'acat_business_fk')->references('id')->on('businesses')->cascadeOnDelete();
            $table->foreign('enrollment_id', 'acat_enrollment_fk')->references('id')->on('automation_enrollments')->cascadeOnDelete();
        });

        Schema::table('business_voice_calls', function (Blueprint $table): void {
            $table->unsignedBigInteger('automation_call_attempt_id')->nullable()->after('idempotency_key');
            $table->index('automation_call_attempt_id', 'bvc_attempt_idx');
        });
    }

    public function down(): void
    {
        Schema::table('business_voice_calls', function (Blueprint $table): void {
            $table->dropIndex('bvc_attempt_idx');
            $table->dropColumn('automation_call_attempt_id');
        });
        Schema::dropIfExists('automation_call_attempts');
    }
};
