<?php

namespace App\Library\Calendar;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Time zone choices for the public booking pickers: the standard US zones first
 * (labelled with the abbreviation currently in effect, e.g. EST/EDT), then the
 * American city zones. Values are always real IANA identifiers.
 */
class BookingTimezoneOptions
{
    private const US_ZONES = [
        'America/New_York' => 'Eastern Time',
        'America/Chicago' => 'Central Time',
        'America/Denver' => 'Mountain Time',
        'America/Phoenix' => 'Mountain Time - Arizona (no DST)',
        'America/Los_Angeles' => 'Pacific Time',
        'America/Anchorage' => 'Alaska Time',
        'Pacific/Honolulu' => 'Hawaii Time',
    ];

    /** @return array<string, array<string, string>> group => [identifier => label] */
    public static function groups(?string $selected = null): array
    {
        $now = new DateTimeImmutable('now');
        $groups = ['US Time Zones' => []];

        foreach (self::US_ZONES as $id => $name) {
            $abbr = $now->setTimezone(new DateTimeZone($id))->format('T');
            $groups['US Time Zones'][$id] = $name.' ('.$abbr.')';
        }

        // A stored zone outside the lists below must still be selectable.
        $known = DateTimeZone::listIdentifiers();
        $cities = [];
        foreach ($known as $id) {
            if (str_starts_with($id, 'America/')) {
                $cities[$id] = str_replace('_', ' ', $id);
            }
        }
        $groups['All American Cities'] = $cities;

        if ($selected !== null && $selected !== ''
            && ! isset($groups['US Time Zones'][$selected])
            && ! isset($cities[$selected])
            && in_array($selected, $known, true)) {
            $groups['Current Setting'] = [$selected => str_replace('_', ' ', $selected)];
        }

        return $groups;
    }
}
