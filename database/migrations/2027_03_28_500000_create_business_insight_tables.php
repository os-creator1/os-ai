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
            $table->timestamps();
            $table->unique(['business_id', 'period', 'period_start'], 'bir_business_period_unique');
            $table->index('period_start', 'bir_period_start_index');
        });

        Schema::create('business_insight_preferences', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->json('muted_categories');
            $table->json('priority_categories');
            $table->timestamps();
            $table->unique(['business_id', 'user_id'], 'bip_business_user_unique');
        });

        // Range reads used by the period aggregates and lead signals.
        Schema::table('crm_opportunities', function (Blueprint $table): void {
            $table->index(['business_id', 'created_at'], 'crm_opp_business_created_index');
        });
    }

    public function down(): void
    {
        Schema::table('crm_opportunities', fn (Blueprint $table) => $table->dropIndex('crm_opp_business_created_index'));
        Schema::dropIfExists('business_insight_preferences');
        Schema::dropIfExists('business_insight_reports');
    }
};
