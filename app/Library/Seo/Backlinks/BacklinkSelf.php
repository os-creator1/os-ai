<?php

namespace App\Library\Seo\Backlinks;

use App\Enums\Website\WebsiteDomainStatus;
use App\Models\Business;
use App\Models\Website;
use App\Models\WebsiteDomain;

/**
 * "What is the business's own website?" — the ONE reader of the stored addresses a backlink should point to and be
 * recognised by: `businesses.website_url` (the canonical URL authority) and the Active domains of the Business's hosted
 * Website. Never invents an address: a Business with neither has no backlink destination, so nothing is surfaced.
 */
final class BacklinkSelf
{
    /** The proposed destination for a new link: the primary website's home page, or null when none is known. */
    public function homeUrl(Business $business): ?string
    {
        $primary = $this->primaryHostedHost($business);

        if ($primary !== null) {
            return 'https://' . $primary . '/';
        }

        return BacklinkUrl::normalize($business->website_url);
    }

    /** @return list<string> every bare host that counts as "the business's own site" (www stripped). */
    public function hosts(Business $business): array
    {
        $hosts = [];

        $declared = BacklinkUrl::hostOf((string) BacklinkUrl::normalize($business->website_url));

        if ($declared !== null) {
            $hosts[] = $declared;
        }

        $websiteIds = Website::query()->where('business_id', $business->id)->pluck('id');

        if ($websiteIds->isNotEmpty()) {
            WebsiteDomain::query()
                ->whereIn('website_id', $websiteIds)
                ->where('status', WebsiteDomainStatus::Active->value)
                ->pluck('domain')
                ->each(function ($domain) use (&$hosts): void {
                    $hosts[] = BacklinkUrl::host((string) $domain);
                });
        }

        return array_values(array_unique(array_filter($hosts)));
    }

    private function primaryHostedHost(Business $business): ?string
    {
        $websiteIds = Website::query()->where('business_id', $business->id)->pluck('id');

        if ($websiteIds->isEmpty()) {
            return null;
        }

        $domain = WebsiteDomain::query()
            ->whereIn('website_id', $websiteIds)
            ->where('status', WebsiteDomainStatus::Active->value)
            ->orderByDesc('is_primary')
            ->orderBy('id')
            ->value('domain');

        return $domain === null ? null : BacklinkUrl::host((string) $domain);
    }
}
