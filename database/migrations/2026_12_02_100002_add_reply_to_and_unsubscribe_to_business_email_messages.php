<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('business_email_messages', function (Blueprint $table) {
            $table->string('reply_to', 254)->nullable();
            $table->string('list_unsubscribe_url', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('business_email_messages', function (Blueprint $table) {
            $table->dropColumn(['reply_to', 'list_unsubscribe_url']);
        });
    }
};
