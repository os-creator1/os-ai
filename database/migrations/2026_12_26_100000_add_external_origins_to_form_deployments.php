<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * External website embedding — the exact HTTPS origins a business has authorised to frame ONE form deployment
 * (a client's own WordPress / Squarespace / Wix / custom site). Stored on the deployment itself, so the allowance is
 * scoped to that deployment and tenant by construction. Null / empty = nobody but MotionGrove.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('form_deployments', function (Blueprint $table): void {
            $table->json('external_origins')->nullable()->after('is_enabled');
        });
    }

    public function down(): void
    {
        Schema::table('form_deployments', function (Blueprint $table): void {
            $table->dropColumn('external_origins');
        });
    }
};
