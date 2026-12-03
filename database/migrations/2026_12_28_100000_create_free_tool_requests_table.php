<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A free review (Google Ads or local search) asked for on the public Free Tools pages. One row per submission,
        // owned by the platform's internal Business (the same server-side designation /book-demo books into). The Contact is
        // the CRM copy of the person; this row is the request itself: what was asked, what they typed, and where it came from.
        Schema::create('free_tool_requests', function (Blueprint $table) {
            $table->id();
            $table->uuid('uid')->unique();
            $table->string('review_type', 24);
            $table->unsignedBigInteger('business_id');
            $table->unsignedBigInteger('business_location_id');
            $table->unsignedBigInteger('contact_id')->nullable();
            $table->string('name', 120);
            $table->string('email', 190);
            $table->json('details');
            $table->json('source');
            $table->string('status', 16)->default('received');
            $table->timestamps();

            $table->index(['business_id', 'review_type', 'created_at']);
            $table->index('contact_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('free_tool_requests');
    }
};
