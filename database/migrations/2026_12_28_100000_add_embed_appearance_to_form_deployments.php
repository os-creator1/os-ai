<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Seamless embedding — how ONE form deployment looks when it is placed in an iframe on the owner's own website
 * (background, text and control tone, hidden title). Stored on the deployment so it is tenant-scoped by construction
 * and resolved server-side for `?embed=1` requests; null = the current appearance. See Forms\Embed\EmbedAppearance.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('form_deployments', function (Blueprint $table): void {
            $table->json('embed_appearance')->nullable()->after('external_origins');
        });
    }

    public function down(): void
    {
        Schema::table('form_deployments', function (Blueprint $table): void {
            $table->dropColumn('embed_appearance');
        });
    }
};
