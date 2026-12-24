<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Platform-operator switches that turn one delivery service off for one account. No row means on. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workspace_service_blocks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->string('service', 16);
            $table->timestamp('expires_at')->nullable();
            $table->unsignedBigInteger('actor_user_id');
            $table->string('reason', 500);
            $table->timestamps();
            $table->unique(['workspace_id', 'service']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workspace_service_blocks');
    }
};
