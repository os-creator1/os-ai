<?php

namespace App\Library\SiteLeads;

/**
 * One registered static site (sites/site-leads.json): how to find its MotionGrove business, and the exact origins
 * its pages are served from.
 */
final class SiteLeadSite
{
    /**
     * @param  array<int, string>  $origins  exact https origins, normalised
     */
    public function __construct(
        public readonly string $key,
        public readonly string $businessName,
        public readonly string $phoneDigits,
        public readonly ?string $businessUid,
        public readonly array $origins,
    ) {
    }

    public function allowsOrigin(?string $origin): bool
    {
        return $origin !== null && in_array(strtolower(rtrim($origin, '/')), $this->origins, true);
    }
}
