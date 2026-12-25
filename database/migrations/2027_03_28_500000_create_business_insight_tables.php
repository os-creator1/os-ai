<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Stored daily / weekly / monthly aggregates: dashboards read these instead of scanning source tables.
        Schema::create('business_insight_reports', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uid')->unique();
            $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('period', 8); // daily | weekly | monthly
            $table->date('period_start');
            $table->date('period_end'); // inclusive, business-local
            $table->string('timezone', 64);
            $table->json('payload');
            $table->timestamp('generated_at');
            // Late-arriving data: the stored figures are recomputed, and a change bumps the version.
            $table->unsignedSmallInteger('version')->default(1);
            $table->char('data_hash', 64);
            $table->timestamp('checked_at')->nullable();
            $table->json('revisions')->nullable(); // [{version, replaced_at, changed: [metric paths]}], newest last
            $table->timestamps();
            $table->unique(['business_id', 'period', 'period_start'], 'bir_business_period_unique');
            $table->index('period_start', 'bir_period_start_index');
        });

        Schema::create('business_insight_preferences', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
            // Nulled, not cascaded: the account-deletion rules treat this as a reference, never as owned data.
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->json('muted_categories');
            $table->json('priority_categories');
            // What the last briefing showed this person, to report changes and stop repeating minor items.
            $table->json('briefing_memory')->nullable();
            $table->timestamps();
            $table->unique(['business_id', 'user_id'], 'bip_business_user_unique');
        });

        // Latest uptime result per address (written only when the probe is switched on).
        Schema::create('business_website_checks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('domain', 191)->unique();
            $table->unsignedSmallInteger('status_code')->nullable();
            $table->unsignedSmallInteger('consecutive_failures')->default(0);
            $table->timestamp('checked_at');
            $table->timestamps();
            $table->index(['business_id', 'checked_at'], 'bwc_business_checked_index');
        });

        // Range reads used by the period aggregates and lead signals.
        Schema::table('crm_opportunities', function (Blueprint $table): void {
            $table->index(['business_id', 'created_at'], 'crm_opp_business_created_index');
        });
    }

    public function down(): void
    {
        Schema::table('crm_opportunities', fn (Blueprint $table) => $table->dropIndex('crm_opp_business_created_index'));
        Schema::dropIfExists('business_website_checks');
        Schema::dropIfExists('business_insight_preferences');
        Schema::dropIfExists('business_insight_reports');
    }
};
