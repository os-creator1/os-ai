<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            // Staff-entered details from the mobile app. All optional and additive: null = "use the Booking Type's" as before.
            $table->string('title', 160)->nullable();
            $table->text('notes')->nullable();
            $table->string('location_address', 255)->nullable();
            // A length chosen for this one appointment (15 / 30 / 60 …). null = the Booking Type's duration.
            $table->unsignedSmallInteger('custom_duration_minutes')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            $table->dropColumn(['title', 'notes', 'location_address', 'custom_duration_minutes']);
        });
    }
};
