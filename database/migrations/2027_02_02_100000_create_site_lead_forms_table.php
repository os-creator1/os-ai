<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which Forms V1 form a registered static site (sites/site-leads.json) posts its leads into. One row per site key,
 * written once by SiteLeadFormProvisioner on the site's first lead. Additive: nothing reads it but the site-lead path.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('site_lead_forms')) {
            return;
        }

        Schema::create('site_lead_forms', function (Blueprint $table) {
            $table->id();
            $table->string('site_key', 64)->unique();
            $table->unsignedBigInteger('business_id');
            $table->unsignedBigInteger('form_id');
            $table->timestamps();

            $table->index('business_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_lead_forms');
    }
};
