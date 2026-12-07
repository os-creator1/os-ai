<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Mobile inbox state for SMS conversations: who a thread is assigned to, whether it is closed, and private team notes.
 * All additive and nullable — nothing is backfilled, existing rows stay "open and unassigned", and older clients that
 * never read these columns behave exactly as before. A note is never a message: it has its own table and can never reach
 * a provider.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('chat_boxes', function (Blueprint $table) {
            $table->unsignedBigInteger('assigned_user_id')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->index(['business_id', 'assigned_user_id'], 'chat_boxes_business_assignee_index');
            $table->index(['business_id', 'closed_at'], 'chat_boxes_business_closed_index');
        });

        Schema::create('chat_box_notes', function (Blueprint $table) {
            $table->id();
            $table->uuid('uid')->unique();
            $table->unsignedBigInteger('box_id');
            $table->unsignedBigInteger('business_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('kind', 16)->default('note'); // note | assignment | status
            $table->text('body');
            $table->timestamps();
            $table->index(['box_id', 'id'], 'chat_box_notes_box_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chat_box_notes');

        Schema::table('chat_boxes', function (Blueprint $table) {
            $table->dropIndex('chat_boxes_business_assignee_index');
            $table->dropIndex('chat_boxes_business_closed_index');
            $table->dropColumn(['assigned_user_id', 'closed_at']);
        });
    }
};
