<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** MotionGrove Owner application. Purely additive: no existing table is changed. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('owner_app_grants', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->unique();
            $table->timestamp('granted_at');
            $table->timestamp('revoked_at')->nullable();
        });

        Schema::create('owner_app_enrollments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->index();
            $table->char('code_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('owner_app_devices', function (Blueprint $table) {
            $table->id();
            $table->uuid('uid')->unique();
            $table->unsignedBigInteger('user_id')->index();
            $table->string('installation_id', 64);
            $table->string('name', 120)->nullable();
            $table->string('platform', 16);
            $table->string('app_version', 32)->nullable();
            $table->char('access_hash', 64)->nullable()->unique();
            $table->timestamp('access_expires_at')->nullable();
            $table->char('refresh_hash', 64)->nullable()->unique();
            // The refresh token rotated out last: presenting it again means two holders, so the device is revoked.
            $table->char('previous_refresh_hash', 64)->nullable()->index();
            $table->timestamp('idle_expires_at');
            $table->timestamp('absolute_expires_at');
            $table->timestamp('step_up_until')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->string('last_ip', 45)->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->string('revoked_reason', 64)->nullable();
            $table->timestamps();
        });

        Schema::create('owner_temporary_grants', function (Blueprint $table) {
            $table->id();
            $table->uuid('uid')->unique();
            $table->unsignedBigInteger('workspace_id')->index();
            $table->string('kind', 32);
            $table->string('label', 191);
            $table->json('changes');
            $table->timestamp('expires_at');
            $table->text('reason');
            $table->unsignedBigInteger('actor_user_id');
            $table->string('status', 16)->default('active');
            $table->timestamp('ended_at')->nullable();
            $table->json('end_notes')->nullable();
            $table->timestamps();
            $table->index(['status', 'expires_at']);
        });

        Schema::create('owner_action_receipts', function (Blueprint $table) {
            $table->id();
            $table->uuid('idempotency_key')->unique();
            $table->unsignedBigInteger('actor_user_id');
            $table->string('action', 64);
            $table->char('fingerprint', 64);
            $table->json('result')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('owner_platform_payments', function (Blueprint $table) {
            $table->id();
            $table->string('provider_invoice_id', 191);
            $table->string('outcome', 8); // paid | failed
            $table->unsignedBigInteger('workspace_id')->nullable()->index();
            $table->char('currency_code', 3);
            $table->bigInteger('amount_minor');
            $table->timestamp('occurred_at');
            $table->unique(['provider_invoice_id', 'outcome'], 'opp_invoice_outcome_unique');
            $table->index(['outcome', 'occurred_at']);
        });

        Schema::create('owner_domain_certificates', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('website_domain_id')->unique();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('checked_at');
            $table->string('error', 64)->nullable();
        });

        Schema::create('owner_heartbeats', function (Blueprint $table) {
            $table->string('name', 32)->primary();
            $table->timestamp('beat_at');
        });
    }

    public function down(): void
    {
        foreach (['owner_heartbeats', 'owner_domain_certificates', 'owner_platform_payments', 'owner_action_receipts',
            'owner_temporary_grants', 'owner_app_devices', 'owner_app_enrollments', 'owner_app_grants'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
