<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Outreach conversational scheduling: the exact slot a prospect was offered, and where the
 * scheduling exchange stands (offered / awaiting email / clarifying / booked). One nullable JSON
 * column on the single state-machine owner (the campaign member); nothing here duplicates `stage`.
 * NULL means "no scheduling exchange in progress".
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('agency_prospect_campaign_members', 'scheduling_state')) {
            Schema::table('agency_prospect_campaign_members', function (Blueprint $table) {
                $table->json('scheduling_state')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('agency_prospect_campaign_members', 'scheduling_state')) {
            Schema::table('agency_prospect_campaign_members', function (Blueprint $table) {
                $table->dropColumn('scheduling_state');
            });
        }
    }
};
