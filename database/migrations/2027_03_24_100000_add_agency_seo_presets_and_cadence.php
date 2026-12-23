<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agency_seo_client_settings', function (Blueprint $table) {
            $table->unsignedTinyInteger('rank_cadence_days')->nullable(); // null = weekly
            $table->string('preset', 32)->nullable();
            $table->boolean('preset_ai')->default(false);
            $table->boolean('preset_email')->default(false);
            $table->unsignedBigInteger('preset_approved_by_user_id')->nullable();
            $table->boolean('preset_opted_out')->default(false);
            $table->json('preset_excluded')->nullable(); // services the owner stopped by hand
            $table->json('preset_pending')->nullable();  // what could not be set up yet, and why
            $table->json('own_profile')->nullable();     // this client's category and reviews as Maps shows them
        });
        Schema::table('agency_seo_settings', function (Blueprint $table) {
            $table->json('preset_policy')->nullable(); // the owner's approved terms for newly linked clients
        });
    }

    public function down(): void
    {
        Schema::table('agency_seo_client_settings', function (Blueprint $table) {
            $table->dropColumn(['rank_cadence_days', 'preset', 'preset_ai', 'preset_email', 'preset_approved_by_user_id',
                'preset_opted_out', 'preset_excluded', 'preset_pending', 'own_profile']);
        });
        Schema::table('agency_seo_settings', fn (Blueprint $table) => $table->dropColumn('preset_policy'));
    }
};
