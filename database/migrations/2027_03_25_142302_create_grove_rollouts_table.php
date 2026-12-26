<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Grove AI: which modules of new assistant tools are switched on, for whom, and the emergency stop. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('grove_rollouts', function (Blueprint $table): void {
            $table->id();
            // A module key, or "*" for the emergency stop.
            $table->string('module', 32);
            // 0 = every account; otherwise one Workspace.
            $table->unsignedBigInteger('workspace_id')->default(0);
            $table->boolean('enabled');
            // Global rows only: the share of accounts switched on.
            $table->unsignedTinyInteger('percentage')->default(100);
            $table->unsignedBigInteger('updated_by_user_id')->nullable();
            $table->timestamps();
            $table->unique(['module', 'workspace_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('grove_rollouts');
    }
};
