<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('free_tool_requests', function (Blueprint $table) {
            // The free website preview page saves a request BEFORE the visitor chooses how to see it. The key (made by the page
            // for one form session) makes a double tap or a retry the same request; the two timestamps record what they chose
            // afterwards, so "opened the calendar" and "asked for the preview by email" are never mistaken for each other.
            $table->string('submission_key', 64)->nullable()->unique()->after('uid');
            $table->timestamp('calendar_opened_at')->nullable();
            $table->timestamp('email_requested_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('free_tool_requests', function (Blueprint $table) {
            $table->dropUnique(['submission_key']);
            $table->dropColumn(['submission_key', 'calendar_opened_at', 'email_requested_at']);
        });
    }
};
