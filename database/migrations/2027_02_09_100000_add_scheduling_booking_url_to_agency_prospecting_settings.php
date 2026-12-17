<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Outreach scheduling: the calendar the bot books on, separate from the link prospects SEE.
 *
 * `booking_url` is what a message shows ("book here: motiongrovebooth.com"); it may be any page. Automatic scheduling can only
 * read real slots from an app booking page (/book/<uuid>) that belongs to the Agency, so an Agency whose public link is a
 * custom site picks its booking type here. Nullable: unset means the bot schedules on `booking_url` exactly as before.
 */
return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasColumn('agency_prospecting_settings', 'scheduling_booking_url')) {
            Schema::table('agency_prospecting_settings', function (Blueprint $table) {
                $table->string('scheduling_booking_url', 2048)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('agency_prospecting_settings', 'scheduling_booking_url')) {
            Schema::table('agency_prospecting_settings', function (Blueprint $table) {
                $table->dropColumn('scheduling_booking_url');
            });
        }
    }
};
