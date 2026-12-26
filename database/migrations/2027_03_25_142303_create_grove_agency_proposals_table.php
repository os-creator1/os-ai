<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** One approval of an action across an agency's clients, with each client's result. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('grove_agency_proposals', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uid')->unique();
            $table->unsignedBigInteger('agency_workspace_id');
            $table->foreign('agency_workspace_id')->references('id')->on('workspaces')->cascadeOnDelete();
            $table->unsignedBigInteger('user_id');
            $table->string('operation', 48);
            $table->json('params');
            $table->json('preview');
            // [{business_id, state}]: exactly who was shown, and what each looked like.
            $table->json('targets');
            $table->char('params_hash', 64);
            $table->string('status', 16);
            $table->json('results')->nullable();
            $table->string('client_request_id', 64);
            $table->timestamp('claimed_at')->nullable();
            $table->timestamp('expires_at');
            $table->timestamps();
            $table->unique(['user_id', 'agency_workspace_id', 'client_request_id'], 'grove_agency_request_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('grove_agency_proposals');
    }
};
