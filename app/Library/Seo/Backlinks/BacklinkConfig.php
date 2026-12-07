<?php

namespace App\Library\Seo\Backlinks;

/** Validated reader of config('seo.backlinks'): a missing, non-numeric or out-of-range value falls back to its default. */
final class BacklinkConfig
{
    public function maxPagesPerBusinessPerRun(): int
    {
        return $this->int('max_pages_per_business_per_run', 40, 1, 200);
    }

    public function maxDiscoveredPagesPerVenue(): int
    {
        return $this->int('max_discovered_pages_per_venue', 4, 0, 10);
    }

    public function recheckDays(): int
    {
        return $this->int('recheck_days', 7, 1, 90);
    }

    public function retryHours(): int
    {
        return $this->int('retry_hours', 6, 1, 168);
    }

    public function verifyRecheckDays(): int
    {
        return $this->int('verify_recheck_days', 1, 1, 30);
    }

    public function sendingLeaseMinutes(): int
    {
        return $this->int('sending_lease_minutes', 5, 1, 60);
    }

    public function maxDestinationChecksPerPage(): int
    {
        return $this->int('max_destination_checks_per_page', 3, 0, 10);
    }

    public function maxVenuesPerBusiness(): int
    {
        return $this->int('max_venues_per_business', 200, 1, 1000);
    }

    public function maxOwnerPagesPerVenue(): int
    {
        return $this->int('max_owner_pages_per_venue', 10, 1, 50);
    }

    private function int(string $key, int $default, int $min, int $max): int
    {
        $value = config('seo.backlinks.' . $key);

        if (! is_int($value) && ! (is_string($value) && ctype_digit($value))) {
            return $default;
        }

        $value = (int) $value;

        return $value >= $min && $value <= $max ? $value : $default;
    }
}
