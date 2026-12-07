<?php

namespace App\Jobs\Seo;

use App\Enums\Business\BusinessStatus;
use App\Enums\Entitlement\PlatformFeature;
use App\Jobs\Base;
use App\Library\Entitlement\EntitlementManager;
use App\Library\Seo\Backlinks\BacklinkScanner;
use App\Models\Business;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Throwable;

/**
 * SEO Backlinks — one bounded public-page check for one Business. Unique per Business, so two sweeps (or an owner adding a
 * source while the schedule runs) never check it twice at once.
 *
 * A background job has no signed-in user, so it re-proves the Business itself: it must still exist, be Active and be
 * entitled to the SEO module at the moment it runs. Anything else returns without a single fetch.
 */
class RunSeoBacklinkCheckJob extends Base implements ShouldBeUnique
{
    public int $timeout = 300;

    public int $uniqueFor = 900;

    public function __construct(public readonly int $businessId)
    {
    }

    public function uniqueId(): string
    {
        return 'seo-backlink-check:' . $this->businessId;
    }

    public function handle(BacklinkScanner $scanner, EntitlementManager $entitlements): void
    {
        $business = Business::query()->find($this->businessId);

        if ($business === null || $business->status !== BusinessStatus::Active || $business->workspace === null) {
            return;
        }

        try {
            if (! $entitlements->decide($business->workspace, $business, PlatformFeature::SeoModule->value, (int) $business->customer_id)->allowed) {
                return;
            }
        } catch (Throwable) {
            return;
        }

        $scanner->run($business);
    }
}
