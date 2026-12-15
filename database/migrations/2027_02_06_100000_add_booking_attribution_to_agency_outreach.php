<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Outreach booking attribution: one durable row per real Calendar appointment that belongs to an
 * Outreach prospect (unique on appointment_id, so webhook retries, reschedules and duplicate events
 * can never count twice), plus the member-level conversion stamp the campaign counters read.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('agency_prospect_campaign_members', 'booked_at')) {
            Schema::table('agency_prospect_campaign_members', function (Blueprint $table) {
                $table->timestamp('booked_at')->nullable();
                $table->unsignedBigInteger('booking_appointment_id')->nullable();
            });
        }

        if (! Schema::hasTable('agency_prospect_bookings')) {
            Schema::create('agency_prospect_bookings', function (Blueprint $table) {
                $table->id();
                $table->foreignId('workspace_id')->constrained('workspaces')->cascadeOnDelete();
                // Null while the identity is ambiguous (conflicting prospects): nothing is guessed.
                $table->unsignedBigInteger('prospect_id')->nullable();
                // Null for a prospect marked booked by hand with no appointment behind it.
                $table->unsignedBigInteger('appointment_id')->nullable()->unique();
                $table->unsignedBigInteger('business_id')->nullable();
                $table->unsignedBigInteger('campaign_id')->nullable();
                $table->unsignedBigInteger('campaign_member_id')->nullable();
                // explicit | window | manual | ambiguous | unattributed | retained | conflict
                $table->string('attribution', 24);
                // contact_link | phone | email | manual
                $table->string('match_method', 16)->nullable();
                // True only on the one row that created the prospect's conversion.
                $table->boolean('credited')->default(false);
                // scheduled | completed | no_show | cancelled | manual
                $table->string('status', 16);
                $table->timestamp('start_at')->nullable();
                $table->timestamp('booked_at');
                $table->json('evidence')->nullable();
                $table->timestamps();

                $table->index(['workspace_id', 'prospect_id']);
                $table->index('campaign_id');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('agency_prospect_bookings');

        if (Schema::hasColumn('agency_prospect_campaign_members', 'booked_at')) {
            Schema::table('agency_prospect_campaign_members', function (Blueprint $table) {
                $table->dropColumn(['booked_at', 'booking_appointment_id']);
            });
        }
    }
};
