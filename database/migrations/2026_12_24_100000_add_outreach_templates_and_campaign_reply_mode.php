<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Saved Outreach campaign templates (workspace-owned) and each campaign's own copy of its message settings.
 *
 * `reply_mode` defaults to `automated`, and `script_snapshot` stays NULL for every existing campaign: a NULL
 * snapshot means "read the Workspace script exactly as before", so nothing in flight changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agency_outreach_templates', function (Blueprint $table) {
            $table->id();
            $table->string('uid', 40)->unique();
            $table->foreignId('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('reply_mode', 20)->default('automated');
            $table->json('settings')->nullable();
            $table->timestamps();

            $table->index('workspace_id');
        });

        Schema::table('agency_prospect_campaigns', function (Blueprint $table) {
            $table->string('reply_mode', 20)->default('automated')->after('sending_mode');
            $table->json('script_snapshot')->nullable()->after('reply_mode');
            $table->unsignedBigInteger('template_id')->nullable()->after('script_snapshot');
        });
    }

    public function down(): void
    {
        Schema::table('agency_prospect_campaigns', function (Blueprint $table) {
            $table->dropColumn(['reply_mode', 'script_snapshot', 'template_id']);
        });

        Schema::dropIfExists('agency_outreach_templates');
    }
};
