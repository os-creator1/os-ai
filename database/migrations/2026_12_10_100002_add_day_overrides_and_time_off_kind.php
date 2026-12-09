<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('staff_time_off', function (Blueprint $table) {
            // What the person called it in the app: block (a few hours), off (a day) or away (several days). null = created on the web.
            $table->string('kind', 16)->nullable();
        });

        // "Change hours for one day": the hours worked on ONE local date, replacing the usual weekly hours for that date only.
        Schema::create('staff_availability_day_overrides', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('business_location_id');
            $table->unsignedBigInteger('staff_user_id');
            $table->date('local_date');
            $table->json('windows'); // [{"start":"09:00","end":"14:00"}, ...]; an empty list = closed that day
            $table->string('note', 160)->nullable();
            $table->timestamps();

            $table->unique(['business_location_id', 'staff_user_id', 'local_date'], 'staff_day_override_unique');
            $table->index(['staff_user_id', 'local_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_availability_day_overrides');
        Schema::table('staff_time_off', function (Blueprint $table) {
            $table->dropColumn('kind');
        });
    }
};
