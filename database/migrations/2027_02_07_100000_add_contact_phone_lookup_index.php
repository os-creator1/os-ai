<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The dispatch-time "does this prospect already hold a scheduled appointment" lookup finds Contacts of ONE Business by
 * phone. Without this index it scans every Contact of the Business on each automatic Outreach send.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contacts', function (Blueprint $table) {
            $table->index(['business_id', 'phone'], 'contacts_business_id_phone_index');
        });
    }

    public function down(): void
    {
        Schema::table('contacts', function (Blueprint $table) {
            $table->dropIndex('contacts_business_id_phone_index');
        });
    }
};
