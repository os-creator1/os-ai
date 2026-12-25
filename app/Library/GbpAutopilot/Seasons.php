<?php

namespace App\Library\GbpAutopilot;

use Illuminate\Support\Carbon;

/**
 * Dates worth planning around. A post may only mention that the date is coming; it never claims the business has an
 * offer, an event or special hours for it.
 */
final class Seasons
{
    /**
     * Common holidays when opening hours often differ, in the next $within days. A reminder to check, never an assumption
     * that the business is closed.
     *
     * @return array<string, string> Y-m-d => name
     */
    public static function holidays(Carbon $from, string $country, int $within = 21): array
    {
        $out = [];
        foreach ([$from->year, $from->year + 1] as $y) {
            $days = ["$y-01-01" => "New Year's Day", "$y-12-25" => 'Christmas Day', "$y-12-26" => 'December 26', "$y-12-31" => "New Year's Eve"];
            if ($country === 'US') {
                $days += ["$y-07-04" => 'Independence Day', Carbon::parse("fourth thursday of november $y")->toDateString() => 'Thanksgiving',
                    Carbon::parse("last monday of may $y")->toDateString() => 'Memorial Day', Carbon::parse("first monday of september $y")->toDateString() => 'Labor Day'];
            } elseif ($country === 'CA') {
                $days += ["$y-07-01" => 'Canada Day', Carbon::parse("first monday of september $y")->toDateString() => 'Labour Day',
                    Carbon::parse("second monday of october $y")->toDateString() => 'Thanksgiving'];
            }
            foreach ($days as $date => $name) {
                if ($date > $from->toDateString() && $date <= $from->copy()->addDays($within)->toDateString()) {
                    $out[$date] = $name;
                }
            }
        }
        ksort($out);

        return $out;
    }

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
