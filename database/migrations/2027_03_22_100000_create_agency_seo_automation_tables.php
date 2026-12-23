<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Agency SEO automation (docs/seo/AGENCY-SEO-IMPLEMENTATION.md). Everything is keyed by the AGENCY workspace and the
 * client Business, and every task also carries the Agency<->Client relationship it was raised under, so unlinking a
 * client invalidates its pending work.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agency_seo_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agency_workspace_id')->unique()->constrained('workspaces')->cascadeOnDelete();
            $table->boolean('automation_enabled')->default(true);
            $table->boolean('auto_onboard')->default(true);
            $table->timestamp('paused_at')->nullable();
            $table->unsignedBigInteger('paused_by_user_id')->nullable();
            $table->json('policies')->nullable();
            $table->unsignedBigInteger('monthly_cap_micros')->nullable();
            $table->unsignedBigInteger('client_monthly_cap_micros')->nullable();
            $table->unsignedTinyInteger('alert_threshold_percent')->default(80);
            $table->string('report_delivery', 16)->default('manual');
            $table->timestamps();
        });

        Schema::create('agency_seo_client_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agency_workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->timestamp('paused_at')->nullable();
            $table->json('policies')->nullable();
            $table->unsignedBigInteger('monthly_cap_micros')->nullable();
            $table->timestamp('onboarded_at')->nullable();
            $table->timestamp('last_audited_at')->nullable();
            $table->string('last_error', 190)->nullable();
            $table->timestamp('next_run_at')->nullable();
            $table->json('facts')->nullable();
            $table->timestamps();

            $table->unique(['agency_workspace_id', 'business_id'], 'agency_seo_client_unique');
        });

        Schema::create('agency_seo_tasks', function (Blueprint $table) {
            $table->id();
            $table->uuid('uid')->unique();
            $table->foreignId('agency_workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->unsignedBigInteger('relationship_id');
            $table->string('rule_id', 24);
            $table->string('subject', 190)->default('');
            $table->string('category', 16);
            $table->string('action_type', 32);
            $table->string('priority', 8);
            $table->string('status', 20);
            $table->string('title', 190);
            $table->text('reason');
            $table->text('expected_benefit');
            $table->json('evidence')->nullable();
            $table->json('current_value')->nullable();
            $table->json('proposed_value')->nullable();
            $table->json('payload')->nullable();
            $table->string('risk', 8)->default('low');
            $table->boolean('public_change')->default(false);
            $table->unsignedBigInteger('cost_micros')->default(0);
            $table->boolean('recurring_cost')->default(false);
            $table->char('input_hash', 64);
            $table->boolean('edited')->default(false);
            $table->timestamp('snoozed_until')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->unsignedBigInteger('approved_by_user_id')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('scheduled_for')->nullable();
            $table->timestamp('executed_at')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->string('failure_reason', 190)->nullable();
            $table->string('rejection_reason', 190)->nullable();
            $table->string('manual_url', 500)->nullable();
            $table->json('rollback')->nullable();
            $table->timestamps();

            // One live row per rule and subject per client: re-running the planner can never duplicate work.
            $table->unique(['agency_workspace_id', 'business_id', 'rule_id', 'subject'], 'agency_seo_task_unique');
            $table->index(['agency_workspace_id', 'status', 'priority'], 'agency_seo_task_queue');
            $table->index(['status', 'scheduled_for'], 'agency_seo_task_due');
        });

        Schema::create('agency_seo_activities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agency_workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->foreignId('business_id')->nullable()->constrained('businesses')->cascadeOnDelete();
            $table->unsignedBigInteger('task_id')->nullable();
            $table->string('action', 32);
            $table->string('message', 300);
            $table->string('rule_id', 24)->nullable();
            $table->string('trigger', 16); // automatic | approved | manual
            $table->json('old_value')->nullable();
            $table->json('new_value')->nullable();
            $table->unsignedBigInteger('actor_user_id')->nullable();
            $table->unsignedBigInteger('cost_micros')->default(0);
            $table->string('result', 16);
            $table->string('verification', 16)->nullable();
            $table->string('failure_reason', 190)->nullable();
            $table->timestamp('occurred_at');

            $table->index(['agency_workspace_id', 'occurred_at'], 'agency_seo_activity_time');
            $table->index(['business_id', 'occurred_at'], 'agency_seo_activity_client');
        });

        Schema::create('agency_seo_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agency_workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->date('captured_on');
            $table->unsignedTinyInteger('health_score')->nullable();
            $table->json('health_breakdown')->nullable();
            $table->decimal('avg_map_position', 6, 2)->nullable();
            $table->unsignedInteger('top3_keywords')->default(0);
            $table->unsignedInteger('tracked_keywords')->default(0);
            $table->unsignedInteger('review_requests_30d')->default(0);
            $table->unsignedInteger('organic_visits_30d')->nullable();
            $table->unsignedInteger('organic_enquiries_30d')->nullable();
            $table->timestamps();

            $table->unique(['agency_workspace_id', 'business_id', 'captured_on'], 'agency_seo_snapshot_day');
        });

        Schema::create('agency_seo_reports', function (Blueprint $table) {
            $table->id();
            $table->uuid('uid')->unique();
            $table->foreignId('agency_workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->char('month', 7);
            $table->json('data');
            $table->char('share_token_hash', 64)->nullable()->unique();
            $table->timestamp('share_expires_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();

            $table->unique(['agency_workspace_id', 'business_id', 'month'], 'agency_seo_report_month');
        });

        Schema::create('agency_seo_geo_scans', function (Blueprint $table) {
            $table->id();
            $table->uuid('uid')->unique();
            $table->foreignId('agency_workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->unsignedBigInteger('relationship_id');
            $table->string('keyword', 100);
            $table->unsignedTinyInteger('grid_size');
            $table->decimal('radius_km', 6, 2);
            $table->decimal('center_lat', 10, 7);
            $table->decimal('center_lng', 10, 7);
            $table->string('status', 16); // scheduled | running | completed | failed
            $table->unsignedBigInteger('reserved_micros');
            $table->unsignedBigInteger('actual_micros')->nullable();
            $table->string('provider', 16);
            $table->string('idempotency_key', 120)->unique();
            $table->string('failure_reason', 64)->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['business_id', 'keyword', 'completed_at'], 'agency_seo_geo_history');
        });

        Schema::create('agency_seo_geo_points', function (Blueprint $table) {
            $table->id();
            $table->foreignId('scan_id')->constrained('agency_seo_geo_scans')->cascadeOnDelete();
            $table->unsignedTinyInteger('row');
            $table->unsignedTinyInteger('col');
            $table->decimal('lat', 10, 7);
            $table->decimal('lng', 10, 7);
            $table->string('status', 16); // found | not_found | unavailable
            $table->unsignedSmallInteger('position')->nullable();
            $table->json('competitors')->nullable();

            $table->unique(['scan_id', 'row', 'col'], 'agency_seo_geo_point');
        });

        Schema::create('agency_seo_competitors', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agency_workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('name', 160);
            $table->string('domain', 190)->nullable();
            $table->string('source', 16); // scan | manual
            $table->boolean('excluded')->default(false);
            $table->timestamps();

            $table->unique(['agency_workspace_id', 'business_id', 'name'], 'agency_seo_competitor_unique');
        });
    }

    public function down(): void
    {
        foreach (['competitors', 'geo_points', 'geo_scans', 'reports', 'snapshots', 'activities', 'tasks', 'client_settings', 'settings'] as $name) {
            Schema::dropIfExists('agency_seo_'.$name);
        }
    }
};
