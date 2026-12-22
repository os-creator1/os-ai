<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('seo_rank_targets', fn (Blueprint $table) => $table->json('agency_approval')->nullable());
    }

    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('seo_rank_targets')->whereNotNull('agency_approval')->exists()) {
            throw new RuntimeException('Cannot remove active agency approval safeguards.');
        }

        Schema::table('seo_rank_targets', fn (Blueprint $table) => $table->dropColumn('agency_approval'));
    }
};
