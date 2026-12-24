<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the carrier says each call leg cost, from its `call.cost` webhook. A financial record with no personal data:
 * provider ids, amounts and seconds. No foreign keys, so deleting an account never rewrites past expenses.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('voice_call_costs', function (Blueprint $table) {
            $table->id();
            $table->string('provider_event_id', 191)->unique();
            $table->unsignedBigInteger('business_id')->nullable();
            $table->unsignedBigInteger('business_voice_call_id')->nullable();
            $table->string('payer', 8); // platform | agency (an agency's own Telnyx account)
            $table->unsignedBigInteger('cost_micro');
            $table->char('currency', 3);
            $table->unsignedInteger('billed_seconds')->nullable();
            $table->timestamp('occurred_at')->index();
            $table->timestamps();

            $table->index(['business_id', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('voice_call_costs');
    }
};
