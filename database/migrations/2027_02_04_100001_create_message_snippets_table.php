<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Email & SMS snippets: reusable messages a Business writes once and uses in
 * Conversations and Automations. Business-scoped (the Business belongs to one
 * Workspace); the shortcut is unique per Business so "/deposit" is never
 * ambiguous. A channel may be enabled while its content is still empty — that
 * is a saved draft, not usable until it is written.
 *
 * Also gives a step run the two facts a "waiting for a value" pause needs.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('message_snippets', function (Blueprint $table) {
            $table->id();
            $table->uuid('uid')->unique();
            $table->unsignedBigInteger('business_id');
            $table->string('name', 120);
            $table->string('shortcut', 32);
            $table->boolean('sms_enabled')->default(false);
            $table->boolean('email_enabled')->default(false);
            $table->text('sms_body')->nullable();
            $table->string('email_subject', 200)->nullable();
            $table->text('email_body')->nullable();
            $table->string('first_name_fallback', 60)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->unsignedBigInteger('created_by_user_id')->nullable();
            $table->timestamps();

            $table->foreign('business_id', 'ms_business_foreign')->references('id')->on('businesses')->cascadeOnDelete();
            $table->unique(['business_id', 'shortcut'], 'ms_business_shortcut_unique');
            $table->index(['business_id', 'name'], 'ms_business_name_index');
        });

        Schema::table('automation_step_runs', function (Blueprint $table) {
            $table->string('wait_reason', 32)->nullable()->after('safe_error_summary');
            $table->json('wait_detail')->nullable()->after('wait_reason');
        });
    }

    public function down(): void
    {
        Schema::table('automation_step_runs', function (Blueprint $table) {
            $table->dropColumn(['wait_reason', 'wait_detail']);
        });

        Schema::dropIfExists('message_snippets');
    }
};
