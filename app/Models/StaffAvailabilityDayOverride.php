<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** The hours one staff member works at one Location on ONE local date, replacing their usual weekly hours for that date. */
class StaffAvailabilityDayOverride extends Model
{
    protected $table = 'staff_availability_day_overrides';

    protected $fillable = ['business_location_id', 'staff_user_id', 'local_date', 'windows', 'note'];

    protected $casts = ['windows' => 'array'];

    public function localDateString(): string
    {
        return $this->local_date instanceof \DateTimeInterface ? $this->local_date->format('Y-m-d') : (string) $this->local_date;
    }
}
