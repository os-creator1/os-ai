<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Grove AI: saved contact segments. Only the conditions are stored; membership is worked out each time it is used. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assistant_segments', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uid')->unique();
            $table->unsignedBigInteger('business_id');
            $table->foreign('business_id')->references('id')->on('businesses')->cascadeOnDelete();
            $table->string('name', 80);
            $table->json('conditions');
            $table->unsignedBigInteger('created_by');
            $table->timestamps();
            $table->unique(['business_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_segments');
    }
};
