<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What an embedded form's confirmation shows beyond the thank-you message, per deployment: the answers to echo back,
 * the "what happens next" steps and up to two action buttons. Null = the compact confirmation. See
 * Forms\Embed\EmbedConfirmation.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('form_deployments', function (Blueprint $table): void {
            $table->json('embed_confirmation')->nullable()->after('embed_appearance');
        });
    }

    public function down(): void
    {
        Schema::table('form_deployments', function (Blueprint $table): void {
            $table->dropColumn('embed_confirmation');
        });
    }
};
