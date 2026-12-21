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
     * @param  array<string, string>  $fieldAliases  posted name => standard field key, for a page published before its
     *                                               field had the standard name (Big Bang Fotos posted its event type as
     *                                               `service`). Applied only to a post or submission that does not also
     *                                               carry the standard name itself, i.e. only to the old page.
     */
    public function __construct(
        public readonly string $key,
        public readonly string $businessName,
        public readonly string $phoneDigits,
        public readonly ?string $businessUid,
        public readonly array $origins,
        public readonly array $fieldAliases = [],
    ) {
    }

    /** The standard key an answer posted (or stored) under $name belongs to. */
    public function standardKey(string $name): string
    {
        return $this->fieldAliases[$name] ?? $name;
    }

    public function allowsOrigin(?string $origin): bool
    {
        return $origin !== null && in_array(strtolower(rtrim($origin, '/')), $this->origins, true);
    }
}
