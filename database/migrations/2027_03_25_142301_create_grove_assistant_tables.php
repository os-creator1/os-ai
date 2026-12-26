<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Grove AI: uploaded files, saved business memory, multi-step plans and owner-only action proposals. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assistant_files', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uid')->unique();
            $table->unsignedBigInteger('business_id');
            $table->foreign('business_id')->references('id')->on('businesses')->cascadeOnDelete();
            $table->unsignedBigInteger('user_id');
            $table->string('original_name', 191);
            $table->string('path', 191);
            $table->unsignedInteger('size_bytes');
            $table->unsignedInteger('row_count');
            $table->json('headers');
            $table->char('sha256', 64);
            $table->timestamp('expires_at');
            $table->timestamps();
            $table->index(['business_id', 'user_id']);
        });

        Schema::create('assistant_memories', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uid')->unique();
            $table->unsignedBigInteger('business_id');
            $table->foreign('business_id')->references('id')->on('businesses')->cascadeOnDelete();
            // NULL = shared by the Business; a user id = that person's own preference.
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('created_by_user_id');
            $table->string('kind', 24);
            $table->string('content', 500);
            $table->string('source', 24);
            $table->timestamps();
            $table->index(['business_id', 'user_id']);
        });

        Schema::create('assistant_action_plans', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uid')->unique();
            $table->unsignedBigInteger('business_id');
            $table->foreign('business_id')->references('id')->on('businesses')->cascadeOnDelete();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('conversation_id')->nullable();
            $table->string('status', 16);
            $table->json('steps');
            $table->unsignedSmallInteger('current_step')->default(0);
            $table->timestamps();
            $table->index(['business_id', 'user_id', 'status']);
        });

        Schema::create('grove_owner_proposals', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uid')->unique();
            $table->unsignedBigInteger('user_id');
            $table->string('action_key', 64);
            $table->json('params');
            $table->json('preview');
            $table->char('params_hash', 64);
            $table->string('state_fingerprint', 64);
            $table->string('status', 16);
            $table->json('result')->nullable();
            $table->string('client_request_id', 64);
            $table->timestamp('expires_at');
            $table->timestamps();
            $table->unique(['user_id', 'client_request_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('grove_owner_proposals');
        Schema::dropIfExists('assistant_action_plans');
        Schema::dropIfExists('assistant_memories');
        Schema::dropIfExists('assistant_files');
    }
};
