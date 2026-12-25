<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gbp_autopilot_authorizations', function (Blueprint $table) {
            $table->timestamp('expires_at')->nullable();
            $table->unsignedBigInteger('business_google_location_id')->nullable();
        });

        // One line per change made to a client's profile, until the client has been told.
        Schema::create('gbp_change_notices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('agency_workspace_id')->nullable();
            $table->unsignedBigInteger('business_id')->index();
            $table->string('ref', 80)->unique();
            $table->string('summary', 190);
            $table->timestamp('occurred_at');
            $table->timestamp('sent_at')->nullable()->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gbp_change_notices');
        Schema::table('gbp_autopilot_authorizations', function (Blueprint $table) {
            $table->dropColumn(['expires_at', 'business_google_location_id']);
        });
    }
};
