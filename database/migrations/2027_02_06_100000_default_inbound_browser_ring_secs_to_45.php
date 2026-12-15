<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * New inbound-call settings rows ring the team's phones for 45 seconds unless the Business chose otherwise. Rows that already exist keep
 * their value untouched (a stored 20 may be a deliberate choice, and nothing here can tell it from the old default).
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('business_inbound_call_settings', function ($table) {
            $table->unsignedSmallInteger('browser_ring_secs')->default(45)->change();
        });
    }

    public function down(): void
    {
        Schema::table('business_inbound_call_settings', function ($table) {
            $table->unsignedSmallInteger('browser_ring_secs')->default(20)->change();
        });
    }
};
