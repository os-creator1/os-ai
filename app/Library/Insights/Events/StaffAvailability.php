<?php

declare(strict_types=1);

namespace App\Library\Insights\Events;

use App\Models\Business;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Whether anyone can actually work on a date: weekly availability, that
 * date's override, and time off. Booked work is the caller's to subtract.
 */
final class StaffAvailability
{
    /**
     * Whether anyone is actually bookable on a local date: weekly hours,
     * replaced by that date's override (empty = closed), minus time off.
     * Null when no working hours are recorded at all.
     *
     * @return (\Closure(CarbonImmutable): bool)|null
     */
    public function workingDays(Business $business, CarbonImmutable $from, CarbonImmutable $to): ?\Closure
    {
        $mine = fn (string $table) => DB::table($table . ' as r')
            ->join('business_locations as l', 'l.id', '=', 'r.business_location_id')
            ->where('l.business_id', $business->id);

        $rules = $mine('staff_availability_rules')->get(['r.business_location_id', 'r.staff_user_id', 'r.day_of_week', 'r.start_time', 'r.end_time']);

        if ($rules->isEmpty()) {
            return null;
        }

        $overrides = $mine('staff_availability_day_overrides')
            ->whereBetween('r.local_date', [$from->toDateString(), $to->toDateString()])
            ->get(['r.business_location_id', 'r.staff_user_id', 'r.local_date', 'r.windows'])
            ->keyBy(fn ($o) => $o->business_location_id . '|' . $o->staff_user_id . '|' . substr((string) $o->local_date, 0, 10));

        $stored = config('app.timezone');
        $timeOff = DB::table('staff_time_off')
            ->whereIn('staff_user_id', $rules->pluck('staff_user_id')->unique()->all())
            ->where('end_at', '>', $from->setTimezone($stored))
            ->where('start_at', '<', $to->addDay()->setTimezone($stored))
            ->orderBy('start_at')
            ->get(['staff_user_id', 'start_at', 'end_at'])
            ->groupBy('staff_user_id');

        $people = $rules->groupBy(fn ($r) => $r->business_location_id . '|' . $r->staff_user_id);

        return function (CarbonImmutable $day) use ($people, $overrides, $timeOff, $stored): bool {
            foreach ($people as $key => $weekly) {
                $override = $overrides->get($key . '|' . $day->toDateString());
                $windows = $override !== null
                    ? array_map(fn (array $w) => [$w['start'] ?? '00:00', $w['end'] ?? '00:00'], (array) json_decode((string) $override->windows, true))
                    : $weekly->filter(fn ($r) => (int) $r->day_of_week % 7 === $day->dayOfWeek)->map(fn ($r) => [$r->start_time, $r->end_time])->all();

                foreach ($windows as [$start, $end]) {
                    $open = $day->setTimeFromTimeString((string) $start);
                    $close = $day->setTimeFromTimeString((string) $end);
                    $close = $close->lte($open) ? $close->addDay() : $close;

                    // Walk past the time off that starts before the window is used up.
                    foreach ($timeOff->get($weekly->first()->staff_user_id, []) as $off) {
                        if (CarbonImmutable::parse($off->start_at, $stored)->lte($open)) {
                            $open = $open->max(CarbonImmutable::parse($off->end_at, $stored)->setTimezone($open->timezone));
                        }
                    }

                    if ($open->lt($close)) {
                        return true;
                    }
                }
            }

            return false;
        };
    }
}
