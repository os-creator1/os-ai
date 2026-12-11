<?php

namespace App\Library\AgencyOutreach;

use App\Models\AgencyProspect;

/**
 * A prospect's timezone from the business location already on file (state; else a trailing ", ST" of the address).
 * Only an UNAMBIGUOUS state counts: a state that straddles two zones (TX, FL, ...) gives null rather than a guess,
 * and so does a non-US country. This is stronger than an area code (which only ever hints) but weaker than a zone
 * the prospect states or one we saved from their own answer.
 */
final class OutreachLocationZones
{
    /** @var array<string, list<string>> */
    private const STATES = [
        'America/New_York' => ['CT', 'DE', 'DC', 'GA', 'MA', 'MD', 'ME', 'NH', 'NJ', 'NY', 'NC', 'OH', 'PA', 'RI', 'SC', 'VT', 'VA', 'WV'],
        'America/Chicago' => ['AL', 'AR', 'IL', 'LA', 'MN', 'MS', 'MO', 'OK', 'WI'],
        'America/Denver' => ['CO', 'MT', 'NM', 'UT', 'WY'],
        'America/Phoenix' => ['AZ'],
        'America/Los_Angeles' => ['CA', 'NV', 'WA'],
        'America/Anchorage' => ['AK'],
        'Pacific/Honolulu' => ['HI'],
    ];

    private const NAMES = [
        'CONNECTICUT' => 'CT', 'DELAWARE' => 'DE', 'GEORGIA' => 'GA', 'MASSACHUSETTS' => 'MA', 'MARYLAND' => 'MD', 'MAINE' => 'ME',
        'NEW HAMPSHIRE' => 'NH', 'NEW JERSEY' => 'NJ', 'NEW YORK' => 'NY', 'NORTH CAROLINA' => 'NC', 'OHIO' => 'OH', 'PENNSYLVANIA' => 'PA',
        'RHODE ISLAND' => 'RI', 'SOUTH CAROLINA' => 'SC', 'VERMONT' => 'VT', 'VIRGINIA' => 'VA', 'WEST VIRGINIA' => 'WV', 'ALABAMA' => 'AL',
        'ARKANSAS' => 'AR', 'ILLINOIS' => 'IL', 'LOUISIANA' => 'LA', 'MINNESOTA' => 'MN', 'MISSISSIPPI' => 'MS', 'MISSOURI' => 'MO',
        'OKLAHOMA' => 'OK', 'WISCONSIN' => 'WI', 'COLORADO' => 'CO', 'MONTANA' => 'MT', 'NEW MEXICO' => 'NM', 'UTAH' => 'UT', 'WYOMING' => 'WY',
        'ARIZONA' => 'AZ', 'CALIFORNIA' => 'CA', 'NEVADA' => 'NV', 'WASHINGTON' => 'WA', 'ALASKA' => 'AK', 'HAWAII' => 'HI',
    ];

    public static function forProspect(AgencyProspect $prospect): ?string
    {
        $country = strtoupper(trim((string) $prospect->country));

        if ($country !== '' && ! in_array($country, ['US', 'USA', 'UNITED STATES', 'UNITED STATES OF AMERICA'], true)) {
            return null;
        }

        $state = strtoupper(trim((string) $prospect->state));

        if ($state === '') {
            foreach ([(string) $prospect->address, (string) $prospect->location] as $text) {
                if (preg_match('/,\s*([A-Za-z]{2})\b\.?\s*(?:\d{5}(?:-\d{4})?)?\s*(?:,?\s*(?:USA|US))?\s*$/', trim($text), $m) === 1) {
                    $state = strtoupper($m[1]);
                    break;
                }
            }
        }

        $state = self::NAMES[$state] ?? $state;

        foreach (self::STATES as $zone => $codes) {
            if (in_array($state, $codes, true)) {
                return $zone;
            }
        }

        return null;
    }
}
