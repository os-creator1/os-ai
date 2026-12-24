<?php

namespace App\Library\GbpAutopilot;

use Illuminate\Support\Carbon;

/**
 * Dates worth planning around. A post may only mention that the date is coming; it never claims the business has an
 * offer, an event or special hours for it.
 */
final class Seasons
{
    /** @return string|null the first occasion 7 to 35 days after $on */
    public static function upcoming(Carbon $on, string $country): ?string
    {
        foreach ([$on->year, $on->year + 1] as $y) {
            $days = ["$y-02-14" => "Valentine's Day", "$y-10-31" => 'Halloween', "$y-12-25" => 'the holidays', "$y-12-31" => "New Year's Eve"];
            if (in_array($country, ['US', 'CA', ''], true)) {
                $days += [
                    Carbon::parse("second sunday of may $y")->toDateString() => "Mother's Day",
                    Carbon::parse("third sunday of june $y")->toDateString() => "Father's Day",
                ];
            }
            if ($country === 'US') {
                $days += [Carbon::parse("fourth thursday of november $y")->toDateString() => 'Thanksgiving', "$y-07-04" => 'the Fourth of July'];
            }
            if ($country === 'CA') {
                $days += ["$y-07-01" => 'Canada Day'];
            }
            ksort($days);
            foreach ($days as $date => $name) {
                $gap = (int) $on->copy()->startOfDay()->diffInDays(Carbon::parse($date), false);
                if ($gap >= 7 && $gap <= 35) {
                    return $name;
                }
            }
        }

        return null;
    }
}
